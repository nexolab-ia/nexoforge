<?php

namespace NexoForge\Proposals;

use NexoForge\Content\ContentWriter;
use NexoForge\Content\Posts;
use NexoForge\Content\PreparedContent;
use NexoForge\Snapshots\Snapshots;
use WP_Error;
use WP_Post;
use WP_Post_Type;

/**
 * Deciding proposals (S2, S5.5, S7): who may, and what approving or rejecting does.
 *
 * Who (S2): a user who can `edit_post` the target of an existing page, and, for a proposal that creates a
 * new page, a user who can `publish_posts` of that type. A deletion also needs `delete_post` on the target
 * (trashing is what that capability guards; the AI's proposal does not widen it). If the target is gone
 * only an administrator may still dismiss the proposal.
 *
 * Approve, in order, everything under a per-target lock (see Lock; two approvals for one page never run
 * together) and on freshly read data: refuse a proposal that is not pending; refuse and mark `stale` one
 * whose page changed since it was made (sha256 of post_content, and of the title when the proposal changes
 * it); apply the STORED markup through ContentWriter in strict mode, which snapshots first, so the bytes the
 * reviewer previewed are the bytes that go live and nothing is re-generated; record the review; make the
 * other pending proposals of that page stale; discard the preview clones. A rollback restores through
 * Snapshots::rollback_to(); a deletion snapshots and then moves the page to the trash (never deleted).
 *
 * A new page is created with the status the AI proposed only as far as the approver themselves may set it:
 * without the publish capability, or for a status that cannot be honoured (`future` needs a date a proposal
 * does not carry), it is created as a draft and the result says so. An update keeps the current status then.
 * The new page is authored by the approver.
 *
 * An approval never applies twice. Under the lock, right before anything is written, the proposal is set to
 * `applying` (with the reviewer and the time); after the write and once the applied page is recorded it
 * becomes `approved`. Every one of those writes is checked and a failure surfaces as an error. If the
 * request dies or cannot record the result, the proposal stays `applying`. Approving it again never applies
 * blindly; it settles it from what the page shows (see resume()): a new page carries the proposal id as meta,
 * written in the same insert, and is found; an update, deletion or rollback whose result is on the target
 * (the proposed content or title, the trash, the snapshot's content) is finalized as approved without writing;
 * a target still as it was when the proposal was made, with no snapshot taken since the attempt started, was
 * not written, so it goes back to `pending` and is applied once. Anything else is refused: a person checks the page and rejects it. A clean failure of the
 * apply (the writer, the trash or the rollback returned an error, so nothing was written) puts it back to
 * `pending`, without the reviewer of the failed attempt.
 *
 * What is stored when a new page or update is applied is the markup the update-content pipeline produced,
 * i.e. already sanitised for the AI user (which has no `unfiltered_html`: wp_kses_post() over every HTML
 * attribute value, unsafe URLs refused). Approving by someone who does have `unfiltered_html` therefore
 * adds no bypass: the bytes are not filtered again (that is what makes the preview exact; see
 * Proposals::without_kses) but they were filtered when the AI made them. PreviewTest proves that script,
 * onerror and javascript: never survive the pipeline.
 */
final class Review {

	/** Most proposals per status looked at when counting or listing (newest first). */
	public const SCAN_LIMIT = 500;

	/** Seconds the menu counter is kept per user. */
	public const COUNT_TTL = 60;

	private const GENERATION_OPTION = 'nexoforge_proposals_generation';

	/** Counter scans made in this request (the counter cache is tested through it). */
	public static int $queries = 0;

	/** SCAN_LIMIT, overridable (the `nexoforge_proposal_scan_limit` filter exists for tests and very large sites). */
	public static function scan_limit(): int {
		return max( 1, (int) apply_filters( 'nexoforge_proposal_scan_limit', self::SCAN_LIMIT ) );
	}

	/**
	 * Invalidates every user's cached counter: called when a proposal is created or its status changes.
	 * The cached values are keyed by a generation, so this is one small option write, not one per user.
	 */
	public static function flush_cache(): void {
		update_option( self::GENERATION_OPTION, wp_generate_password( 10, false ), true );
	}

	public static function transient_key( int $user ): string {
		return 'nexoforge_pending_' . $user . '_' . (string) get_option( self::GENERATION_OPTION, '0' );
	}

	/* ---------- who may decide ---------- */

	/**
	 * @param int|null $user Defaults to the current user.
	 */
	public function can_decide( ?WP_Post $proposal, ?int $user = null ): bool {
		$user = $user ?? get_current_user_id();
		if ( ! $proposal || Proposals::POST_TYPE !== $proposal->post_type || $user <= 0 ) {
			return false;
		}
		$data = ( new Proposals() )->data( $proposal );
		if ( Proposals::CREATE === $data['operation'] ) {
			$type = Posts::type_object( (string) $data['type'] );
			return $type && user_can( $user, $type->cap->publish_posts );
		}
		$target = get_post( (int) $data['target'] );
		if ( ! $target ) {
			return user_can( $user, 'manage_options' );
		}
		if ( ! user_can( $user, 'edit_post', $target->ID ) ) {
			return false;
		}
		return Proposals::DELETE !== $data['operation'] || user_can( $user, 'delete_post', $target->ID );
	}

	/* ---------- staleness ---------- */

	/** True when the page this proposal was made against is gone or changed (content, or title when the proposal changes it). */
	public static function is_stale( WP_Post $proposal ): bool {
		$data = ( new Proposals() )->data( $proposal );
		if ( Proposals::CREATE === $data['operation'] ) {
			return false;
		}
		$target = get_post( (int) $data['target'] );
		if ( ! $target || null === $data['base_sha256'] ) {
			return true;
		}
		if ( ! hash_equals( (string) $data['base_sha256'], PreparedContent::fingerprint( (string) $target->post_content ) ) ) {
			return true;
		}
		return null !== $data['base_title_sha256'] && ! hash_equals( (string) $data['base_title_sha256'], hash( 'sha256', (string) $target->post_title ) );
	}

	/** The stored status, with `pending` turned into `stale` when the page changed meanwhile (nothing is written). */
	public static function effective_status( WP_Post $proposal ): string {
		$status = ( new Proposals() )->data( $proposal )['status'];
		return Proposals::PENDING === $status && self::is_stale( $proposal ) ? Proposals::STALE : $status;
	}

	/* ---------- counter ---------- */

	/**
	 * Proposals waiting for the user (pending, or stuck while applying) the user may decide: the bubble on the
	 * menu. A pending proposal whose page changed is left out, as the Pending tab lists it under Stale
	 * (effective_status()). Kept per user for COUNT_TTL seconds and invalidated by flush_cache(); an edit of a
	 * page does not invalidate it, so after one the bubble may lag by up to COUNT_TTL. When the scan limit was
	 * hit the number is a lower bound; see pending_capped().
	 *
	 * @param int|null $user Defaults to the current user.
	 */
	public static function pending_count( ?int $user = null ): int {
		return self::pending( $user )['count'];
	}

	/** True when more proposals exist than were scanned, so pending_count() is "at least". */
	public static function pending_capped( ?int $user = null ): bool {
		return self::pending( $user )['capped'];
	}

	/** @return array{count:int,capped:bool} */
	private static function pending( ?int $user ): array {
		$user = $user ?? get_current_user_id();
		if ( $user <= 0 ) {
			return array( 'count' => 0, 'capped' => false );
		}
		$key    = self::transient_key( $user );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['count'], $cached['capped'] ) ) {
			return array( 'count' => (int) $cached['count'], 'capped' => (bool) $cached['capped'] );
		}
		$count  = 0;
		$capped = false;
		$limit  = self::scan_limit();
		$review = new Review();
		++self::$queries;
		foreach ( array( Proposals::PENDING, Proposals::APPLYING ) as $status ) {
			$found  = ( new Proposals() )->list( array( 'status' => $status, 'limit' => $limit ) );
			$capped = $capped || count( $found ) >= $limit;
			foreach ( $found as $proposal ) {
				if ( $review->can_decide( $proposal, $user ) && ( Proposals::APPLYING === $status || ! self::is_stale( $proposal ) ) ) {
					++$count;
				}
			}
		}
		$result = array( 'count' => $count, 'capped' => $capped );
		set_transient( $key, $result, self::COUNT_TTL );
		return $result;
	}

	/* ---------- status the approver may set ---------- */

	/**
	 * The status to give the page, never beyond what the current user may set.
	 *
	 * @return array{0:?string,1:string} The status, or null when it cannot be applied, and a sentence saying why ('' when fine).
	 */
	public static function resolve_status( string $proposed, WP_Post_Type $type ): array {
		switch ( $proposed ) {
			case 'draft':
			case 'pending':
				return array( $proposed, '' );
			case 'publish':
			case 'private':
				if ( current_user_can( $type->cap->publish_posts ) ) {
					return array( $proposed, '' );
				}
				/* translators: %s: status the proposal asked for (publish, private). */
				return array( null, sprintf( __( 'You cannot publish this type of content, so the status "%s" was not applied.', 'nexoforge' ), $proposed ) );
			case 'future':
				return array( null, __( 'Scheduling needs a date, which a proposal does not carry, so the status "future" was not applied.', 'nexoforge' ) );
		}
		return array( null, __( 'The proposal asked for a status that does not exist, so it was not applied.', 'nexoforge' ) );
	}

	/* ---------- approve ---------- */

	/**
	 * Applies a proposal as the current user.
	 *
	 * @return array{id:int,note:string}|WP_Error The page that was created or changed, and a note ('' when nothing to add).
	 */
	public function approve( int $id ) {
		$proposals = new Proposals();
		$proposal  = $proposals->find( $id );
		if ( ! $proposal ) {
			return Proposals::not_found( $id );
		}
		if ( ! $this->can_decide( $proposal ) ) {
			return self::forbidden();
		}
		$data = $proposals->data( $proposal );
		$key  = (int) $data['target'] > 0 ? Lock::for_target( (int) $data['target'] ) : Lock::for_proposal( $id );
		$lock = Lock::acquire( $key );
		if ( null === $lock ) {
			return self::busy();
		}
		try {
			$result = $this->approve_locked( $id );
		} finally {
			Lock::release( $key, $lock );
			self::flush_cache();
		}
		if ( ! is_wp_error( $result ) ) {
			Preview::discard_for_proposal( $id );
		}
		return $result;
	}

	/** @return array{id:int,note:string}|WP_Error */
	private function approve_locked( int $id ) {
		$proposals = new Proposals();
		$proposal  = self::fresh( $id );
		if ( ! $proposal || Proposals::POST_TYPE !== $proposal->post_type ) {
			return Proposals::not_found( $id );
		}
		$data = $proposals->data( $proposal );
		if ( Proposals::APPLYING === $data['status'] ) {
			return $this->resume( $id, $data );
		}
		if ( Proposals::PENDING !== $data['status'] ) {
			return Proposals::STALE === $data['status'] ? self::stale() : self::decided();
		}
		$target = null;
		if ( Proposals::CREATE !== $data['operation'] ) {
			$target = self::fresh( (int) $data['target'] );
			if ( ! $target || self::is_stale( $proposal ) ) {
				$proposals->set_status( $id, Proposals::STALE );
				return self::stale();
			}
		}

		// From here the page may change: record that, and refuse to go on when that cannot be recorded.
		$marked = $proposals->set_status( $id, Proposals::APPLYING, get_current_user_id() );
		if ( is_wp_error( $marked ) ) {
			return $marked;
		}
		switch ( $data['operation'] ) {
			case Proposals::CREATE:
				$result = $this->apply_create( $proposal, $data );
				break;
			case Proposals::UPDATE:
				$result = $this->apply_update( $proposal, $data, $target );
				break;
			case Proposals::DELETE:
				$result = $this->apply_delete( $target );
				break;
			default:
				$result = $this->apply_rollback( $proposal, $data, $target );
		}
		if ( is_wp_error( $result ) ) {
			if ( in_array( $result->get_error_code(), array( 'nexoforge_proposal_stale', 'nexoforge_stale_content' ), true ) ) {
				$proposals->set_status( $id, Proposals::STALE ); // ContentWriter's strict check caught a change the fingerprint above did not
				return self::stale();
			}
			$proposals->set_status( $id, Proposals::PENDING ); // nothing was written; if even this fails it stays `applying`, which is the safe side
			return $result;
		}

		// A failure below leaves `applying`: the page changed, so it must not be applied again.
		return $this->finish( $id, $result, $target, get_current_user_id() );
	}

	/**
	 * Records an applied proposal as approved and makes the other pending proposals of its page stale.
	 *
	 * @param array{id:int,note:string} $result
	 * @return array{id:int,note:string}|WP_Error
	 */
	private function finish( int $id, array $result, ?WP_Post $target, int $reviewer ) {
		$proposals = new Proposals();
		$recorded  = $proposals->set_applied( $id, $result['id'] );
		if ( ! is_wp_error( $recorded ) ) {
			$recorded = $proposals->set_status( $id, Proposals::APPROVED, $reviewer );
		}
		if ( is_wp_error( $recorded ) ) {
			return $recorded;
		}
		if ( $target ) {
			// The page just changed under every other open proposal about it (a deletion or a title change leaves the content alone, so this is explicit).
			foreach ( $proposals->list( array( 'target' => $target->ID, 'status' => Proposals::PENDING ) ) as $other ) {
				if ( $other->ID !== $id ) {
					$proposals->set_status( $other->ID, Proposals::STALE );
				}
			}
		}
		return $result;
	}

	/**
	 * A proposal found while `applying`: an earlier approval started and did not finish recording. Settled from
	 * what the page shows, never by applying blindly: its result is there → approved (credited to the earlier
	 * reviewer), nothing written; the target is as it was when the proposal was made → back to `pending` and
	 * applied once now; anything else → refused, a person checks the page.
	 *
	 * @param array<string,mixed> $data
	 * @return array{id:int,note:string}|WP_Error
	 */
	private function resume( int $id, array $data ) {
		$reviewer = (int) $data['reviewer'] > 0 ? (int) $data['reviewer'] : get_current_user_id();
		if ( Proposals::CREATE === $data['operation'] ) {
			$page = ( new Proposals() )->created_page( $id );
			if ( $page <= 0 ) {
				// No page carries the marker; the earlier request may still be running, so nothing is created now.
				return new WP_Error( 'nexoforge_proposal_applying', __( 'An earlier approval of this proposal did not finish and its page was not found, so nothing was created. Wait a minute and approve it again, or check the site and reject this proposal.', 'nexoforge' ) );
			}
			return $this->finish( $id, array( 'id' => $page, 'note' => __( 'An earlier approval had already created this page, so nothing was created again; the proposal is now marked as approved.', 'nexoforge' ) ), null, $reviewer );
		}
		$proposal = self::fresh( $id );
		$target   = self::fresh( (int) $data['target'] );
		if ( ! $proposal || ! $target ) {
			return self::applying();
		}
		if ( self::was_applied( $proposal, $data, $target ) ) {
			return $this->finish( $id, array( 'id' => $target->ID, 'note' => __( 'An earlier approval had already applied this change, so nothing was applied again; the proposal is now marked as approved.', 'nexoforge' ) ), $target, $reviewer );
		}
		if ( self::is_stale( $proposal ) || self::attempt_reached_write( $data, $target ) ) {
			return self::applying();
		}
		// The target is as it was when the proposal was made and the attempt took no snapshot of it, so it wrote nothing.
		$back = ( new Proposals() )->set_status( $id, Proposals::PENDING );
		return is_wp_error( $back ) ? $back : $this->approve_locked( $id );
	}

	/**
	 * True when the target has a snapshot taken since the attempt started (every write of an approval snapshots
	 * first), or when the start is unknown. The target then looking untouched means someone undid the write
	 * (put the content back, restored it from the trash), or the attempt is still running: neither may be
	 * overridden by applying again. Same-second snapshots count, which errs on the refusing side.
	 *
	 * @param array<string,mixed> $data
	 */
	private static function attempt_reached_write( array $data, WP_Post $target ): bool {
		$started = strtotime( (string) $data['reviewed_at'] );
		if ( false === $started ) {
			return true;
		}
		foreach ( ( new Snapshots() )->for_post( $target->ID ) as $snapshot ) {
			if ( strtotime( $snapshot->post_date_gmt . ' UTC' ) >= $started ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True when the target shows the result of this (update, delete or rollback) proposal. A field decides only
	 * when the proposal changes it relative to the page it was made against (the content when its fingerprint
	 * differs from base_sha256, the title when its hash differs from base_title_sha256): a field the proposal
	 * leaves as it was says nothing about whether the write happened. Applied means at least one field decides
	 * and every deciding field is on the target. With no deciding field (a status-only update, or a change that
	 * only repeats the base) this is false: resume() then refuses it once the attempt took its snapshot
	 * (attempt_reached_write), and applies it once more otherwise.
	 *
	 * @param array<string,mixed> $data
	 */
	private static function was_applied( WP_Post $proposal, array $data, WP_Post $target ): bool {
		if ( Proposals::DELETE === $data['operation'] ) {
			return 'trash' === $target->post_status;
		}
		if ( Proposals::UPDATE !== $data['operation'] && Proposals::ROLLBACK !== $data['operation'] ) {
			return false;
		}
		$deciding = 0;
		if ( Proposals::ROLLBACK === $data['operation'] || $data['has_content'] ) {
			$proposed = PreparedContent::fingerprint( (string) $proposal->post_content );
			if ( null === $data['base_sha256'] || ! hash_equals( (string) $data['base_sha256'], $proposed ) ) {
				++$deciding;
				if ( ! hash_equals( $proposed, PreparedContent::fingerprint( (string) $target->post_content ) ) ) {
					return false;
				}
			}
		}
		if ( null !== $data['title'] && ( null === $data['base_title_sha256'] || ! hash_equals( (string) $data['base_title_sha256'], hash( 'sha256', (string) $data['title'] ) ) ) ) {
			++$deciding;
			if ( (string) $data['title'] !== $target->post_title ) {
				return false;
			}
		}
		return $deciding > 0;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array{id:int,note:string}|WP_Error
	 */
	private function apply_create( WP_Post $proposal, array $data ) {
		$type = Posts::type_object( (string) $data['type'] );
		if ( ! $type ) {
			return new WP_Error( 'nexoforge_proposal_invalid', __( 'This type of content is not available anymore.', 'nexoforge' ) );
		}
		list( $status, $note ) = self::resolve_status( (string) ( $data['proposed_status'] ?? 'draft' ), $type );
		if ( null === $status ) {
			$status = 'draft';
			$note  .= ' ' . __( 'It was created as a draft.', 'nexoforge' );
		}
		$created = Proposals::without_kses(
			static fn() => ( new ContentWriter() )->apply(
				null,
				new PreparedContent( $proposal->post_content, $data['warnings'] ),
				array(
					'type'   => $type->name,
					'title'  => (string) $data['title'],
					'status'   => $status,
					'proposal' => $proposal->ID,
				)
			)
		);
		return is_wp_error( $created ) ? $created : array( 'id' => (int) $created['id'], 'note' => trim( $note ) );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array{id:int,note:string}|WP_Error
	 */
	private function apply_update( WP_Post $proposal, array $data, WP_Post $target ) {
		$fields = array();
		$note   = '';
		if ( null !== $data['title'] ) {
			$fields['title'] = (string) $data['title'];
		}
		$type = get_post_type_object( $target->post_type );
		if ( null !== $data['proposed_status'] && $type ) {
			list( $status, $why ) = self::resolve_status( (string) $data['proposed_status'], $type );
			if ( null === $status ) {
				$note = trim( $why . ' ' . __( 'The current status was kept.', 'nexoforge' ) );
			} elseif ( $status !== $target->post_status ) {
				$fields['status'] = $status;
			}
		}
		$prepared = $data['has_content'] ? new PreparedContent( $proposal->post_content, $data['warnings'], $data['base_sha256'] ) : null;
		if ( ! $prepared && array() === $fields ) {
			return array( 'id' => $target->ID, 'note' => $note );
		}
		$written = Proposals::without_kses( static fn() => ( new ContentWriter() )->apply( $target, $prepared, $fields, true ) );
		return is_wp_error( $written ) ? $written : array( 'id' => $target->ID, 'note' => $note );
	}

	/** @return array{id:int,note:string}|WP_Error */
	private function apply_delete( WP_Post $target ) {
		if ( 'trash' === $target->post_status ) {
			return self::stale();
		}
		// wp_trash_post() deletes for good when the trash is disabled; a proposal never may.
		if ( ! EMPTY_TRASH_DAYS ) {
			return new WP_Error( 'nexoforge_no_trash', __( 'The trash is disabled on this site, so the content was not deleted.', 'nexoforge' ) );
		}
		$snapshot = ( new Snapshots() )->take( $target->ID, 'delete' );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		if ( ! wp_trash_post( $target->ID ) ) {
			return new WP_Error( 'nexoforge_trash_failed', __( 'The content could not be moved to the trash.', 'nexoforge' ) );
		}
		return array( 'id' => $target->ID, 'note' => '' );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array{id:int,note:string}|WP_Error
	 */
	private function apply_rollback( WP_Post $proposal, array $data, WP_Post $target ) {
		$snapshots = new Snapshots();
		$snapshot  = $snapshots->get( (int) $data['snapshot_id'] );
		if ( ! $snapshot || (int) $snapshot->post_parent !== $target->ID || $snapshot->post_content !== $proposal->post_content ) {
			return new WP_Error( 'nexoforge_proposal_snapshot_missing', __( 'The snapshot this proposal would restore no longer exists or changed, so nothing was restored.', 'nexoforge' ) );
		}
		$rolled = $snapshots->rollback_to( $snapshot );
		return is_wp_error( $rolled ) ? $rolled : array( 'id' => (int) $rolled['id'], 'note' => Snapshots::downgrade_note( $rolled['downgraded'] ) );
	}

	/* ---------- reject ---------- */

	/**
	 * Rejects a pending, stale or stuck (`applying`) proposal as the current user; the comment is plain text, capped, and the AI can read it.
	 *
	 * @return true|WP_Error
	 */
	public function reject( int $id, string $comment = '' ) {
		$proposals = new Proposals();
		$proposal  = $proposals->find( $id );
		if ( ! $proposal ) {
			return Proposals::not_found( $id );
		}
		if ( ! $this->can_decide( $proposal ) ) {
			return self::forbidden();
		}
		$data = $proposals->data( $proposal );
		$key  = (int) $data['target'] > 0 ? Lock::for_target( (int) $data['target'] ) : Lock::for_proposal( $id );
		$lock = Lock::acquire( $key );
		if ( null === $lock ) {
			return self::busy();
		}
		try {
			$fresh = self::fresh( $id );
			if ( ! $fresh ) {
				return Proposals::not_found( $id );
			}
			$status = $proposals->data( $fresh )['status'];
			if ( ! in_array( $status, array( Proposals::PENDING, Proposals::STALE, Proposals::APPLYING ), true ) ) {
				return self::decided();
			}
			$done = $proposals->set_status( $id, Proposals::REJECTED, get_current_user_id(), $comment );
		} finally {
			Lock::release( $key, $lock );
			self::flush_cache();
		}
		if ( ! is_wp_error( $done ) ) {
			Preview::discard_for_proposal( $id );
		}
		return $done;
	}

	/* ---------- helpers ---------- */

	/** A post read again from the database (another request may have changed it while this one waited for the lock). */
	private static function fresh( int $id ): ?WP_Post {
		if ( $id <= 0 ) {
			return null;
		}
		clean_post_cache( $id );
		$post = get_post( $id );
		return $post instanceof WP_Post ? $post : null;
	}

	private static function forbidden(): WP_Error {
		return new WP_Error( 'nexoforge_proposal_forbidden', __( 'You are not allowed to decide this proposal.', 'nexoforge' ) );
	}

	private static function busy(): WP_Error {
		return new WP_Error( 'nexoforge_proposal_busy', __( 'Someone else is deciding a proposal for this page right now. Wait a moment and try again; nothing was applied.', 'nexoforge' ) );
	}

	private static function decided(): WP_Error {
		return new WP_Error( 'nexoforge_proposal_decided', __( 'This proposal was already decided, so nothing was applied.', 'nexoforge' ) );
	}

	/** The message for a proposal stuck in `applying` (also shown on its row in the screen). */
	public static function applying_message(): string {
		return __( 'An earlier approval of this proposal did not finish. Approve it again: if the change is already on the page it is only recorded, and if the page was not touched it is applied once. If the page changed in another way, check the page, then reject this proposal.', 'nexoforge' );
	}

	private static function applying(): WP_Error {
		return new WP_Error( 'nexoforge_proposal_applying', __( 'An earlier approval of this proposal did not finish, and the page does not show whether its change was written, so it was not applied again. Check the page, then reject this proposal.', 'nexoforge' ) );
	}

	private static function stale(): WP_Error {
		return new WP_Error( 'nexoforge_proposal_stale', __( 'The page changed after this proposal was made, so it was not applied. You can reject it; ask the AI to prepare it again from the current page.', 'nexoforge' ) );
	}
}
