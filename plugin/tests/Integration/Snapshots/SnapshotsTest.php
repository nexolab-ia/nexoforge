<?php

namespace NexoForge\Tests\Integration\Snapshots;

use NexoForge\Access\AiUser;
use NexoForge\Snapshots\Snapshots;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_REST_Request;
use WP_UnitTestCase;

final class SnapshotsTest extends WP_UnitTestCase {

	use McpClient;

	private const HUMAN_CONTENT = "<!-- wp:paragraph -->\n<p>Escrito por una persona &amp; <strong>revisado</strong></p>\n<!-- /wp:paragraph -->\n<script>window.human = 1;</script>";

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function human_page( string $status = 'publish' ): int {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Página humana', 'post_status' => $status, 'post_content' => self::HUMAN_CONTENT ) );
		update_post_meta( $id, '_et_pb_page_layout', 'et_full_width_page' );
		update_post_meta( $id, '_unrelated_meta', 'keep' );
		wp_set_current_user( 0 );
		return $id;
	}

	/** @return array<int,array<string,mixed>> */
	private static function tree( string $html = '<p>AI</p>' ): array {
		return array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array(
			array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) ),
		) ) ) ) ) ) );
	}

	/** @return list<array<string,mixed>> */
	private function snapshots( int $id ): array {
		return $this->tool_ok( 'nexoforge-list-snapshots', array( 'id' => $id ) )['snapshots'];
	}

	public function test_tools_have_annotations_and_stay_private(): void {
		$expected = array( 'list-snapshots' => array( true, false, true ), 'rollback' => array( false, true, false ) );
		foreach ( $expected as $slug => $flags ) {
			$ability = wp_get_ability( 'nexoforge/' . $slug );
			$this->assertNotNull( $ability, $slug );
			$this->assertSame( 'nexoforge', $ability->get_category() );
			$this->assertArrayNotHasKey( 'mcp', $ability->get_meta() );
			$a = $ability->get_meta()['annotations'];
			$this->assertSame( $flags, array( $a['readonly'], $a['destructive'], $a['idempotent'] ), $slug );
		}
	}

	public function test_snapshot_type_is_private_and_not_in_rest(): void {
		$type = get_post_type_object( Snapshots::POST_TYPE );
		$this->assertNotNull( $type );
		$this->assertFalse( $type->public );
		$this->assertFalse( $type->show_ui );
		$this->assertFalse( $type->publicly_queryable );
		$this->assertFalse( $type->show_in_rest );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$types = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/types' ) )->get_data();
		$this->assertArrayNotHasKey( Snapshots::POST_TYPE, $types );
		$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/' . Snapshots::POST_TYPE ) )->get_status() );
	}

	/** @group divi */
	public function test_ai_update_of_a_human_page_snapshots_first_and_rollback_restores_byte_exact(): void {
		$id    = $this->human_page();
		$human = get_post( $id );

		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'Editada por IA', 'tree' => self::tree() ) );

		$this->assertNotSame( self::HUMAN_CONTENT, get_post( $id )->post_content );
		$list = $this->snapshots( $id );
		$this->assertCount( 1, $list );
		$this->assertSame( array( 'snapshot_id', 'created', 'author', 'title', 'reason', 'pinned' ), array_keys( $list[0] ) );
		$this->assertSame( 'Página humana', $list[0]['title'] );
		$this->assertSame( 'update', $list[0]['reason'] );
		$this->assertTrue( $list[0]['pinned'] );
		$this->assertSame( get_userdata( $this->ai_id )->display_name, $list[0]['author'] );
		$this->assertNotFalse( strtotime( $list[0]['created'] ) );

		$snapshot = get_post( $list[0]['snapshot_id'] );
		$this->assertSame( Snapshots::POST_TYPE, $snapshot->post_type );
		$this->assertSame( $id, (int) $snapshot->post_parent );
		$this->assertSame( $this->ai_id, (int) $snapshot->post_author );
		$this->assertSame( $human->post_content, $snapshot->post_content );

		$result = $this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $list[0]['snapshot_id'] ) );

		$this->assertSame( $id, $result['id'] );
		$this->assertSame( $list[0]['snapshot_id'], $result['restored_from'] );
		$restored = get_post( $id );
		$this->assertSame( $human->post_content, $restored->post_content );
		$this->assertSame( 'Página humana', $restored->post_title );
		$this->assertSame( 'publish', $restored->post_status );
		$this->assertSame( $human->post_author, $restored->post_author );
		$this->assertSame( 'et_full_width_page', get_post_meta( $id, '_et_pb_page_layout', true ) );
		$this->assertSame( '', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
		$this->assertSame( 'keep', get_post_meta( $id, '_unrelated_meta', true ) );
		// Rollback itself is snapshotted, so it can be undone.
		$this->assertCount( 2, $this->snapshots( $id ) );
		$this->assertSame( 'rollback', $this->snapshots( $id )[0]['reason'] );
	}

	/** @group divi */
	public function test_snapshot_stores_et_pb_meta_of_the_previous_state(): void {
		$id = $this->human_page();
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => self::tree() ) );
		$first = $this->snapshots( $id )[0]['snapshot_id'];
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => self::tree( '<p>Two</p>' ) ) );

		$this->assertSame( array( 'et_full_width_page' ), get_post_meta( $first, '_nexoforge_et_pb_meta', true )['_et_pb_page_layout'] );
		$second = $this->snapshots( $id )[0]['snapshot_id'];
		$this->assertSame( array( 'on' ), get_post_meta( $second, '_nexoforge_et_pb_meta', true )['_et_pb_use_divi_5'] );

		$this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $second ) );
		$this->assertSame( 'on', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
		$this->assertStringContainsString( '\u003cp\u003eAI\u003c/p\u003e', get_post( $id )->post_content );
	}

	public function test_delete_snapshots_and_rollback_untrashes(): void {
		$id = $this->human_page();

		$this->tool_ok( 'nexoforge-delete-content', array( 'id' => $id ) );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$list = $this->snapshots( $id );
		$this->assertSame( 'delete', $list[0]['reason'] );

		$this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $list[0]['snapshot_id'] ) );

		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( self::HUMAN_CONTENT, get_post( $id )->post_content );
	}

	public function test_rollback_respects_draft_only(): void {
		$id = $this->human_page();
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'X' ) );
		$snapshot = $this->snapshots( $id )[0]['snapshot_id'];
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
		update_option( AiUser::DRAFT_OPTION, '1' );

		$result = $this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $snapshot ) );

		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertStringContainsString( 'restored as a draft', $result['note'] );
		$this->assertSame( self::HUMAN_CONTENT, get_post( $id )->post_content );
	}

	public function test_draft_only_cannot_touch_published_pages_nor_roll_them_back(): void {
		$id = $this->human_page();
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'X' ) );
		$snapshot = $this->snapshots( $id )[0]['snapshot_id'];
		update_option( AiUser::DRAFT_OPTION, '1' );
		$before = get_post( $id );

		$update   = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'Y' ) );
		$rollback = $this->tool_failure( 'nexoforge-rollback', array( 'snapshot_id' => $snapshot ) );
		$list     = $this->tool_failure( 'nexoforge-list-snapshots', array( 'id' => $id ) );

		$this->assertStringContainsString( 'not allowed to edit', $update );
		$this->assertStringContainsString( 'not allowed to edit', $rollback );
		$this->assertStringContainsString( 'not allowed to edit', $list );
		$this->assertEquals( $before->post_title, get_post( $id )->post_title );
		$this->assertCount( 1, get_posts( array( 'post_type' => Snapshots::POST_TYPE, 'post_parent' => $id, 'post_status' => 'any', 'numberposts' => -1 ) ) );
	}

	/** @group divi */
	public function test_rollback_to_the_oldest_retained_snapshot_keeps_it_and_restores_divi_meta(): void {
		$id = $this->human_page();
		for ( $i = 1; $i <= Snapshots::KEEP + 1; $i++ ) {
			$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'AI ' . $i, 'tree' => self::tree() ) );
		}
		// Newest first: KEEP regular snapshots, then the pinned human original.
		$list   = $this->snapshots( $id );
		$oldest = $list[ Snapshots::KEEP - 1 ]['snapshot_id'];
		$this->assertSame( 'reason-update', 'reason-' . $list[ Snapshots::KEEP - 1 ]['reason'] );

		$this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $oldest ) );

		// The oldest regular snapshot holds the state after the first AI update.
		$this->assertSame( 'AI 1', get_post( $id )->post_title );
		$this->assertSame( 'on', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
		$this->assertSame( 'et_full_width_page', get_post_meta( $id, '_et_pb_page_layout', true ) );
		$this->assertNotNull( get_post( $oldest ), 'The snapshot being restored must survive pruning.' );
		$this->assertCount( Snapshots::KEEP + 1, $this->snapshots( $id ) );
	}

	/** @group divi */
	public function test_the_human_original_is_pinned_and_survives_pruning(): void {
		$id = $this->human_page();

		for ( $i = 1; $i <= 25; $i++ ) {
			$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'AI ' . $i, 'tree' => self::tree() ) );
		}

		$list   = $this->snapshots( $id );
		$pinned = array_values( array_filter( $list, static fn( $s ) => $s['pinned'] ) );
		$this->assertCount( 1, $pinned );
		$this->assertCount( Snapshots::KEEP, array_filter( $list, static fn( $s ) => ! $s['pinned'] ) );
		$this->assertSame( 'Página humana', $pinned[0]['title'] );

		$this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $pinned[0]['snapshot_id'] ) );

		$this->assertSame( self::HUMAN_CONTENT, get_post( $id )->post_content );
		$this->assertSame( 'et_full_width_page', get_post_meta( $id, '_et_pb_page_layout', true ) );
		$this->assertSame( '', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
		$after = $this->snapshots( $id );
		$this->assertCount( 1, array_filter( $after, static fn( $s ) => $s['pinned'] ) );
		$this->assertCount( Snapshots::KEEP, array_filter( $after, static fn( $s ) => ! $s['pinned'] ) );
	}

	/** @group divi */
	public function test_pages_created_by_the_ai_have_no_pinned_snapshot(): void {
		$id = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Mine', 'status' => 'draft', 'tree' => self::tree() ) )['id'];

		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'Mine 2' ) );

		$this->assertSame( array( false ), wp_list_pluck( $this->snapshots( $id ), 'pinned' ) );
	}

	public function test_only_the_newest_20_snapshots_are_kept(): void {
		$id = $this->human_page( 'draft' );

		for ( $i = 1; $i <= 22; $i++ ) {
			$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'Title ' . $i ) );
		}

		$list = $this->snapshots( $id );
		$this->assertCount( 21, $list );
		// Newest first: the snapshot taken before update 22 holds "Title 21"; "Title 1" is gone;
		// the pinned human original stays at the end.
		$this->assertSame( 'Title 21', $list[0]['title'] );
		$this->assertSame( 'Title 2', $list[19]['title'] );
		$this->assertSame( 'Página humana', $list[20]['title'] );
		$this->assertTrue( $list[20]['pinned'] );
	}

	public function test_rollback_errors(): void {
		$this->assertStringContainsString( 'No snapshot found with ID 999999', $this->tool_failure( 'nexoforge-rollback', array( 'snapshot_id' => 999999 ) ) );
		$page = $this->human_page();
		$this->assertStringContainsString( 'No snapshot found with ID ' . $page, $this->tool_failure( 'nexoforge-rollback', array( 'snapshot_id' => $page ) ) );
		$this->assertStringContainsString( 'No content found with ID 999999', $this->tool_failure( 'nexoforge-list-snapshots', array( 'id' => 999999 ) ) );
	}

	public function test_permanently_deleting_a_page_removes_its_snapshots(): void {
		$id = $this->human_page( 'draft' );
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'X' ) );

		wp_delete_post( $id, true );

		$this->assertSame( array(), get_posts( array( 'post_type' => Snapshots::POST_TYPE, 'post_status' => 'any', 'numberposts' => -1 ) ) );
	}
}
