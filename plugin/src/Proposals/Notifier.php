<?php

namespace NexoForge\Proposals;

use NexoForge\Access\AiUser;
use WP_Post;
use WP_User;

/**
 * Email to the people who may decide a new proposal (S4, S2).
 *
 * Who: the users Review::can_decide() accepts (edit_post on the target, plus delete_post for a deletion;
 * publish_posts of the type for a new page). Candidates are the target's author, then the administrators,
 * then the editors, each group by user ID; a person with another role who may decide (a custom role) is not
 * found by default, add them with the filter. The AI user is never mailed. At most MAX_RECIPIENTS people get
 * a mail, so a site with many editors is not flooded and one proposal cannot trigger an unbounded send; the
 * cap also applies to what the filter returns.
 *
 * Filter `nexoforge_proposal_recipients( list<int> $user_ids, int $proposal_id )`: return the user IDs to
 * mail (return array() to send nothing). Duplicates, unknown users, users without an address, users who may
 * not decide the proposal (the mail carries what it changes) and the AI user are dropped afterwards, and the
 * list is cut at MAX_RECIPIENTS.
 *
 * One plain-text mail per person, in their own language, so addresses are not shared. A mail that cannot be
 * sent never fails the proposal. There is no per-user opt-out: the filter is the switch.
 */
final class Notifier {

	public const FILTER         = 'nexoforge_proposal_recipients';
	public const MAX_RECIPIENTS = 20;

	/** Candidates read per role, before the rights check. */
	private const SCAN = 100;

	public function notify( int $proposal_id ): int {
		$proposals = new Proposals();
		$proposal  = $proposals->find( $proposal_id );
		if ( ! $proposal ) {
			return 0;
		}
		$sent = 0;
		foreach ( $this->recipients( $proposal ) as $user ) {
			$sent += $this->send( $user, $proposal ) ? 1 : 0;
		}
		return $sent;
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

	private function send( WP_User $user, WP_Post $proposal ): bool {
		$switched = function_exists( 'switch_to_user_locale' ) ? switch_to_user_locale( $user->ID ) : false;
		try {
			$repo = new Proposals();
			$data = $repo->data( $proposal );
			$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

			/* translators: 1: site name, 2: proposal ID. */
			$subject = sprintf( __( '[%1$s] Proposal #%2$d is waiting for your approval', 'nexoforge' ), $site, $proposal->ID );
			$lines   = array(
				/* translators: %d: proposal ID. */
				sprintf( __( 'The AI prepared proposal #%d. Nothing has changed on the site: it only changes if you approve it.', 'nexoforge' ), $proposal->ID ),
				'',
				$repo->summary( $data ),
			);
			if ( '' !== (string) $data['reason'] ) {
				/* translators: %s: the reason the AI gave. */
				$lines[] = sprintf( __( 'Reason: %s', 'nexoforge' ), $data['reason'] );
			}
			$lines[]  = '';
			$lines[]  = __( 'Review, approve or reject it:', 'nexoforge' );
			$lines[]  = \NexoForge\Admin\ProposalsScreen::review_url( $proposal->ID );
			$preview = Preview::open_url( $proposal->ID );
			if ( null !== $preview ) {
				$lines[] = '';
				$lines[] = __( 'Preview it without applying anything:', 'nexoforge' );
				$lines[] = $preview;
			}
			return (bool) wp_mail( $user->user_email, $subject, wp_strip_all_tags( implode( "\n", $lines ), false ) );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}
}
