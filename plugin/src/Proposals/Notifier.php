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
 * filter returns. A run attempts at most MAX_PER_RUN mails (sent or failed; the filter
 * `nexoforge_proposal_mail_per_run( int $max )` changes it, minimum 1) and reschedules itself for the rest.
 *
 * Filter `nexoforge_proposal_recipients( list<int> $user_ids, int $proposal_id )`: return the user IDs to
 * mail (return array() to send nothing). Duplicates, unknown users, users without an address, users who may
 * not decide the proposal (the mail carries what it changes) and the AI user are dropped afterwards, and the
 * list is cut at MAX_RECIPIENTS. A filter that throws drops that proposal from the queue; nothing else breaks.
 *
 * State (two non-autoloaded options, removed by uninstall.php): QUEUE_OPTION maps a waiting proposal ID to
 * the user IDs already mailed about it (at most MAX_QUEUE entries, the oldest are dropped first);
 * SENT_OPTION maps "user|group" to the time of the last mail (entries older than the throttle are pruned).
 * process() never writes back the copy it read at the start: after every mail it re-reads both options and
 * changes only its own entries, so a proposal queued during the run survives and a PHP timeout mid-run does
 * not mail anybody twice. The follow-up event is scheduled before the first mail and cleared at the end only
 * when the freshly read queue is empty. WordPress options have no compare-and-swap, so a read-modify-write
 * still has a window of a few milliseconds (queue() and record()): two writers inside it can lose one entry.
 * That is accepted for a notification queue; the proposal itself is always stored.
 *
 * One plain-text mail per person, in their own language, so addresses are not shared. A mail that cannot be
 * sent is not retried and never fails anything. There is no per-user opt-out: the filter is the switch.
 *
 * The AI writes the reason and the titles, so the mail puts the review and preview links first and shows
 * everything the AI wrote (what it proposes, its reason) after them, each on one line, quoted and attributed.
 * When another plugin makes the mail HTML (`wp_mail_content_type`), all text is escaped with esc_html and the
 * links with esc_url.
 */
final class Notifier {

	public const FILTER         = 'nexoforge_proposal_recipients';
	public const PER_RUN_FILTER = 'nexoforge_proposal_mail_per_run';
	public const HOOK           = 'nexoforge_send_proposal_mail';
	public const QUEUE_OPTION   = 'nexoforge_proposal_mail_queue';
	public const SENT_OPTION    = 'nexoforge_proposal_mail_sent';
	public const MAX_RECIPIENTS = 20;
	public const MAX_QUEUE      = 100;
	public const MAX_PER_RUN    = 50;
	public const THROTTLE       = HOUR_IN_SECONDS;
	/** Seconds an event may be overdue before an admin request sends it instead of WP-Cron. */
	public const CATCH_UP_AFTER = 5 * MINUTE_IN_SECONDS;
	/** Lock key (see Lock) held by every run, so the cron event and the admin fallback never run together. */
	public const LOCK = 'mail';

	/** Candidates read per role, before the rights check. */
	private const SCAN = 100;

	/** Entries kept in the throttle state, whatever their age. */
	private const MAX_SENT = 1000;

	public function register(): void {
		// Arguments are ignored: plain do_action() passes '' (a "run now" tool), WP-Cron passes none.
		add_action( self::HOOK, fn() => $this->process(), 10, 0 );
		add_action( 'deactivate_plugin', array( self::class, 'on_deactivate_plugin' ) );
		add_action( 'shutdown', array( self::class, 'on_shutdown' ) );
	}

	/** End of every request: the fallback for sites where WP-Cron does not run (see catch_up()). Never throws. */
	public static function on_shutdown(): void {
		try {
			( new self() )->catch_up();
		} catch ( Throwable $e ) {
			unset( $e ); // a mail problem must never break the end of an admin request
		}
	}

	/**
	 * Sends what waits when the event is more than CATCH_UP_AFTER overdue and this is an admin request by someone
	 * who may edit posts: WP-Cron only runs on requests that execute WordPress, and cached visits do not.
	 *
	 * @param int|null $now For tests; defaults to the current time.
	 * @return int Mails sent.
	 */
	public function catch_up( ?int $now = null ): int {
		$now = is_int( $now ) ? $now : time();
		if ( wp_doing_cron() || ! is_admin() || ! current_user_can( 'edit_posts' ) ) {
			return 0;
		}
		$next = wp_next_scheduled( self::HOOK );
		if ( false === $next || $now - $next <= self::CATCH_UP_AFTER ) {
			return 0;
		}
		return $this->process( $now );
	}

	/** @param string $plugin Basename of the plugin being deactivated. */
	public static function on_deactivate_plugin( $plugin ): void {
		if ( defined( 'NEXOFORGE_FILE' ) && plugin_basename( NEXOFORGE_FILE ) === $plugin ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/** Puts a stored proposal in the mail queue. Cheap, sends nothing, never throws. Re-reads the queue right before writing it. */
	public function queue( int $proposal_id ): void {
		try {
			$queue                 = $this->queue_state(); // read and write back to back: the only window left is the one between these two lines
			$queue[ $proposal_id ] = array();
			$this->save( self::QUEUE_OPTION, array_slice( $queue, -self::MAX_QUEUE, null, true ) );
			$this->schedule( time() );
		} catch ( Throwable $e ) {
			unset( $e ); // the proposal is stored; losing its mail is better than failing the AI's call
		}
	}

	/**
	 * Cron event (and the admin fallback): mails what is waiting and allowed. Sends nothing while another run holds
	 * the lock.
	 *
	 * @param int|null $now For tests; defaults to the current time.
	 * @return int Mails sent.
	 */
	public function process( ?int $now = null ): int {
		$token = Lock::acquire( self::LOCK );
		if ( null === $token ) {
			// Another run is sending. WP-Cron already removed the event that started this call, and the holder may die
			// before rescheduling: keep an event for after its lock can be taken over.
			$this->schedule( time() + Lock::TTL + MINUTE_IN_SECONDS );
			return 0;
		}
		try {
			return $this->run( is_int( $now ) ? $now : time() );
		} finally {
			Lock::release( self::LOCK, $token );
		}
	}

	private function run( int $now ): int {
		$snapshot = $this->queue_state();
		$sent     = $this->fresh_sent( $now );
		$repo     = new Proposals();

		// Before any mail or third-party code: if this run is cut short, another event picks up what is left.
		$this->schedule( max( $now, time() ) + 5 * MINUTE_IN_SECONDS );
		$cap = max( 1, (int) apply_filters( self::PER_RUN_FILTER, self::MAX_PER_RUN ) );

		// Group what waits by person and page.
		$batches = array();
		$drop    = array(); // proposals that need no mail any more
		foreach ( $snapshot as $id => $mailed ) {
			$proposal = $repo->find( (int) $id );
			$status   = $proposal ? $repo->data( $proposal )['status'] : '';
			if ( ! $proposal || ! in_array( $status, array( Proposals::PENDING, Proposals::APPLYING ), true ) ) {
				$drop[ $id ] = true;
				continue;
			}
			try {
				$users = $this->recipients( $proposal );
			} catch ( Throwable $e ) {
				unset( $e );
				$drop[ $id ] = true;
				continue;
			}
			foreach ( $users as $user ) {
				if ( in_array( $user->ID, $mailed, true ) ) {
					continue;
				}
				$key = $user->ID . '|' . $this->group( $proposal );
				$batches[ $key ]['user']        = $user;
				$batches[ $key ]['proposals'][] = $proposal;
			}
		}

		$count    = 0;
		$attempts = 0;
		$retry    = null;
		$keep     = array(); // proposal IDs still owed a mail to someone
		foreach ( $batches as $key => $batch ) {
			$wait = isset( $sent[ $key ] ) ? $sent[ $key ] + self::THROTTLE : $now;
			if ( $wait <= $now && $attempts >= $cap ) {
				$wait = $now + MINUTE_IN_SECONDS;
			}
			if ( $wait > $now ) {
				$retry = null === $retry ? $wait : min( $retry, $wait );
				foreach ( $batch['proposals'] as $proposal ) {
					$keep[ $proposal->ID ] = true;
				}
				continue;
			}
			++$attempts;
			try {
				$count += $this->send( $batch['user'], $batch['proposals'] ) ? 1 : 0;
			} catch ( Throwable $e ) {
				unset( $e ); // not retried: one broken mail must not block the others
			}
			$sent[ $key ] = $now;
			$this->record( $key, $now, $batch['user']->ID, $batch['proposals'] );
		}

		// Remove only what this run settled, from the queue as it is now.
		$queue = $this->queue_state();
		foreach ( array_keys( $snapshot ) as $id ) {
			if ( ! isset( $keep[ $id ] ) ) {
				unset( $queue[ $id ] );
			}
		}
		$this->save( self::QUEUE_OPTION, $queue );
		wp_clear_scheduled_hook( self::HOOK ); // this run consumed the event (WP-Cron has already removed it; a manual call may not have)
		if ( array() !== $queue ) {
			$arrived = array() !== array_diff_key( $queue, $snapshot ); // queued while this run was sending: not looked at yet
			$this->schedule( $arrived || null === $retry ? time() : $retry );
		}
		return $count;
	}

	/**
	 * Saves one finished mail: the throttle time and who has been mailed about each proposal, merged into the
	 * options as they are now.
	 *
	 * @param list<WP_Post> $proposals
	 */
	private function record( string $key, int $now, int $user_id, array $proposals ): void {
		$sent         = $this->fresh_sent( $now );
		$sent[ $key ] = $now;
		arsort( $sent );
		$this->save( self::SENT_OPTION, array_slice( $sent, 0, self::MAX_SENT, true ) );

		$queue = $this->queue_state();
		foreach ( $proposals as $proposal ) {
			if ( isset( $queue[ $proposal->ID ] ) ) {
				$queue[ $proposal->ID ][] = $user_id;
			}
		}
		$this->save( self::QUEUE_OPTION, $queue );
	}

	/** @return array<string,int> The throttle state without the entries whose window has ended. */
	private function fresh_sent( int $now ): array {
		return array_filter( $this->sent_state(), static fn( $at ): bool => is_int( $at ) && $now - $at < self::THROTTLE );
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

			// Trusted part first: the site's own text and links.
			$html  = 'text/plain' !== apply_filters( 'wp_mail_content_type', 'text/plain' );
			$lines = array( $intro );
			foreach ( $proposals as $proposal ) {
				$lines[] = '';
				/* translators: %d: proposal ID. */
				$lines[] = sprintf( __( 'Proposal #%d', 'nexoforge' ), $proposal->ID );
				$lines[] = __( 'Review, approve or reject it:', 'nexoforge' );
				$lines[] = ProposalsScreen::review_url( $proposal->ID, $proposal );
				$preview = Preview::open_url( $proposal->ID );
				if ( null !== $preview ) {
					$lines[] = __( 'Preview it without applying anything:', 'nexoforge' );
					$lines[] = $preview;
				}
			}

			// Then what the AI wrote, as one quoted, attributed line each, so it cannot pass for the site's own text.
			$quotes = array();
			foreach ( $proposals as $proposal ) {
				$data = $repo->data( $proposal );
				/* translators: 1: proposal ID, 2: what the proposal does (text that may contain titles written by the AI, not by this site). */
				$quotes[] = sprintf( __( '#%1$d — The AI proposed: "%2$s"', 'nexoforge' ), $proposal->ID, self::one_line( $repo->summary( $data ) ) );
				$reason   = self::one_line( (string) $data['reason'] );
				if ( '' !== $reason ) {
					/* translators: 1: proposal ID, 2: the reason the AI gave (text written by the AI, not by this site). */
					$quotes[] = sprintf( __( '#%1$d — The AI wrote: "%2$s"', 'nexoforge' ), $proposal->ID, $reason );
				}
			}
			$lines[] = '';
			$lines   = array_merge( $lines, $quotes );

			if ( $html ) {
				$lines = array_map(
					static fn( string $line ): string => preg_match( '#^https?://#i', $line ) ? esc_url( $line ) : esc_html( $line ),
					$lines
				);
				return (bool) wp_mail( $user->user_email, $subject, implode( "<br>\n", $lines ) );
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
