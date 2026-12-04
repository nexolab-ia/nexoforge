<?php

namespace NexoForge\Tests\Integration\Proposals;

use NexoForge\Access\AiUser;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Proposals;
use NexoForge\Snapshots\Snapshots;
use WP_REST_Request;
use WP_UnitTestCase;

/** S5.2: private storage of proposals. */
final class ProposalsTest extends WP_UnitTestCase {

	private int $ai = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( AiUser::ACCESS_OPTION );
		$this->ai = ( new AiUser() )->create_ai_user();
		wp_set_current_user( $this->ai );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function page( string $content = 'Current', string $status = 'publish' ): \WP_Post {
		return self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_title' => 'Target', 'post_status' => $status, 'post_content' => $content ) );
	}

	public function test_the_type_is_private_like_snapshots(): void {
		$type = get_post_type_object( Proposals::POST_TYPE );
		$this->assertSame( 'nexoforge_proposal', Proposals::POST_TYPE );
		$this->assertNotNull( $type );
		foreach ( array( 'public', 'show_ui', 'publicly_queryable', 'show_in_rest', 'show_in_menu', 'show_in_nav_menus', 'show_in_admin_bar', 'has_archive', 'can_export' ) as $flag ) {
			$this->assertFalse( (bool) $type->$flag, $flag );
		}
		$this->assertTrue( $type->exclude_from_search );
		$this->assertFalse( $type->query_var );
		$this->assertFalse( $type->rewrite );
	}

	public function test_no_user_may_edit_read_or_delete_a_proposal_through_wordpress(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id    = ( new Proposals() )->create( array( 'operation' => 'create', 'type' => 'page', 'title' => 'T', 'status' => 'draft', 'prepared' => new PreparedContent( '<!-- x -->' ) ) );
		$this->assertIsInt( $id );

		foreach ( array( $admin, $this->ai ) as $user ) {
			foreach ( array( 'edit_post', 'read_post', 'delete_post' ) as $cap ) {
				$this->assertFalse( user_can( $user, $cap, $id ), $cap );
			}
		}
		$type = get_post_type_object( Proposals::POST_TYPE );
		$this->assertSame( 'do_not_allow', $type->cap->edit_posts );
		$this->assertSame( 'do_not_allow', $type->cap->create_posts );
	}

	public function test_it_is_not_in_rest_nor_queryable_nor_searchable(): void {
		$id = ( new Proposals() )->create( array( 'operation' => 'create', 'type' => 'page', 'title' => 'Needle proposal', 'status' => 'draft', 'prepared' => new PreparedContent( '<!-- needle -->' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$types = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/types' ) )->get_data();
		$this->assertArrayNotHasKey( Proposals::POST_TYPE, $types );
		$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/' . Proposals::POST_TYPE ) )->get_status() );
		$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/' . Proposals::POST_TYPE . '/' . $id ) )->get_status() );
		$any    = new \WP_Query( array( 'post_type' => 'any', 'post_status' => 'any', 's' => 'Needle', 'fields' => 'ids' ) );
		$this->assertNotContains( $id, $any->posts );
		$this->assertNotContains( Proposals::POST_TYPE, get_post_types( array( 'public' => true ) ) );
		$this->assertNotContains( Proposals::POST_TYPE, get_post_types( array( 'publicly_queryable' => true ) ), 'the front end cannot query it' );
	}

	public function test_create_stores_a_new_page_proposal_with_every_field(): void {
		$prepared = new PreparedContent( "<!-- wp:divi/placeholder -->\n<!-- wp:divi/text {\"a\":\"\\u003c\"} /-->\n<!-- /wp:divi/placeholder -->", array( 'careful' ) );

		$id = ( new Proposals() )->create(
			array(
				'operation' => 'create',
				'type'      => 'page',
				'title'     => 'Landing',
				'status'    => 'publish',
				'prepared'  => $prepared,
				'reason'    => 'The client asked for a landing page.',
			)
		);

		$this->assertIsInt( $id );
		$post = ( new Proposals() )->find( $id );
		$this->assertNotNull( $post );
		$this->assertSame( $prepared->markup, $post->post_content, 'exact bytes, no kses' );
		$data = ( new Proposals() )->data( $post );
		$this->assertSame(
			array(
				'id'              => $id,
				'status'          => 'pending',
				'operation'       => 'create',
				'target'          => 0,
				'type'            => 'page',
				'title'           => 'Landing',
				'proposed_status' => 'publish',
				'has_content'     => true,
				'reason'          => 'The client asked for a landing page.',
				'warnings'        => array( 'careful' ),
				'author'          => $this->ai,
				'base_sha256'     => null,
				'base_title_sha256' => null,
				'applied'         => 0,
				'snapshot_id'     => 0,
				'reviewer'        => 0,
				'reviewed_at'     => '',
				'comment'         => '',
			),
			array_diff_key( $data, array( 'created' => 1 ) )
		);
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $data['created'] );
		$this->assertSame( 0, (int) $post->post_parent );
		$this->assertSame( $this->ai, (int) $post->post_author );
	}

	public function test_create_stores_an_update_proposal_against_the_current_page(): void {
		$page     = $this->page( 'Current' );
		$prepared = new PreparedContent( '<!-- new -->', array(), PreparedContent::fingerprint( 'Current' ) );

		$id = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'title' => 'Renamed', 'prepared' => $prepared ) );

		$data = ( new Proposals() )->data( ( new Proposals() )->find( $id ) );
		$this->assertSame( $page->ID, $data['target'] );
		$this->assertSame( (int) $page->ID, (int) get_post( $id )->post_parent );
		$this->assertSame( 'page', $data['type'] );
		$this->assertSame( 'update', $data['operation'] );
		$this->assertSame( 'Renamed', $data['title'] );
		$this->assertNull( $data['proposed_status'] );
		$this->assertSame( hash( 'sha256', 'Current' ), $data['base_sha256'] );
		$this->assertSame( $page->post_title, get_post( $page->ID )->post_title );
	}

	public function test_an_update_without_markup_still_records_the_base_of_the_page(): void {
		$page = $this->page( 'Current' );

		$id   = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'status' => 'draft' ) );
		$data = ( new Proposals() )->data( ( new Proposals() )->find( $id ) );

		$this->assertFalse( $data['has_content'] );
		$this->assertNull( $data['title'] );
		$this->assertSame( 'draft', $data['proposed_status'] );
		$this->assertSame( hash( 'sha256', 'Current' ), $data['base_sha256'] );
	}

	public function test_delete_and_rollback_operations(): void {
		$page = $this->page( 'Current' );
		$snap = ( new Snapshots() )->take( $page->ID, 'update' );

		$delete   = ( new Proposals() )->create( array( 'operation' => 'delete', 'target' => $page ) );
		$rollback = ( new Proposals() )->create( array( 'operation' => 'rollback', 'target' => $page, 'snapshot_id' => $snap ) );

		$d = ( new Proposals() )->data( ( new Proposals() )->find( $delete ) );
		$r = ( new Proposals() )->data( ( new Proposals() )->find( $rollback ) );
		$this->assertSame( array( 'delete', $page->ID, false, hash( 'sha256', 'Current' ) ), array( $d['operation'], $d['target'], $d['has_content'], $d['base_sha256'] ) );
		$this->assertSame( array( 'rollback', $page->ID, $snap, hash( 'sha256', 'Current' ) ), array( $r['operation'], $r['target'], $r['snapshot_id'], $r['base_sha256'] ) );
	}

	/** @dataProvider invalid_requests */
	public function test_create_refuses_invalid_requests_and_stores_nothing( array $args ): void {
		$before = count( ( new Proposals() )->list() );
		if ( isset( $args['target'] ) && true === $args['target'] ) {
			$args['target'] = $this->page();
		}

		$result = ( new Proposals() )->create( $args );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_invalid_proposal', $result->get_error_code() );
		$this->assertCount( $before, ( new Proposals() )->list() );
	}

	public static function invalid_requests(): array {
		return array(
			'unknown operation'          => array( array( 'operation' => 'publish-all' ) ),
			'update without a target'    => array( array( 'operation' => 'update', 'title' => 'x' ) ),
			'update with nothing'        => array( array( 'operation' => 'update', 'target' => true ) ),
			'delete without a target'    => array( array( 'operation' => 'delete' ) ),
			'rollback without snapshot'  => array( array( 'operation' => 'rollback', 'target' => true ) ),
			'create without markup'      => array( array( 'operation' => 'create', 'type' => 'page', 'title' => 'x', 'status' => 'draft' ) ),
			'create without a title'     => array( array( 'operation' => 'create', 'type' => 'page', 'status' => 'draft', 'prepared' => new PreparedContent( 'x' ) ) ),
			'create with a bad type'     => array( array( 'operation' => 'create', 'type' => 'attachment', 'title' => 'x', 'status' => 'draft', 'prepared' => new PreparedContent( 'x' ) ) ),
			'create with a bad status'   => array( array( 'operation' => 'create', 'type' => 'page', 'title' => 'x', 'status' => 'trash', 'prepared' => new PreparedContent( 'x' ) ) ),
			'update with a bad status'   => array( array( 'operation' => 'update', 'target' => true, 'status' => 'trash' ) ),
		);
	}

	public function test_the_markup_over_two_megabytes_is_refused(): void {
		$big = new PreparedContent( str_repeat( 'a', \NexoForge\Content\TreeValidator::MAX_BYTES + 1 ) );

		$result = ( new Proposals() )->create( array( 'operation' => 'create', 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'prepared' => $big ) );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_tree_too_large', $result->get_error_code() );
		$this->assertSame( array(), ( new Proposals() )->list() );
	}

	public function test_the_reason_is_sanitised_and_capped(): void {
		$page = $this->page();
		$id   = ( new Proposals() )->create(
			array(
				'operation' => 'delete',
				'target'    => $page,
				'reason'    => "  <script>alert(1)</script><b>Old</b> page\n\nsecond line " . str_repeat( 'é', 2000 ),
			)
		);

		$reason = ( new Proposals() )->data( ( new Proposals() )->find( $id ) )['reason'];

		$this->assertStringStartsWith( "Old page\n\nsecond line é", $reason );
		$this->assertStringNotContainsString( '<', $reason );
		$this->assertSame( Proposals::MAX_REASON, mb_strlen( $reason ) );
		$this->assertSame( 1000, Proposals::MAX_REASON );
	}

	public function test_a_title_is_sanitised_like_a_post_title(): void {
		$id = ( new Proposals() )->create( array( 'operation' => 'create', 'type' => 'page', 'title' => 'A <script>x</script> "quoted" & title', 'status' => 'draft', 'prepared' => new PreparedContent( 'x' ) ) );

		$title = ( new Proposals() )->data( ( new Proposals() )->find( $id ) )['title'];
		$this->assertStringNotContainsString( '<script>', $title );
		$this->assertStringContainsString( 'quoted', $title );
	}

	public function test_find_returns_only_proposals(): void {
		$page = $this->page();
		$id   = ( new Proposals() )->create( array( 'operation' => 'delete', 'target' => $page ) );

		$this->assertNotNull( ( new Proposals() )->find( $id ) );
		$this->assertNull( ( new Proposals() )->find( $page->ID ) );
		$this->assertNull( ( new Proposals() )->find( 0 ) );
		$this->assertNull( ( new Proposals() )->find( 999999 ) );
	}

	public function test_list_filters_by_status_target_and_author_newest_first(): void {
		$one    = $this->page();
		$two    = $this->page();
		$repo   = new Proposals();
		$a      = $repo->create( array( 'operation' => 'delete', 'target' => $one ) );
		$b      = $repo->create( array( 'operation' => 'delete', 'target' => $two ) );
		$other  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $other );
		$c      = $repo->create( array( 'operation' => 'delete', 'target' => $one ) );
		$repo->set_status( $b, Proposals::REJECTED, $other, 'No' );

		$ids = static fn( array $posts ): array => array_map( static fn( $p ) => $p->ID, $posts );

		$this->assertSame( array( $c, $b, $a ), $ids( $repo->list() ) );
		$this->assertSame( array( $c, $a ), $ids( $repo->list( array( 'target' => $one->ID ) ) ) );
		$this->assertSame( array( $b ), $ids( $repo->list( array( 'status' => 'rejected' ) ) ) );
		$this->assertSame( array( $c, $a ), $ids( $repo->list( array( 'status' => 'pending' ) ) ) );
		$this->assertSame( array( $b, $a ), $ids( $repo->list( array( 'author' => $this->ai ) ) ) );
		$this->assertSame( array( $a ), $ids( $repo->list( array( 'author' => $this->ai, 'target' => $one->ID ) ) ) );
		$this->assertSame( array(), $ids( $repo->list( array( 'status' => 'approved' ) ) ) );
		$this->assertSame( array( $c ), $ids( $repo->list( array( 'limit' => 1 ) ) ) );
		$this->assertSame( array(), $ids( $repo->list( array( 'status' => 'bogus' ) ) ), 'unknown status matches nothing' );
	}

	public function test_set_status_records_the_review(): void {
		$page     = $this->page();
		$repo     = new Proposals();
		$id       = $repo->create( array( 'operation' => 'delete', 'target' => $page ) );
		$reviewer = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$result = $repo->set_status( $id, 'rejected', $reviewer, 'Please keep the old text. <b>Thanks</b>' );

		$this->assertTrue( $result );
		$data = $repo->data( $repo->find( $id ) );
		$this->assertSame( 'rejected', $data['status'] );
		$this->assertSame( $reviewer, $data['reviewer'] );
		$this->assertSame( 'Please keep the old text. Thanks', $data['comment'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $data['reviewed_at'] );
	}

	public function test_set_status_accepts_the_five_states_and_refuses_anything_else(): void {
		$repo = new Proposals();
		$id   = $repo->create( array( 'operation' => 'delete', 'target' => $this->page() ) );

		$this->assertSame( array( 'pending', 'applying', 'approved', 'rejected', 'stale' ), Proposals::STATUSES );
		foreach ( Proposals::STATUSES as $status ) {
			$this->assertTrue( $repo->set_status( $id, $status ), $status );
			$this->assertSame( $status, $repo->data( $repo->find( $id ) )['status'] );
		}
		$error = $repo->set_status( $id, 'superseded' );
		$this->assertWPError( $error );
		$this->assertSame( 'nexoforge_invalid_proposal', $error->get_error_code() );
		$this->assertSame( 'stale', $repo->data( $repo->find( $id ) )['status'], 'unchanged' );

		$missing = $repo->set_status( 999999, 'approved' );
		$this->assertWPError( $missing );
		$this->assertSame( 'nexoforge_proposal_not_found', $missing->get_error_code() );
		$this->assertWPError( $repo->set_status( $this->page()->ID, 'approved' ), 'a page is not a proposal' );
	}

	public function test_proposals_do_not_appear_in_list_content_and_taking_a_proposal_changes_no_page(): void {
		$page = $this->page( 'Current' );
		( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'title' => 'New title', 'prepared' => new PreparedContent( 'proposed', array(), PreparedContent::fingerprint( 'Current' ) ) ) );

		$this->assertSame( 'Current', get_post( $page->ID )->post_content );
		$this->assertSame( 'Target', get_post( $page->ID )->post_title );
		$this->assertSame( 'publish', get_post_status( $page->ID ) );
		$this->assertSame( array(), ( new Snapshots() )->for_post( $page->ID ) );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'post_parent' => $page->ID ) ) );
	}
}
