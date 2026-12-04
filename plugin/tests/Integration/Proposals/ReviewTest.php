<?php

namespace NexoForge\Tests\Integration\Proposals;

use NexoForge\Access\AiUser;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Abilities;
use NexoForge\Proposals\Lock;
use NexoForge\Proposals\Preview;
use NexoForge\Proposals\Proposals;
use NexoForge\Proposals\Review;
use NexoForge\Snapshots\Snapshots;
use WP_UnitTestCase;

/**
 * S2, S5.5, S7 (T5): who may decide a proposal, and what approving or rejecting does. Plain block
 * markup is enough: a proposal stores whatever bytes the pipeline produced and apply must keep them.
 */
final class ReviewTest extends WP_UnitTestCase {

	private const LIVE     = '<!-- wp:paragraph --><p>LIVE-MARK</p><!-- /wp:paragraph -->';
	private const PROPOSED = "<!-- wp:paragraph -->\n<p class=\"x\">PROPOSED-MARK &amp; \"quoted\" \xE2\x9C\x93</p>\n<!-- /wp:paragraph -->";

	private int $ai          = 0;
	private int $admin       = 0;
	private int $editor      = 0;
	private int $editor2     = 0;
	private int $author      = 0;
	private int $author2     = 0;
	private int $contributor = 0;
	private int $subscriber  = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( AiUser::ACCESS_OPTION );
		$this->ai          = ( new AiUser() )->create_ai_user();
		$this->admin       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->editor2     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->author      = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->author2     = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->subscriber  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Review::flush_cache();
	}

	public function tear_down(): void {
		Review::flush_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function page( string $type = 'page', int $author = 0, string $content = self::LIVE, string $status = 'publish', string $title = 'Live title' ): \WP_Post {
		wp_set_current_user( $this->admin );
		return get_post(
			wp_insert_post(
				wp_slash( array( 'post_type' => $type, 'post_title' => $title, 'post_status' => $status, 'post_content' => $content, 'post_author' => $author ?: $this->admin ) )
			)
		);
	}

	/** @param array<string,mixed> $args */
	private function proposal( array $args ): int {
		wp_set_current_user( $this->ai );
		$op = $args['operation'];
		if ( ! array_key_exists( 'prepared', $args ) && in_array( $op, array( 'create', 'update' ), true ) && empty( $args['no_body'] ) ) {
			$args['prepared'] = new PreparedContent( self::PROPOSED, array( 'a warning' ) );
		}
		unset( $args['no_body'] );
		$args += array( 'reason' => 'Because' );
		$id = ( new Proposals() )->create( $args );
		$this->assertIsInt( $id );
		Review::flush_cache();
		return $id;
	}

	private function update_for( \WP_Post $page, array $extra = array() ): int {
		return $this->proposal( array( 'operation' => 'update', 'target' => $page ) + $extra );
	}

	private function create_for( string $type = 'page', string $status = 'publish', string $title = 'Brand new' ): int {
		return $this->proposal( array( 'operation' => 'create', 'type' => $type, 'title' => $title, 'status' => $status ) );
	}

	private function fresh( int $id ): \WP_Post {
		clean_post_cache( $id );
		return get_post( $id );
	}

	private function status( int $proposal ): string {
		clean_post_cache( $proposal );
		return ( new Proposals() )->data( ( new Proposals() )->find( $proposal ) )['status'];
	}

	private function approve_as( int $user, int $proposal ) {
		wp_set_current_user( $user );
		return ( new Review() )->approve( $proposal );
	}

	/* ---------- S2: who may decide ---------- */

	public function test_who_may_decide_an_update_of_an_existing_page_or_post(): void {
		$page = $this->page( 'page' );
		$post = $this->page( 'post', $this->author );
		$on_page = $this->update_for( $page );
		$on_post = $this->update_for( $post );
		$review  = new Review();

		$allowed = array(
			'page' => array( 'admin' => true, 'editor' => true, 'author' => false, 'contributor' => false, 'subscriber' => false, 'author2' => false ),
			'post' => array( 'admin' => true, 'editor' => true, 'author' => true, 'contributor' => false, 'subscriber' => false, 'author2' => false ),
		);
		foreach ( array( 'page' => $on_page, 'post' => $on_post ) as $kind => $id ) {
			foreach ( $allowed[ $kind ] as $who => $expected ) {
				$user = $this->$who;
				wp_set_current_user( $user );
				$this->assertSame( $expected, $review->can_decide( ( new Proposals() )->find( $id ) ), $kind . ' / ' . $who );
			}
		}
	}

	public function test_who_may_decide_a_new_page_needs_publish_of_the_type_not_create(): void {
		$new_page = $this->create_for( 'page' );
		$new_post = $this->create_for( 'post' );
		$review   = new Review();

		$expected = array(
			'page' => array( 'admin' => true, 'editor' => true, 'author' => false, 'contributor' => false, 'subscriber' => false ),
			'post' => array( 'admin' => true, 'editor' => true, 'author' => true, 'contributor' => false, 'subscriber' => false ),
		);
		foreach ( array( 'page' => $new_page, 'post' => $new_post ) as $kind => $id ) {
			foreach ( $expected[ $kind ] as $who => $allowed ) {
				wp_set_current_user( $this->$who );
				$this->assertSame( $allowed, $review->can_decide( ( new Proposals() )->find( $id ) ), $kind . ' / ' . $who );
			}
		}
	}

	public function test_nobody_can_decide_without_being_logged_in_and_a_missing_proposal_is_not_decidable(): void {
		$id = $this->update_for( $this->page() );
		wp_set_current_user( 0 );
		$this->assertFalse( ( new Review() )->can_decide( ( new Proposals() )->find( $id ) ) );
		$this->assertWPError( ( new Review() )->approve( $id ) );
		$this->assertWPError( ( new Review() )->approve( 999999 ) );
	}

	public function test_approve_and_reject_refuse_those_who_cannot_decide_and_change_nothing(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		foreach ( array( 'author', 'contributor', 'subscriber' ) as $who ) {
			$approved = $this->approve_as( $this->$who, $id );
			$this->assertWPError( $approved );
			$this->assertSame( 'nexoforge_proposal_forbidden', $approved->get_error_code(), $who );
			wp_set_current_user( $this->$who );
			$rejected = ( new Review() )->reject( $id, 'no' );
			$this->assertSame( 'nexoforge_proposal_forbidden', $rejected->get_error_code(), $who );
		}
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
		$this->assertSame( 'pending', $this->status( $id ) );
		$this->assertCount( 0, ( new Snapshots() )->for_post( $page->ID ) );
		$this->assertSame( 0, ( new Proposals() )->data( ( new Proposals() )->find( $id ) )['reviewer'] );
	}

	/* ---------- approve per operation ---------- */

	public function test_approving_an_update_applies_the_stored_bytes_after_a_snapshot(): void {
		$page = $this->page();
		$id   = $this->update_for( $page, array( 'title' => 'New title', 'status' => 'draft' ) );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertNotWPError( $result );
		$now = $this->fresh( $page->ID );
		$this->assertSame( self::PROPOSED, $now->post_content, 'the previewed bytes are the applied bytes' );
		$this->assertSame( 'New title', $now->post_title );
		$this->assertSame( 'draft', $now->post_status );
		$snaps = ( new Snapshots() )->for_post( $page->ID );
		$this->assertCount( 1, $snaps, 'a snapshot was taken first' );
		$this->assertSame( self::LIVE, $snaps[0]->post_content, 'and holds what was live before' );
		$this->assertSame( 'on', get_post_meta( $page->ID, '_et_pb_use_divi_5', true ) );

		$data = ( new Proposals() )->data( $this->fresh( $id ) );
		$this->assertSame( array( 'approved', $this->editor ), array( $data['status'], $data['reviewer'] ) );
		$this->assertNotSame( '', $data['reviewed_at'] );
		$this->assertSame( $page->ID, $data['applied'], 'the decided list links to the page that changed' );
	}

	public function test_approving_a_title_only_update_leaves_the_content_alone(): void {
		$page = $this->page();
		$id   = $this->update_for( $page, array( 'title' => 'Only a title', 'no_body' => true ) );

		$this->assertNotWPError( $this->approve_as( $this->editor, $id ) );

		$now = $this->fresh( $page->ID );
		$this->assertSame( array( self::LIVE, 'Only a title', 'publish' ), array( $now->post_content, $now->post_title, $now->post_status ) );
		$this->assertCount( 1, ( new Snapshots() )->for_post( $page->ID ) );
	}

	public function test_approving_a_new_page_creates_it_with_the_stored_bytes_and_the_proposed_status(): void {
		$id = $this->create_for( 'page', 'publish', 'Brand new' );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertNotWPError( $result );
		$created = $this->fresh( $result['id'] );
		$this->assertSame( array( 'page', 'Brand new', 'publish', self::PROPOSED ), array( $created->post_type, $created->post_title, $created->post_status, $created->post_content ) );
		$this->assertSame( 'on', get_post_meta( $created->ID, '_et_pb_use_divi_5', true ) );
		$data = ( new Proposals() )->data( $this->fresh( $id ) );
		$this->assertSame( array( 'approved', $this->editor, $created->ID ), array( $data['status'], $data['reviewer'], $data['applied'] ) );
		$this->assertSame( '', $result['note'] );
	}

	public function test_a_new_page_is_stored_byte_exact_even_for_a_user_without_unfiltered_html(): void {
		$id = $this->create_for( 'post', 'draft' );
		$this->assertTrue( user_can( $this->author, 'publish_posts' ) );
		$result = $this->approve_as( $this->author, $id );

		$this->assertNotWPError( $result );
		$this->assertSame( self::PROPOSED, $this->fresh( $result['id'] )->post_content );
	}

	public function test_the_status_an_approver_may_set_never_goes_beyond_their_capabilities(): void {
		$page = get_post_type_object( 'page' );

		wp_set_current_user( $this->contributor );
		$this->assertSame( array( null, true ), $this->shape( Review::resolve_status( 'publish', $page ) ), 'cannot publish' );
		$this->assertSame( array( null, true ), $this->shape( Review::resolve_status( 'private', $page ) ) );
		$this->assertSame( array( 'draft', false ), $this->shape( Review::resolve_status( 'draft', $page ) ) );
		$this->assertSame( array( 'pending', false ), $this->shape( Review::resolve_status( 'pending', $page ) ) );

		wp_set_current_user( $this->editor );
		$this->assertSame( array( 'publish', false ), $this->shape( Review::resolve_status( 'publish', $page ) ) );
		$this->assertSame( array( 'private', false ), $this->shape( Review::resolve_status( 'private', $page ) ) );
		$this->assertSame( array( null, true ), $this->shape( Review::resolve_status( 'future', $page ) ), 'no date to schedule: never published by accident' );
	}

	/** @param array{0:?string,1:string} $resolved @return array{0:?string,1:bool} */
	private function shape( array $resolved ): array {
		return array( $resolved[0], '' !== $resolved[1] );
	}

	public function test_a_new_page_that_asked_for_a_status_that_cannot_be_honoured_is_created_as_a_draft_and_says_so(): void {
		$id = $this->create_for( 'page', 'future' );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertNotWPError( $result );
		$this->assertSame( 'draft', $this->fresh( $result['id'] )->post_status );
		$this->assertNotSame( '', $result['note'] );
		$this->assertStringContainsString( 'draft', $result['note'] );
	}

	public function test_an_update_that_asks_for_a_status_the_approver_may_not_set_keeps_the_current_status(): void {
		$post = $this->page( 'post', $this->author );
		$id   = $this->update_for( $post, array( 'status' => 'future' ) );

		$result = $this->approve_as( $this->author, $id );

		$this->assertNotWPError( $result );
		$this->assertSame( 'publish', $this->fresh( $post->ID )->post_status );
		$this->assertSame( self::PROPOSED, $this->fresh( $post->ID )->post_content );
		$this->assertNotSame( '', $result['note'] );
	}

	public function test_approving_a_deletion_moves_to_the_trash_after_a_snapshot(): void {
		$page = $this->page();
		$id   = $this->proposal( array( 'operation' => 'delete', 'target' => $page ) );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertNotWPError( $result );
		$this->assertSame( 'trash', get_post_status( $page->ID ) );
		$this->assertNotNull( get_post( $page->ID ), 'never deleted for good' );
		$snaps = ( new Snapshots() )->for_post( $page->ID );
		$this->assertCount( 1, $snaps );
		$this->assertSame( self::LIVE, $snaps[0]->post_content );
		$this->assertSame( 'approved', $this->status( $id ) );
		$this->assertSame( $page->ID, ( new Proposals() )->data( $this->fresh( $id ) )['applied'] );
	}

	public function test_a_deletion_is_decided_by_those_who_may_delete_the_page(): void {
		$post = $this->page( 'post', $this->author );
		$id   = $this->proposal( array( 'operation' => 'delete', 'target' => $post ) );

		$this->assertTrue( user_can( $this->author, 'delete_post', $post->ID ) );
		$this->assertNotWPError( $this->approve_as( $this->author, $id ) );
		$this->assertSame( 'trash', get_post_status( $post->ID ) );
	}

	public function test_approving_a_deletion_of_a_page_already_in_the_trash_is_refused_and_marks_it_stale(): void {
		$page = $this->page();
		$id   = $this->proposal( array( 'operation' => 'delete', 'target' => $page ) );
		wp_trash_post( $page->ID );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertWPError( $result );
		$this->assertSame( 'stale', $this->status( $id ) );
	}

	public function test_approving_a_rollback_restores_the_snapshot_through_snapshots_after_a_new_snapshot(): void {
		$page = $this->page();
		wp_set_current_user( $this->admin );
		$snapshot = ( new Snapshots() )->take( $page->ID, 'update' );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => '<!-- wp:paragraph --><p>V2</p><!-- /wp:paragraph -->', 'post_title' => 'V2 title' ) ) );
		$id = $this->proposal( array( 'operation' => 'rollback', 'target' => $this->fresh( $page->ID ), 'snapshot_id' => $snapshot ) );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertNotWPError( $result );
		$now = $this->fresh( $page->ID );
		$this->assertSame( array( self::LIVE, 'Live title' ), array( $now->post_content, $now->post_title ) );
		$this->assertCount( 2, ( new Snapshots() )->for_post( $page->ID ), 'the state before the rollback was saved too' );
		$this->assertSame( 'approved', $this->status( $id ) );
		$this->assertSame( $page->ID, ( new Proposals() )->data( $this->fresh( $id ) )['applied'] );
	}

	public function test_a_rollback_whose_snapshot_is_gone_is_refused_and_nothing_changes(): void {
		$page = $this->page();
		wp_set_current_user( $this->admin );
		$snapshot = ( new Snapshots() )->take( $page->ID, 'update' );
		$id       = $this->proposal( array( 'operation' => 'rollback', 'target' => $page, 'snapshot_id' => $snapshot ) );
		wp_delete_post( $snapshot, true );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertWPError( $result );
		$this->assertSame( 'pending', $this->status( $id ) );
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
	}

	/* ---------- staleness ---------- */

	public function test_a_proposal_whose_page_changed_is_stale_and_cannot_be_approved(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		$this->assertSame( 'pending', Review::effective_status( ( new Proposals() )->find( $id ) ) );

		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => '<!-- wp:paragraph --><p>EDITED BY A PERSON</p><!-- /wp:paragraph -->' ) ) );
		$this->assertSame( 'stale', Review::effective_status( ( new Proposals() )->find( $id ) ), 'computed on list' );
		$this->assertSame( 'pending', $this->status( $id ), 'listing writes nothing' );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_proposal_stale', $result->get_error_code() );
		$this->assertStringContainsString( 'EDITED BY A PERSON', $this->fresh( $page->ID )->post_content );
		$this->assertSame( 'stale', $this->status( $id ), 'marked stale' );
		$this->assertCount( 0, ( new Snapshots() )->for_post( $page->ID ), 'nothing snapshotted or written' );
		$this->assertWPError( $this->approve_as( $this->editor, $id ), 'a stale proposal stays refused' );
	}

	public function test_a_title_change_after_a_title_proposal_makes_it_stale(): void {
		$page = $this->page();
		$id   = $this->update_for( $page, array( 'title' => 'Proposed', 'no_body' => true ) );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_title' => 'Changed by a person' ) ) );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertSame( 'nexoforge_proposal_stale', $result->get_error_code() );
		$this->assertSame( 'Changed by a person', $this->fresh( $page->ID )->post_title );
	}

	public function test_a_trashed_or_deleted_target_makes_the_proposal_stale(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		wp_delete_post( $page->ID, true );

		$this->assertSame( 'stale', Review::effective_status( ( new Proposals() )->find( $id ) ) );
		wp_set_current_user( $this->admin );
		$this->assertWPError( ( new Review() )->approve( $id ) );
	}

	public function test_a_stale_proposal_can_still_be_rejected(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => 'changed' ) ) );
		wp_set_current_user( $this->editor );

		$this->assertTrue( ( new Review() )->reject( $id, 'The page moved on' ) );
		$this->assertSame( 'rejected', $this->status( $id ) );
	}

	public function test_approving_a_proposal_makes_the_other_pending_ones_of_the_same_page_stale(): void {
		$page  = $this->page();
		$first = $this->update_for( $page );
		$title = $this->update_for( $page, array( 'title' => 'T', 'no_body' => true ) );
		$del   = $this->proposal( array( 'operation' => 'delete', 'target' => $page ) );
		$other = $this->update_for( $this->page( 'page', 0, self::LIVE, 'publish', 'Other page' ) );

		$this->assertNotWPError( $this->approve_as( $this->editor, $first ) );

		$this->assertSame( array( 'stale', 'stale', 'pending' ), array( $this->status( $title ), $this->status( $del ), $this->status( $other ) ) );
		$this->assertSame( 'approved', $this->status( $first ) );
	}

	public function test_approving_a_deletion_also_makes_the_siblings_stale_though_the_content_is_unchanged(): void {
		$page    = $this->page();
		$del     = $this->proposal( array( 'operation' => 'delete', 'target' => $page ) );
		$sibling = $this->update_for( $page, array( 'title' => 'T', 'no_body' => true ) );

		$this->assertNotWPError( $this->approve_as( $this->editor, $del ) );

		$this->assertSame( 'stale', $this->status( $sibling ) );
	}

	/* ---------- lock and idempotency ---------- */

	public function test_while_the_target_lock_is_held_an_approval_is_refused_and_nothing_applies(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		$held = Lock::acquire( Lock::for_target( $page->ID ) );
		$this->assertNotNull( $held );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_proposal_busy', $result->get_error_code() );
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
		$this->assertSame( 'pending', $this->status( $id ) );
		$this->assertCount( 0, ( new Snapshots() )->for_post( $page->ID ) );

		wp_set_current_user( $this->editor );
		$this->assertSame( 'nexoforge_proposal_busy', ( new Review() )->reject( $id, '' )->get_error_code(), 'a rejection waits for the same lock' );

		Lock::release( Lock::for_target( $page->ID ), $held );
		$this->assertNotWPError( $this->approve_as( $this->editor, $id ) );
	}

	public function test_two_proposals_for_the_same_page_only_the_first_apply_wins(): void {
		$page   = $this->page();
		$first  = $this->update_for( $page );
		$second = $this->update_for( $page, array( 'prepared' => new PreparedContent( '<!-- wp:paragraph --><p>SECOND</p><!-- /wp:paragraph -->' ) ) );

		$this->assertNotWPError( $this->approve_as( $this->editor, $first ) );
		$refused = $this->approve_as( $this->editor2, $second );

		$this->assertWPError( $refused );
		$this->assertSame( 'nexoforge_proposal_stale', $refused->get_error_code() );
		$this->assertSame( self::PROPOSED, $this->fresh( $page->ID )->post_content );
		$this->assertCount( 1, ( new Snapshots() )->for_post( $page->ID ) );
	}

	private function assertLockFree( int $page_id, string $why ): void {
		$token = Lock::acquire( Lock::for_target( $page_id ) );
		$this->assertNotNull( $token, 'the lock is free after: ' . $why );
		Lock::release( Lock::for_target( $page_id ), $token );
	}

	public function test_the_lock_is_released_after_every_outcome(): void {
		// success
		$page = $this->page();
		$this->assertNotWPError( $this->approve_as( $this->editor, $this->update_for( $page ) ) );
		$this->assertLockFree( $page->ID, 'a successful approval' );

		// forbidden
		$page = $this->page();
		$this->assertWPError( $this->approve_as( $this->author, $this->update_for( $page ) ) );
		$this->assertLockFree( $page->ID, 'a refusal for lack of permission' );

		// stale
		$page  = $this->page();
		$id    = $this->update_for( $page );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => 'edited meanwhile' ) ) );
		$this->assertSame( 'nexoforge_proposal_stale', $this->approve_as( $this->editor, $id )->get_error_code() );
		$this->assertLockFree( $page->ID, 'a stale refusal' );

		// failed apply: the snapshot to restore is gone (WP_Error from the rollback)
		$page = $this->page();
		wp_set_current_user( $this->admin );
		$snapshot = ( new Snapshots() )->take( $page->ID, 'update' );
		$id       = $this->proposal( array( 'operation' => 'rollback', 'target' => $page, 'snapshot_id' => $snapshot ) );
		wp_delete_post( $snapshot, true );
		$this->assertSame( 'nexoforge_proposal_snapshot_missing', $this->approve_as( $this->editor, $id )->get_error_code() );
		$this->assertLockFree( $page->ID, 'a failed rollback' );

		// failed apply: the writer is refused the write (WP_Error from the writer)
		$page = $this->page();
		$id   = $this->update_for( $page );
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$result = $this->approve_as( $this->editor, $id );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertWPError( $result, 'the writer refused the write' );
		$this->assertLockFree( $page->ID, 'a failed writer' );

		// already decided
		$page = $this->page();
		$id   = $this->update_for( $page );
		$this->approve_as( $this->editor, $id );
		$this->assertSame( 'nexoforge_proposal_decided', $this->approve_as( $this->editor, $id )->get_error_code() );
		$this->assertLockFree( $page->ID, 'an already decided refusal' );

		// applying state that cannot be settled (the page changed in another way)
		$page = $this->page();
		$id   = $this->update_for( $page );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => 'edited meanwhile' ) ) );
		$this->assertSame( 'nexoforge_proposal_applying', $this->approve_as( $this->editor, $id )->get_error_code() );
		$this->assertLockFree( $page->ID, 'an applying-state refusal' );

		// exception inside the apply
		$page  = $this->page();
		$id    = $this->update_for( $page );
		$throw = static function () { throw new \RuntimeException( 'apply blew up' ); };
		add_action( 'pre_post_update', $throw );
		try {
			$this->approve_as( $this->editor, $id );
			$this->fail( 'the exception must reach the caller' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'apply blew up', $e->getMessage() );
		} finally {
			remove_action( 'pre_post_update', $throw );
		}
		$this->assertLockFree( $page->ID, 'an exception thrown inside the apply' );
		$this->assertSame( 'applying', $this->status( $id ), 'and the marker stays: the apply may have happened' );

		// reject, also refused when already decided
		$page = $this->page();
		$id   = $this->update_for( $page );
		wp_set_current_user( $this->editor );
		( new Review() )->reject( $id );
		( new Review() )->reject( $id );
		$this->assertLockFree( $page->ID, 'rejections' );
	}

	/* ---------- an approval never applies twice (applying marker) ---------- */

	/** Makes persisting a meta key with one value fail, as a database error after the page was written would. */
	private function fail_meta( string $key, string $value, bool $throw = false ): callable {
		$filter = static function ( $check, $object_id, $meta_key, $meta_value ) use ( $key, $value, $throw ) {
			if ( $meta_key === '_nexoforge_proposal_' . $key && $meta_value === $value ) {
				if ( $throw ) {
					throw new \RuntimeException( 'connection lost' );
				}
				return false;
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $filter, 10, 4 );
		return static fn() => remove_filter( 'update_post_metadata', $filter, 10 );
	}

	private function pages_titled( string $title ): int {
		return count( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'title' => $title, 'numberposts' => -1 ) ) );
	}

	public function test_a_failure_recording_the_approval_of_a_new_page_does_not_let_a_retry_create_a_second_page(): void {
		$id      = $this->create_for( 'page', 'draft', 'Once only' );
		$restore = $this->fail_meta( 'status', 'approved' );

		$first = $this->approve_as( $this->editor, $id );

		$this->assertWPError( $first );
		$this->assertSame( 'nexoforge_proposal_not_recorded', $first->get_error_code() );
		$this->assertSame( 1, $this->pages_titled( 'Once only' ), 'the page exists' );
		$this->assertSame( 'applying', $this->status( $id ) );
		$restore();

		$retry = $this->approve_as( $this->editor2, $id );

		$this->assertNotWPError( $retry, 'the retry finds the page this proposal made and finalizes' );
		$this->assertSame( 1, $this->pages_titled( 'Once only' ), 'no second page' );
		$data = ( new Proposals() )->data( $this->fresh( $id ) );
		$page = get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'title' => 'Once only', 'numberposts' => 1 ) )[0];
		$this->assertSame( array( 'approved', $page->ID, $page->ID ), array( $data['status'], $data['applied'], $retry['id'] ) );
		$this->assertSame( (string) $id, get_post_meta( $page->ID, Proposals::ORIGIN_META, true ), 'the page carries the proposal id, written in the same insert' );
		$this->assertSame( self::PROPOSED, $page->post_content );
	}

	public function test_an_exception_after_the_page_was_created_leaves_the_marker_and_a_retry_finalizes(): void {
		$id      = $this->create_for( 'page', 'draft', 'Crash once' );
		$restore = $this->fail_meta( 'status', 'approved', true );
		try {
			$this->approve_as( $this->editor, $id );
			$this->fail( 'expected the exception' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'connection lost', $e->getMessage() );
		}
		$restore();
		$this->assertSame( 'applying', $this->status( $id ) );
		$this->assertSame( 1, $this->pages_titled( 'Crash once' ) );

		$this->assertNotWPError( $this->approve_as( $this->editor, $id ) );

		$this->assertSame( 1, $this->pages_titled( 'Crash once' ) );
		$this->assertSame( 'approved', $this->status( $id ) );
	}

	public function test_a_failure_recording_an_update_lets_a_retry_finalize_it_without_applying_it_twice(): void {
		$page    = $this->page();
		$id      = $this->update_for( $page );
		$sibling = $this->update_for( $page );
		$restore = $this->fail_meta( 'status', 'approved' );

		$first = $this->approve_as( $this->editor, $id );
		$restore();

		$this->assertSame( 'nexoforge_proposal_not_recorded', $first->get_error_code() );
		$this->assertSame( self::PROPOSED, $this->fresh( $page->ID )->post_content, 'it was applied' );
		$this->assertSame( 'applying', $this->status( $id ) );

		$retry = $this->approve_as( $this->editor2, $id );

		$this->assertNotWPError( $retry, 'the change is on the page, so the retry only records it' );
		$this->assertSame( $page->ID, $retry['id'] );
		$this->assertStringContainsString( 'already applied this change', $retry['note'] );
		$this->assertCount( 1, ( new Snapshots() )->for_post( $page->ID ), 'not applied (or snapshotted) again' );
		$data = ( new Proposals() )->data( $this->fresh( $id ) );
		$this->assertSame( array( 'approved', $page->ID, $this->editor ), array( $data['status'], $data['applied'], $data['reviewer'] ), 'the reviewer is the one whose approval wrote the page' );
		$this->assertSame( 'stale', $this->status( $sibling ), 'the other proposals of the page are stale, as after a normal approval' );
	}

	public function test_an_update_stuck_applying_whose_page_was_not_touched_is_applied_once_on_approval(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );

		$result = $this->approve_as( $this->editor2, $id );

		$this->assertNotWPError( $result );
		$this->assertSame( self::PROPOSED, $this->fresh( $page->ID )->post_content );
		$this->assertCount( 1, ( new Snapshots() )->for_post( $page->ID ) );
		$data = ( new Proposals() )->data( $this->fresh( $id ) );
		$this->assertSame( array( 'approved', $this->editor2 ), array( $data['status'], $data['reviewer'] ) );
		$this->assertLockFree( $page->ID, 'the apply that followed the resume' );
	}

	public function test_a_stuck_update_whose_write_someone_undid_is_refused_not_applied_again(): void {
		$page    = $this->page();
		$id      = $this->update_for( $page );
		$restore = $this->fail_meta( 'status', 'approved' );
		$this->approve_as( $this->editor, $id );
		$restore();
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => self::LIVE ) ) ); // an editor put the old content back

		$result = $this->approve_as( $this->editor2, $id );

		$this->assertWPError( $result, 'a snapshot taken after the attempt started shows it reached the write' );
		$this->assertSame( 'nexoforge_proposal_applying', $result->get_error_code() );
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content, 'the correction stands' );
		$this->assertCount( 1, ( new Snapshots() )->for_post( $page->ID ) );
		$this->assertSame( 'applying', $this->status( $id ) );
	}

	public function test_a_snapshot_older_than_the_stuck_attempt_does_not_block_applying_it_once(): void {
		global $wpdb;
		$page = $this->page();
		wp_set_current_user( $this->admin );
		$old = ( new Snapshots() )->take( $page->ID, 'update' );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ), array( 'ID' => $old ) );
		clean_post_cache( $old );
		$id = $this->update_for( $page );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );

		$this->assertNotWPError( $this->approve_as( $this->editor, $id ) );

		$this->assertSame( self::PROPOSED, $this->fresh( $page->ID )->post_content );
		$this->assertSame( 'approved', $this->status( $id ) );
	}

	public function test_a_stuck_deletion_whose_page_was_restored_from_the_trash_is_refused_not_trashed_again(): void {
		$page    = $this->page();
		$id      = $this->proposal( array( 'operation' => 'delete', 'target' => $page ) );
		$restore = $this->fail_meta( 'status', 'approved' );
		$this->approve_as( $this->editor, $id );
		$restore();
		wp_set_current_user( $this->admin );
		wp_untrash_post( $page->ID );
		$restored = $this->fresh( $page->ID )->post_status;

		$result = $this->approve_as( $this->editor, $id );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_proposal_applying', $result->get_error_code() );
		$this->assertSame( $restored, $this->fresh( $page->ID )->post_status, 'not trashed again' );
		$this->assertSame( 'applying', $this->status( $id ) );
	}

	public function test_an_update_stuck_applying_whose_page_changed_otherwise_is_refused_and_left_alone(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => 'someone else' ) ) );

		$result = $this->approve_as( $this->editor2, $id );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_proposal_applying', $result->get_error_code() );
		$this->assertStringContainsString( 'Check the page, then reject', $result->get_error_message() );
		$this->assertSame( 'someone else', $this->fresh( $page->ID )->post_content );
		$this->assertCount( 0, ( new Snapshots() )->for_post( $page->ID ) );
		$this->assertSame( 'applying', $this->status( $id ) );

		wp_set_current_user( $this->editor );
		$this->assertTrue( ( new Review() )->reject( $id, 'checked' ), 'a reviewer can still close it' );
		$this->assertSame( 'rejected', $this->status( $id ) );
	}

	public function test_a_title_only_update_stuck_applying_after_its_write_is_finalized(): void {
		$page    = $this->page();
		$id      = $this->update_for( $page, array( 'title' => 'New title', 'no_body' => true ) );
		$restore = $this->fail_meta( 'status', 'approved' );
		$this->approve_as( $this->editor, $id );
		$restore();
		$this->assertSame( 'New title', $this->fresh( $page->ID )->post_title );

		$this->assertNotWPError( $this->approve_as( $this->editor, $id ) );

		$this->assertSame( 'approved', $this->status( $id ) );
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
	}

	public function test_a_deletion_stuck_applying_after_the_trash_is_finalized_and_one_not_applied_is_applied(): void {
		$page    = $this->page();
		$id      = $this->proposal( array( 'operation' => 'delete', 'target' => $page ) );
		$restore = $this->fail_meta( 'status', 'approved' );
		$this->approve_as( $this->editor, $id );
		$restore();
		$this->assertSame( 'trash', $this->fresh( $page->ID )->post_status );

		$this->assertNotWPError( $this->approve_as( $this->editor, $id ) );
		$this->assertSame( 'approved', $this->status( $id ) );
		$this->assertCount( 1, ( new Snapshots() )->for_post( $page->ID ), 'not trashed (or snapshotted) again' );

		$other = $this->page( 'page', 0, self::LIVE, 'publish', 'Other' );
		$stuck = $this->proposal( array( 'operation' => 'delete', 'target' => $other ) );
		( new Proposals() )->set_status( $stuck, Proposals::APPLYING, $this->editor );

		$this->assertNotWPError( $this->approve_as( $this->editor, $stuck ) );
		$this->assertSame( 'trash', $this->fresh( $other->ID )->post_status, 'nothing was written before, so it is applied now' );
		$this->assertSame( 'approved', $this->status( $stuck ) );
	}

	public function test_a_rollback_stuck_applying_after_the_restore_is_finalized(): void {
		$page = $this->page();
		wp_set_current_user( $this->admin );
		$snapshot = ( new Snapshots() )->take( $page->ID, 'update' );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => 'later' ) ) );
		$id      = $this->proposal( array( 'operation' => 'rollback', 'target' => $this->fresh( $page->ID ), 'snapshot_id' => $snapshot ) );
		$restore = $this->fail_meta( 'status', 'approved' );
		$this->approve_as( $this->editor, $id );
		$restore();
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
		$count = count( ( new Snapshots() )->for_post( $page->ID ) );

		$this->assertNotWPError( $this->approve_as( $this->editor, $id ) );

		$this->assertSame( 'approved', $this->status( $id ) );
		$this->assertCount( $count, ( new Snapshots() )->for_post( $page->ID ), 'not restored again' );
	}

	public function test_a_stuck_update_whose_content_already_matched_still_applies_its_title(): void {
		$page = $this->page();
		$id   = $this->update_for( $page, array( 'title' => 'New title', 'prepared' => new PreparedContent( self::LIVE, array() ) ) );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );

		$this->assertNotWPError( $this->approve_as( $this->editor2, $id ) );

		$this->assertSame( 'New title', $this->fresh( $page->ID )->post_title, 'approved means applied' );
		$this->assertSame( 'approved', $this->status( $id ) );
	}

	public function test_a_stuck_rollback_whose_content_already_matched_still_restores_the_title(): void {
		$page = $this->page();
		wp_set_current_user( $this->admin );
		global $wpdb;
		$snapshot = ( new Snapshots() )->take( $page->ID, 'update' );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ), array( 'ID' => $snapshot ) ); // older than the stuck attempt
		clean_post_cache( $snapshot );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_title' => 'Renamed' ) ) ); // same content, other title
		$id = $this->proposal( array( 'operation' => 'rollback', 'target' => $this->fresh( $page->ID ), 'snapshot_id' => $snapshot ) );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );

		$this->assertNotWPError( $this->approve_as( $this->editor2, $id ) );

		$this->assertSame( 'Live title', $this->fresh( $page->ID )->post_title, 'approved means restored' );
		$this->assertSame( 'approved', $this->status( $id ) );
	}

	public function test_the_page_a_proposal_created_is_found_whatever_its_type(): void {
		register_post_type( 'nf_hidden', array( 'public' => true, 'exclude_from_search' => true ) );
		try {
			$page = self::factory()->post->create( array( 'post_type' => 'nf_hidden', 'post_status' => 'draft' ) );
			update_post_meta( $page, Proposals::ORIGIN_META, '4242' );

			$this->assertSame( $page, ( new Proposals() )->created_page( 4242 ) );
		} finally {
			unregister_post_type( 'nf_hidden' );
		}
	}

	public function test_a_failure_recording_the_applied_page_is_reported(): void {
		$page    = $this->page();
		$id      = $this->update_for( $page );
		$restore = $this->fail_meta( 'applied', (string) $page->ID );

		$result = $this->approve_as( $this->editor, $id );
		$restore();

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_proposal_not_recorded', $result->get_error_code() );
		$this->assertSame( 'applying', $this->status( $id ) );
	}

	public function test_when_the_applying_marker_cannot_be_stored_nothing_is_applied(): void {
		$page    = $this->page();
		$id      = $this->update_for( $page );
		$restore = $this->fail_meta( 'status', 'applying' );

		$result = $this->approve_as( $this->editor, $id );
		$restore();

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_proposal_not_recorded', $result->get_error_code() );
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
		$this->assertCount( 0, ( new Snapshots() )->for_post( $page->ID ) );
		$this->assertSame( 'pending', $this->status( $id ) );
	}

	public function test_an_applying_new_page_without_its_page_is_refused_not_created_again(): void {
		$id = $this->create_for( 'page', 'draft', 'Maybe in flight' );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );

		$result = $this->approve_as( $this->editor, $id );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_proposal_applying', $result->get_error_code() );
		$this->assertSame( 0, $this->pages_titled( 'Maybe in flight' ) );
		$this->assertSame( 'applying', $this->status( $id ) );
	}

	public function test_a_clean_failure_of_the_apply_puts_the_proposal_back_to_pending(): void {
		$page = $this->page();
		wp_set_current_user( $this->admin );
		$snapshot = ( new Snapshots() )->take( $page->ID, 'update' );
		$id       = $this->proposal( array( 'operation' => 'rollback', 'target' => $page, 'snapshot_id' => $snapshot ) );
		wp_delete_post( $snapshot, true );

		$this->assertWPError( $this->approve_as( $this->editor, $id ) );

		$this->assertSame( 'pending', $this->status( $id ), 'nothing was applied, so it can be tried again' );
		$data = ( new Proposals() )->data( $this->fresh( $id ) );
		$this->assertSame( array( 0, '', '' ), array( $data['reviewer'], $data['reviewed_at'], $data['comment'] ), 'a pending proposal has no reviewer: the attempt is not a decision' );
	}

	/* ---------- a lock taken over during a slow apply ---------- */

	public function test_a_lock_taken_over_during_an_apply_cannot_make_a_stale_proposal_apply(): void {
		global $wpdb;
		$page   = $this->page();
		$first  = $this->update_for( $page );
		$second = $this->update_for( $page, array( 'prepared' => new PreparedContent( '<!-- wp:paragraph --><p>SECOND</p><!-- /wp:paragraph -->' ) ) );
		$self   = $this;
		$done   = false;
		$hook   = static function ( $meta_id, $post_id, $key, $value ) use ( &$hook, &$done, $self, $first, $second, $wpdb, $page ) {
			if ( $done || $post_id !== $first || '_nexoforge_proposal_status' !== $key || 'applying' !== $value ) {
				return;
			}
			$done = true;
			remove_action( 'updated_post_meta', $hook, 10 );
			remove_action( 'added_post_meta', $hook, 10 );
			// The first request is "slow": its lock expires and another reviewer takes it over and applies the second proposal.
			$wpdb->update( $wpdb->options, array( 'option_value' => 'old|' . ( time() - 1 ) ), array( 'option_name' => Lock::OPTION_PREFIX . Lock::for_target( $page->ID ) ) );
			$self->takeover_result = $self->approve_as( $self->editor2, $second );
			wp_set_current_user( $self->editor );
		};
		add_action( 'updated_post_meta', $hook, 10, 4 );
		add_action( 'added_post_meta', $hook, 10, 4 );

		$result = $this->approve_as( $this->editor, $first );

		$this->assertTrue( $done, 'the takeover happened during the apply' );
		$this->assertNotWPError( $this->takeover_result, 'the second reviewer applied theirs' );
		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_proposal_stale', $result->get_error_code(), 'the strict writer refused the stale proposal' );
		$this->assertStringContainsString( 'SECOND', $this->fresh( $page->ID )->post_content, 'the takeover winner is kept' );
		$this->assertSame( 'stale', $this->status( $first ) );
		$this->assertSame( 'approved', $this->status( $second ) );
	}

	/** @var mixed Set by the takeover test's hook. */
	public $takeover_result = null;

	public function test_a_lock_that_was_never_released_expires(): void {
		global $wpdb;
		$key   = Lock::for_target( 4242 );
		$token = Lock::acquire( $key );
		$this->assertNotNull( $token );
		$this->assertNull( Lock::acquire( $key ), 'held' );
		$wpdb->update( $wpdb->options, array( 'option_value' => 'dead|' . ( time() - 1 ) ), array( 'option_name' => Lock::OPTION_PREFIX . $key ) );

		$taken = Lock::acquire( $key );

		$this->assertNotNull( $taken, 'a crashed request does not block approvals for ever' );
		$this->assertNull( Lock::acquire( $key ) );
		Lock::release( $key, $token );
		$this->assertNull( Lock::acquire( $key ), 'releasing with an old token does not free the new holder' );
	}

	public function test_a_second_approval_of_the_same_proposal_is_refused_and_nothing_is_applied_twice(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );

		$this->assertNotWPError( $this->approve_as( $this->editor, $id ) );
		$again = $this->approve_as( $this->editor2, $id );

		$this->assertWPError( $again );
		$this->assertSame( 'nexoforge_proposal_decided', $again->get_error_code() );
		$this->assertCount( 1, ( new Snapshots() )->for_post( $page->ID ) );
		$this->assertSame( $this->editor, ( new Proposals() )->data( $this->fresh( $id ) )['reviewer'], 'the first reviewer stays' );
	}

	public function test_approving_a_new_page_twice_creates_one_page(): void {
		$id = $this->create_for( 'page', 'draft', 'Only once' );
		$count = static fn(): int => count( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'title' => 'Only once', 'numberposts' => -1 ) ) );

		$this->approve_as( $this->editor, $id );
		$again = $this->approve_as( $this->editor, $id );

		$this->assertWPError( $again );
		$this->assertSame( 1, $count() );
	}

	public function test_a_rejected_proposal_cannot_be_approved_and_an_approved_one_cannot_be_rejected(): void {
		$page = $this->page();
		$a    = $this->update_for( $page );
		$b    = $this->update_for( $this->page( 'page', 0, self::LIVE, 'publish', 'Another' ) );
		wp_set_current_user( $this->editor );
		$this->assertTrue( ( new Review() )->reject( $a, '' ) );
		$this->assertSame( 'nexoforge_proposal_decided', $this->approve_as( $this->editor, $a )->get_error_code() );

		$this->assertNotWPError( $this->approve_as( $this->editor, $b ) );
		wp_set_current_user( $this->editor );
		$this->assertSame( 'nexoforge_proposal_decided', ( new Review() )->reject( $b, 'late' )->get_error_code() );
		$this->assertSame( 'approved', $this->status( $b ) );
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
	}

	/* ---------- reject ---------- */

	public function test_rejecting_records_the_reviewer_and_a_comment_the_ai_can_read(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		wp_set_current_user( $this->editor );

		$this->assertTrue( ( new Review() )->reject( $id, "Too bold.\nUse the brand blue <script>alert(1)</script>" ) );

		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content, 'nothing applied' );
		$this->assertCount( 0, ( new Snapshots() )->for_post( $page->ID ) );
		wp_set_current_user( $this->ai );
		$ability = new Abilities();
		$got     = $ability->get_proposal( array( 'id' => $id ) );
		$this->assertSame( 'rejected', $got['status'] );
		$this->assertSame( "Too bold.\nUse the brand blue", $got['reviewer_comment'], 'tags and scripts removed, line break kept' );
		$this->assertSame( get_userdata( $this->editor )->display_name, $got['reviewer'] );
		$this->assertNotSame( '', $got['reviewed_at'] );
		$listed = $ability->list_proposals( array( 'status' => 'rejected' ) )['proposals'];
		$this->assertSame( array( $id ), array_column( $listed, 'proposal_id' ) );
		$this->assertSame( $got['reviewer_comment'], $listed[0]['reviewer_comment'] );
	}

	public function test_a_reject_comment_is_optional_and_capped(): void {
		$a = $this->update_for( $this->page() );
		$b = $this->update_for( $this->page( 'page', 0, self::LIVE, 'publish', 'B' ) );
		wp_set_current_user( $this->editor );

		$this->assertTrue( ( new Review() )->reject( $a ) );
		$this->assertTrue( ( new Review() )->reject( $b, str_repeat( 'é', 5000 ) ) );

		$this->assertSame( '', ( new Proposals() )->data( $this->fresh( $a ) )['comment'] );
		$this->assertSame( $this->editor, ( new Proposals() )->data( $this->fresh( $a ) )['reviewer'] );
		$this->assertSame( Proposals::MAX_COMMENT, mb_strlen( ( new Proposals() )->data( $this->fresh( $b ) )['comment'] ) );
	}

	public function test_rejecting_does_not_make_other_proposals_stale(): void {
		$page  = $this->page();
		$a     = $this->update_for( $page );
		$other = $this->update_for( $page, array( 'title' => 'x', 'no_body' => true ) );
		wp_set_current_user( $this->editor );
		( new Review() )->reject( $a, '' );

		$this->assertSame( 'pending', $this->status( $other ) );
	}

	/* ---------- preview clones ---------- */

	public function test_approving_or_rejecting_a_new_page_discards_its_preview_clones(): void {
		$approve = $this->create_for( 'page', 'draft', 'To approve' );
		$reject  = $this->create_for( 'page', 'draft', 'To reject' );
		wp_set_current_user( $this->editor );
		$this->assertIsString( ( new Preview() )->create_clone( $approve ) );
		$this->assertIsString( ( new Preview() )->create_clone( $reject ) );
		wp_set_current_user( $this->editor2 );
		$this->assertIsString( ( new Preview() )->create_clone( $approve ), 'a second reviewer has a clone too' );
		$clones = static fn( int $proposal ): array => get_posts( array( 'post_type' => 'page', 'post_status' => 'draft', 'meta_key' => Preview::CLONE_META, 'meta_value' => $proposal, 'numberposts' => -1, 'fields' => 'ids' ) );
		$this->assertCount( 2, $clones( $approve ) );

		$result = $this->approve_as( $this->editor, $approve );
		wp_set_current_user( $this->editor );
		( new Review() )->reject( $reject, '' );

		$this->assertNotWPError( $result );
		$this->assertSame( array(), $clones( $approve ), 'every reviewer\'s clone is gone' );
		$this->assertSame( array(), $clones( $reject ) );
		$this->assertSame( 'draft', get_post_status( $result['id'] ), 'the approved page itself is not a clone' );
		$this->assertSame( '', (string) get_post_meta( $result['id'], Preview::CLONE_META, true ) );
	}

	public function test_a_refused_approval_keeps_the_clones(): void {
		$id = $this->create_for( 'page', 'draft' );
		wp_set_current_user( $this->editor );
		( new Preview() )->create_clone( $id );
		$this->approve_as( $this->contributor, $id );

		$this->assertCount( 1, get_posts( array( 'post_type' => 'page', 'post_status' => 'draft', 'meta_key' => Preview::CLONE_META, 'meta_value' => $id, 'numberposts' => -1, 'fields' => 'ids' ) ) );
	}

	/* ---------- counter ---------- */

	public function test_the_counter_is_what_the_current_user_can_decide(): void {
		$page_a = $this->page( 'page' );
		$page_b = $this->page( 'page', 0, self::LIVE, 'publish', 'B' );
		$post_a = $this->page( 'post', $this->author );
		$this->update_for( $page_a );
		$this->update_for( $page_b );
		$this->update_for( $post_a );
		$this->create_for( 'page' );
		$this->create_for( 'post' );

		$expected = array( 'admin' => 5, 'editor' => 5, 'author' => 2, 'author2' => 1, 'contributor' => 0, 'subscriber' => 0 );
		foreach ( $expected as $who => $count ) {
			Review::flush_cache();
			$this->assertSame( $count, Review::pending_count( $this->$who ), $who );
		}
		wp_set_current_user( 0 );
		$this->assertSame( 0, Review::pending_count( 0 ) );
	}

	public function test_the_counter_ignores_decided_and_stale_proposals(): void {
		$page    = $this->page();
		$pending = $this->update_for( $page );
		$stale   = $this->update_for( $this->page( 'page', 0, self::LIVE, 'publish', 'S' ) );
		$decided = $this->update_for( $this->page( 'page', 0, self::LIVE, 'publish', 'D' ) );
		$changed = $this->update_for( $this->page( 'page', 0, self::LIVE, 'publish', 'C' ) );
		wp_update_post( wp_slash( array( 'ID' => ( new Proposals() )->data( ( new Proposals() )->find( $changed ) )['target'], 'post_content' => 'changed' ) ) );
		( new Proposals() )->set_status( $stale, Proposals::STALE );
		( new Proposals() )->set_status( $decided, Proposals::REJECTED, $this->admin );
		Review::flush_cache();

		$this->assertSame( 1, Review::pending_count( $this->editor ), 'only the pending one: the one whose page changed is listed under Stale, so the bubble leaves it out too' );
		$this->assertSame( 'pending', Review::effective_status( ( new Proposals() )->find( $pending ) ) );
		$this->assertSame( 'stale', Review::effective_status( ( new Proposals() )->find( $changed ) ) );
	}

	public function test_the_counter_flags_when_the_scan_limit_was_hit_instead_of_under_reporting(): void {
		$page = $this->page();
		$this->update_for( $page );
		$this->update_for( $page );
		$this->update_for( $page );
		$this->assertFalse( Review::pending_capped( $this->editor ) );

		$limit = static fn() => 2;
		add_filter( 'nexoforge_proposal_scan_limit', $limit );
		Review::flush_cache();

		$this->assertTrue( Review::pending_capped( $this->editor ), 'three pending, two scanned: there may be more' );
		$this->assertSame( 2, Review::pending_count( $this->editor ) );
		wp_set_current_user( $this->editor );
		$this->assertStringContainsString( '2+', \NexoForge\Admin\ProposalsScreen::bubble() );
		remove_filter( 'nexoforge_proposal_scan_limit', $limit );
		Review::flush_cache();
		$this->assertStringNotContainsString( '+', \NexoForge\Admin\ProposalsScreen::bubble() );
		$this->assertSame( 3, Review::pending_count( $this->editor ) );
	}

	public function test_the_counter_is_kept_for_a_minute_and_any_create_or_decision_invalidates_it(): void {
		$page = $this->page();
		$a    = $this->update_for( $page );
		$this->assertSame( 1, Review::pending_count( $this->editor ) );

		Review::$queries = 0;
		$this->assertSame( 1, Review::pending_count( $this->editor ) );
		$this->assertSame( 0, Review::$queries, 'served from the transient' );
		$this->assertNotFalse( get_transient( Review::transient_key( $this->editor ) ) );

		$this->update_for( $this->page( 'page', 0, self::LIVE, 'publish', 'Other' ) );
		Review::$queries = 0;
		$this->assertSame( 2, Review::pending_count( $this->editor ), 'a new proposal invalidates it' );
		$this->assertSame( 1, Review::$queries );

		wp_set_current_user( $this->editor );
		( new Review() )->reject( $a );
		Review::$queries = 0;
		$this->assertSame( 1, Review::pending_count( $this->editor ), 'so does a decision' );
		$this->assertSame( 1, Review::$queries );

		( new Proposals() )->set_status( ( new Proposals() )->list( array( 'status' => 'pending' ) )[0]->ID, Proposals::STALE );
		$this->assertSame( 0, Review::pending_count( $this->editor ), 'and marking one stale' );
	}

	public function test_the_counter_includes_proposals_stuck_in_the_applying_state(): void {
		$id = $this->update_for( $this->page() );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );

		$this->assertSame( 1, Review::pending_count( $this->editor ) );
	}

	public function test_the_counter_is_cached_per_user(): void {
		$this->update_for( $this->page( 'post', $this->author ) );
		$this->assertSame( 1, Review::pending_count( $this->author ) );
		$this->assertSame( 0, Review::pending_count( $this->author2 ) );
		$this->assertSame( 1, Review::pending_count( $this->editor ) );
	}
}
