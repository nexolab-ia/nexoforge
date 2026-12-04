<?php

namespace NexoForge\Tests\Integration\Content;

use NexoForge\Access\AiUser;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

/**
 * T2 characterisation: pins what create-content / update-content return and in which order they
 * validate, snapshot and write, so the pipeline/writer split cannot change it. Written before the
 * refactor and passing on the old code.
 */
final class ContentSaveCharacterisationTest extends WP_UnitTestCase {

	use McpClient;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
	}

	public function tear_down(): void {
		remove_all_filters( 'wp_insert_post_data' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** @return array<int,array<string,mixed>> */
	private static function hero( string $html = '<h1>NexoForge</h1>' ): array {
		return array(
			array(
				'name'     => 'divi/section',
				'children' => array(
					array(
						'name'     => 'divi/row',
						'children' => array(
							array(
								'name'     => 'divi/column',
								'children' => array(
									array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) ),
								),
							),
						),
					),
				),
			),
		);
	}

	/** @return list<int> Snapshot ids of a post, oldest first. */
	private function snapshot_ids( int $id ): array {
		return array_map( 'intval', get_posts( array( 'post_type' => 'nexoforge_snapshot', 'post_parent' => $id, 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) ) );
	}

	/** Records the post types written through wp_insert_post, in order, with the content of the target at that moment. */
	private function record_writes( int $target, array &$log ): void {
		add_filter(
			'wp_insert_post_data',
			static function ( $data ) use ( $target, &$log ) {
				$log[] = array( $data['post_type'], $target ? (string) get_post( $target )->post_content : '' );
				return $data;
			}
		);
	}

	/** @group divi */
	public function test_create_result_shape_meta_and_no_snapshot(): void {
		$result = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Hero', 'status' => 'draft', 'tree' => self::hero() ) );

		$id = $result['id'];
		$this->assertSame( array( 'id', 'status', 'link' ), array_keys( $result ) );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertSame( get_permalink( $id ), $result['link'] );
		$this->assertSame( array(), $this->snapshot_ids( $id ) );
		$this->assertSame( 'on', get_post_meta( $id, '_et_pb_use_builder', true ) );
		$this->assertSame( 'on', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
		$this->assertSame( 'off', get_post_meta( $id, '_et_pb_show_page_creation', true ) );
		$this->assertStringContainsString( 'NexoForge', get_post( $id )->post_content );
	}

	/** @group divi */
	public function test_update_takes_the_snapshot_before_writing_and_it_holds_the_old_version(): void {
		$id  = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Old', 'status' => 'draft', 'tree' => self::hero() ) )['id'];
		$old = get_post( $id )->post_content;
		$log = array();
		$this->record_writes( $id, $log );

		$result = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'New', 'tree' => self::hero( '<h2>Changed</h2>' ) ) );

		$this->assertSame( array( 'id' => $id, 'status' => 'draft', 'link' => get_permalink( $id ) ), $result );
		// First write is the snapshot (post still old), second is the page itself.
		$this->assertSame( 'nexoforge_snapshot', $log[0][0] );
		$this->assertSame( $old, $log[0][1] );
		$this->assertSame( 'page', $log[1][0] );
		$snapshots = $this->snapshot_ids( $id );
		$this->assertCount( 1, $snapshots );
		$this->assertSame( $old, get_post( $snapshots[0] )->post_content );
		$this->assertSame( 'Old', get_post( $snapshots[0] )->post_title );
		$this->assertSame( 'update', get_post_meta( $snapshots[0], \NexoForge\Snapshots\Snapshots::REASON_META, true ) );
		$this->assertSame( 'New', get_the_title( $id ) );
		$this->assertStringContainsString( 'Changed', get_post( $id )->post_content );
	}

	/** @group divi */
	public function test_update_title_only_snapshots_and_leaves_content_and_divi_meta_alone(): void {
		$id = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Old', 'status' => 'draft', 'tree' => self::hero() ) )['id'];
		$content = get_post( $id )->post_content;
		delete_post_meta( $id, '_et_pb_use_divi_5' );

		$result = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'Renamed' ) );

		$this->assertSame( array( 'id' => $id, 'status' => 'draft', 'link' => get_permalink( $id ) ), $result );
		$this->assertSame( $content, get_post( $id )->post_content );
		$this->assertSame( '', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
		$this->assertCount( 1, $this->snapshot_ids( $id ) );
	}

	/** @group divi */
	public function test_update_checks_status_before_the_tree_and_changes_nothing(): void {
		$id    = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Old', 'status' => 'draft', 'tree' => self::hero() ) )['id'];
		$saved = get_post( $id )->post_content;
		wp_set_current_user( $this->ai_id );
		add_filter( 'user_has_cap', static fn( $caps ) => array_merge( $caps, array( 'publish_pages' => false ) ) );

		$error = ( new \NexoForge\Content\Abilities() )->update_content( array( 'id' => $id, 'status' => 'publish', 'tree' => array( array( 'name' => 'divi/not-a-module' ) ) ) );

		$this->assertWPError( $error );
		$this->assertSame( 'nexoforge_publish_not_allowed', $error->get_error_code() );
		$this->assertSame( $saved, get_post( $id )->post_content );
		$this->assertSame( array(), $this->snapshot_ids( $id ) );
	}

	/** @group divi */
	public function test_update_of_trashed_content_is_refused_with_its_code(): void {
		$id = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Old', 'status' => 'draft', 'tree' => self::hero() ) )['id'];
		wp_trash_post( $id );
		wp_set_current_user( $this->ai_id );

		$error = ( new \NexoForge\Content\Abilities() )->update_content( array( 'id' => $id, 'title' => 'x', 'tree' => self::hero() ) );

		$this->assertWPError( $error );
		$this->assertSame( 'nexoforge_in_trash', $error->get_error_code() );
		$this->assertSame( array(), $this->snapshot_ids( $id ) );
	}

	/** @group divi */
	public function test_invalid_tree_error_code_and_nothing_written_on_create_and_update(): void {
		$id    = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Old', 'status' => 'draft', 'tree' => self::hero() ) )['id'];
		$saved = get_post( $id )->post_content;
		wp_set_current_user( $this->ai_id );
		$count = wp_count_posts( 'page' )->draft;
		$bad   = array( array( 'name' => 'divi/not-a-module' ) );
		$abilities = new \NexoForge\Content\Abilities();

		$create = $abilities->create_content( array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $bad ) );
		$update = $abilities->update_content( array( 'id' => $id, 'title' => 'Changed', 'tree' => $bad ) );

		foreach ( array( $create, $update ) as $error ) {
			$this->assertWPError( $error );
			$this->assertSame( 'nexoforge_invalid_tree', $error->get_error_code() );
			$this->assertStringStartsWith( "The content tree has 1 problem:\n- ", $error->get_error_message() );
		}
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
		$this->assertSame( $saved, get_post( $id )->post_content );
		$this->assertSame( 'Old', get_the_title( $id ) );
		$this->assertSame( array(), $this->snapshot_ids( $id ) );
	}

	/** @group divi */
	public function test_markup_over_two_megabytes_is_refused_before_anything_is_stored(): void {
		$id    = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Old', 'status' => 'draft', 'tree' => self::hero() ) )['id'];
		$saved = get_post( $id )->post_content;
		wp_set_current_user( $this->ai_id );
		$count = wp_count_posts( 'page' )->draft;
		$big   = self::hero( str_repeat( 'a', 2 * 1024 * 1024 + 10 ) );

		$abilities = new \NexoForge\Content\Abilities();
		$update    = $abilities->update_content( array( 'id' => $id, 'tree' => $big ) );
		$create    = $abilities->create_content( array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $big ) );

		foreach ( array( $create, $update ) as $error ) {
			$this->assertWPError( $error );
			$this->assertContains( $error->get_error_code(), array( 'nexoforge_tree_too_large', 'nexoforge_invalid_tree' ) );
		}
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
		$this->assertSame( $saved, get_post( $id )->post_content );
		$this->assertSame( array(), $this->snapshot_ids( $id ) );
	}
}
