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

	public function test_the_lock_is_released_after_every_outcome(): void {
		$page = $this->page();
		$ok   = $this->update_for( $page );
		$this->approve_as( $this->editor, $ok );
		$key = Lock::for_target( $page->ID );
		$token = Lock::acquire( $key );
		$this->assertNotNull( $token, 'free after a successful approval' );
		Lock::release( $key, $token );

		$stale = $this->update_for( $this->page() );
		$this->approve_as( $this->author, $stale ); // refused: forbidden
		$stale_page = (int) ( new Proposals() )->data( ( new Proposals() )->find( $stale ) )['target'];
		$token      = Lock::acquire( Lock::for_target( $stale_page ) );
		$this->assertNotNull( $token, 'free after a refusal' );
	}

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

		$this->assertSame( 1, Review::pending_count( $this->editor ) );
		$this->assertNotSame( 0, $pending );
	}

	public function test_the_counter_is_cached_for_the_request_and_refreshed_by_a_decision(): void {
		$a = $this->update_for( $this->page() );
		$this->assertSame( 1, Review::pending_count( $this->editor ) );
		$second = $this->page( 'page', 0, self::LIVE, 'publish', 'Second' );
		wp_set_current_user( $this->ai );
		( new Proposals() )->create( array( 'operation' => 'update', 'target' => $second, 'prepared' => new PreparedContent( self::PROPOSED ) ) ); // not through the helper: it flushes the cache
		Review::$queries = 0;
		$this->assertSame( 1, Review::pending_count( $this->editor ), 'cached: the second proposal is not counted yet' );
		$this->assertSame( 0, Review::$queries, 'and no query was made' );

		wp_set_current_user( $this->editor );
		( new Review() )->reject( $a, '' );

		$this->assertSame( 1, Review::pending_count( $this->editor ), 'a decision flushes the cache: the new proposal shows, the rejected one does not' );
	}

	public function test_the_counter_is_cached_per_user(): void {
		$this->update_for( $this->page( 'post', $this->author ) );
		$this->assertSame( 1, Review::pending_count( $this->author ) );
		$this->assertSame( 0, Review::pending_count( $this->author2 ) );
		$this->assertSame( 1, Review::pending_count( $this->editor ) );
	}
}
