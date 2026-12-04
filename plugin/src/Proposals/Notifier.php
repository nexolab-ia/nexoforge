<?php

namespace NexoForge\Proposals;

use NexoForge\Access\AiUser;
use NexoForge\Admin\ProposalsScreen;
use Throwable;
use WP_Post;
use WP_User;

/**
 * Email to the people who may decide a new proposal (S4, S2), sent in the background and throttled (L12).
 *
 * Queue: Proposals::create() only calls queue(), which stores the proposal ID and schedules one WP-Cron
 * event (HOOK); it never sends mail and never throws, so the AI's tool call neither waits for mail nor
 * fails because of it. The event runs process().
 *
 * Throttle: a person gets at most one mail per target page per hour (THROTTLE); for a new page the "page" is
 * the post type. Proposals that arrive inside that window wait in the queue and the next mail lists all of
 * them for that person (those not mailed to them yet). When the window of every waiting group is still
 * open the event is rescheduled for the moment the earliest one ends.
 *
 * Who: the users Review::can_decide() accepts (edit_post on the target, plus delete_post for a deletion;
 * publish_posts of the type for a new page), evaluated when the mail is sent, not when the proposal was
 * made. Proposals no longer pending or applying at that moment are skipped. Candidates are the target's
 * author, then the administrators, then the editors (first SCAN = 100 users by ID per role; a site with
 * more editors than that, or a person with another role who may decide, e.g. a custom role, is not found
 * by default: add them with the filter). The AI user is never mailed. At most MAX_RECIPIENTS people are
 * mailed per proposal, so one proposal cannot trigger an unbounded send; the cap also applies to what the
 * filter returns. A run sends at most MAX_PER_RUN mails and reschedules itself for the rest.
 *
 * Filter `nexoforge_proposal_recipients( list<int> $user_ids, int $proposal_id )`: return the user IDs to
 * mail (return array() to send nothing). Duplicates, unknown users, users without an address, users who may
 * not decide the proposal (the mail carries what it changes) and the AI user are dropped afterwards, and the
 * list is cut at MAX_RECIPIENTS. A filter that throws drops that proposal from the queue; nothing else breaks.
 *
 * State (two non-autoloaded options, removed by uninstall.php): QUEUE_OPTION maps a waiting proposal ID to
 * the user IDs already mailed about it (at most MAX_QUEUE entries, the oldest are dropped first);
 * SENT_OPTION maps "user|group" to the time of the last mail (entries older than the throttle are pruned).
 *
 * One plain-text mail per person, in their own language, so addresses are not shared. A mail that cannot be
 * sent is not retried and never fails anything. There is no per-user opt-out: the filter is the switch.
 *
 * The AI writes the reason and the titles, so the mail puts the review and preview links first and shows
 * what the AI wrote after them, on one line, quoted and attributed.
 */
final class Notifier {

	public const FILTER         = 'nexoforge_proposal_recipients';
	public const HOOK           = 'nexoforge_send_proposal_mail';
	public const QUEUE_OPTION   = 'nexoforge_proposal_mail_queue';
	public const SENT_OPTION    = 'nexoforge_proposal_mail_sent';
	public const MAX_RECIPIENTS = 20;
	public const MAX_QUEUE      = 100;
	public const MAX_PER_RUN    = 50;
	public const THROTTLE       = HOUR_IN_SECONDS;

	/** Candidates read per role, before the rights check. */
	private const SCAN = 100;

	/** Entries kept in the throttle state, whatever their age. */
	private const MAX_SENT = 1000;

	public function register(): void {
		add_action( self::HOOK, array( $this, 'process' ) );
		add_action( 'deactivate_plugin', array( self::class, 'on_deactivate_plugin' ) );
	}

	/** @param string $plugin Basename of the plugin being deactivated. */
	public static function on_deactivate_plugin( $plugin ): void {
		if ( defined( 'NEXOFORGE_FILE' ) && plugin_basename( NEXOFORGE_FILE ) === $plugin ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/** Puts a stored proposal in the mail queue. Cheap, sends nothing, never throws. */
	public function queue( int $proposal_id ): void {
		try {
			$queue                 = $this->queue_state();
			$queue[ $proposal_id ] = array();
			$this->save( self::QUEUE_OPTION, array_slice( $queue, -self::MAX_QUEUE, null, true ) );
			$this->schedule( time() );
		} catch ( Throwable $e ) {
			unset( $e ); // the proposal is stored; losing its mail is better than failing the AI's call
		}
	}

	/**
	 * Cron event: mails what is waiting and allowed.
	 *
	 * @param int|null $now For tests; defaults to the current time.
	 * @return int Mails sent.
	 */
	public function process( ?int $now = null ): int {
		$now   = is_int( $now ) ? $now : time();
		$queue = $this->queue_state();
		$sent  = array_filter( $this->sent_state(), static fn( $at ): bool => is_int( $at ) && $now - $at < self::THROTTLE );
		$repo  = new Proposals();

		// Group what waits by person and page.
		$batches = array();
		foreach ( array_keys( $queue ) as $id ) {
			$proposal = $repo->find( (int) $id );
			$status   = $proposal ? $repo->data( $proposal )['status'] : '';
			if ( ! $proposal || ! in_array( $status, array( Proposals::PENDING, Proposals::APPLYING ), true ) ) {
				unset( $queue[ $id ] );
				continue;
			}
			try {
				$users = $this->recipients( $proposal );
			} catch ( Throwable $e ) {
				unset( $queue[ $id ], $e );
				continue;
			}
			foreach ( $users as $user ) {
				if ( in_array( $user->ID, $queue[ $id ], true ) ) {
					continue;
				}
				$key = $user->ID . '|' . $this->group( $proposal );
				$batches[ $key ]['user']        = $user;
				$batches[ $key ]['proposals'][] = $proposal;
			}
		}

		$count = 0;
		$retry = null;
		$keep  = array(); // proposal IDs still owed a mail to someone
		foreach ( $batches as $key => $batch ) {
			$wait = isset( $sent[ $key ] ) ? $sent[ $key ] + self::THROTTLE : $now;
			if ( $wait <= $now && $count >= self::MAX_PER_RUN ) {
				$wait = $now + MINUTE_IN_SECONDS;
			}
			if ( $wait > $now ) {
				$retry = null === $retry ? $wait : min( $retry, $wait );
				foreach ( $batch['proposals'] as $proposal ) {
					$keep[ $proposal->ID ] = true;
				}
				continue;
			}
			try {
				$count += $this->send( $batch['user'], $batch['proposals'] ) ? 1 : 0;
			} catch ( Throwable $e ) {
				unset( $e ); // not retried: one broken mail must not block the others
			}
			$sent[ $key ] = $now;
			foreach ( $batch['proposals'] as $proposal ) {
				$queue[ $proposal->ID ][] = $batch['user']->ID;
			}
		}

		$queue = array_intersect_key( $queue, $keep );
		arsort( $sent );
		$this->save( self::QUEUE_OPTION, $queue );
		$this->save( self::SENT_OPTION, array_slice( $sent, 0, self::MAX_SENT, true ) );
		wp_clear_scheduled_hook( self::HOOK ); // this run consumed the event (WP-Cron has already removed it; a manual call may not have)
		if ( null !== $retry ) {
			$this->schedule( $retry );
		}
		return $count;
	}

	/** Schedules the single event at `$at`, or earlier when one is already waiting for a later time. */
	private function schedule( int $at ): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( false !== $next && $next <= max( $at, time() ) ) {
			return;
		}
		if ( false !== $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
		wp_schedule_single_event( $at, self::HOOK );
	}

	/** The throttle group of a proposal: the page it targets, or the post type for a new page. */
	private function group( WP_Post $proposal ): string {
		$data = ( new Proposals() )->data( $proposal );
		return Proposals::CREATE === $data['operation'] ? 'type:' . $data['type'] : 'page:' . $data['target'];
	}

	/** @return array<int,list<int>> */
	private function queue_state(): array {
		$raw   = get_option( self::QUEUE_OPTION, array() );
		$queue = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $mailed ) {
			$queue[ (int) $id ] = array_map( 'intval', is_array( $mailed ) ? $mailed : array() );
		}
		return $queue;
	}

	/** @return array<string,int> */
	private function sent_state(): array {
		$raw = get_option( self::SENT_OPTION, array() );
		return is_array( $raw ) ? array_map( 'intval', $raw ) : array();
	}

	/** @param array<mixed> $value */
	private function save( string $option, array $value ): void {
		if ( array() === $value ) {
			delete_option( $option );
			return;
		}
		update_option( $option, $value, false );
	}

	/** @return list<WP_User> */
	public function recipients( WP_Post $proposal ): array {
		$review     = new Review();
		$data       = ( new Proposals() )->data( $proposal );
		$candidates = array();
		if ( (int) $data['target'] > 0 ) {
			$target = get_post( (int) $data['target'] );
			if ( $target ) {
				$candidates[] = (int) $target->post_author;
			}
		}
		foreach ( array( 'administrator', 'editor' ) as $role ) {
			$candidates = array_merge( $candidates, array_map( 'intval', get_users( array( 'role' => $role, 'fields' => 'ID', 'orderby' => 'ID', 'number' => self::SCAN ) ) ) );
		}
		$ids = array_values( array_filter( array_unique( $candidates ), static fn( int $id ): bool => $review->can_decide( $proposal, $id ) ) );

		$filtered = apply_filters( self::FILTER, $ids, $proposal->ID );
		$ids      = is_array( $filtered ) ? $filtered : array();

		$ai    = new AiUser();
		$users = array();
		foreach ( $ids as $id ) {
			$id   = (int) $id;
			$user = $id > 0 && ! $ai->is_ai_user( $id ) && $review->can_decide( $proposal, $id ) ? get_userdata( $id ) : false;
			if ( $user && '' !== $user->user_email && ! isset( $users[ $user->ID ] ) ) {
				$users[ $user->ID ] = $user;
			}
			if ( count( $users ) >= self::MAX_RECIPIENTS ) {
				break;
			}
		}
		return array_values( $users );
	}

	/**
	 * One mail to one person about every proposal of a page that waits for them.
	 *
	 * @param list<WP_Post> $proposals
	 */
	private function send( WP_User $user, array $proposals ): bool {
		$switched = function_exists( 'switch_to_user_locale' ) ? switch_to_user_locale( $user->ID ) : false;
		try {
			$repo  = new Proposals();
			$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$count = count( $proposals );

			if ( 1 === $count ) {
				/* translators: 1: site name, 2: proposal ID. */
				$subject = sprintf( __( '[%1$s] Proposal #%2$d is waiting for your approval', 'nexoforge' ), $site, $proposals[0]->ID );
				/* translators: %d: proposal ID. */
				$intro = sprintf( __( 'The AI prepared proposal #%d. Nothing has changed on the site: it only changes if you approve it.', 'nexoforge' ), $proposals[0]->ID );
			} else {
				/* translators: 1: site name, 2: number of proposals. */
				$subject = sprintf( _n( '[%1$s] %2$d proposal is waiting for your approval', '[%1$s] %2$d proposals are waiting for your approval', $count, 'nexoforge' ), $site, $count );
				/* translators: %d: number of proposals. */
				$intro = sprintf( _n( 'The AI prepared %d proposal. Nothing has changed on the site: it only changes if you approve it.', 'The AI prepared %d proposals. Nothing has changed on the site: they only change if you approve them.', $count, 'nexoforge' ), $count );
			}

			// Links first: they are the part of this mail that can be trusted.
			$lines = array( $intro );
			foreach ( $proposals as $proposal ) {
				$lines[] = '';
				/* translators: 1: proposal ID, 2: what the proposal does. */
				$lines[] = sprintf( __( 'Proposal #%1$d: %2$s', 'nexoforge' ), $proposal->ID, self::one_line( $repo->summary( $repo->data( $proposal ) ) ) );
				$lines[] = __( 'Review, approve or reject it:', 'nexoforge' );
				$lines[] = ProposalsScreen::review_url( $proposal->ID, $proposal );
				$preview = Preview::open_url( $proposal->ID );
				if ( null !== $preview ) {
					$lines[] = __( 'Preview it without applying anything:', 'nexoforge' );
					$lines[] = $preview;
				}
			}

			// Then what the AI wrote, as one quoted line each, so it cannot pass for the site's own text.
			$quotes = array();
			foreach ( $proposals as $proposal ) {
				$reason = self::one_line( (string) $repo->data( $proposal )['reason'] );
				if ( '' !== $reason ) {
					/* translators: 1: proposal ID, 2: the reason the AI gave (text written by the AI, not by this site). */
					$quotes[] = sprintf( __( '#%1$d — The AI wrote: "%2$s"', 'nexoforge' ), $proposal->ID, $reason );
				}
			}
			if ( array() !== $quotes ) {
				$lines[] = '';
				$lines   = array_merge( $lines, $quotes );
			}
			return (bool) wp_mail( $user->user_email, $subject, implode( "\n", $lines ) );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/** Text from the AI on a single line: whitespace and control characters collapsed, straight quotes softened so it cannot close its own quotation. */
	private static function one_line( string $text ): string {
		$clean = preg_replace( '/[\s\p{C}]+/u', ' ', $text );
		$clean = null === $clean ? preg_replace( '/[\x00-\x20\x7F]+/', ' ', $text ) : $clean;
		return trim( str_replace( '"', "'", (string) $clean ) );
	}
}
