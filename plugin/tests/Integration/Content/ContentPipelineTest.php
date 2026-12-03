<?php

namespace NexoForge\Tests\Integration\Content;

use NexoForge\Content\ContentPipeline;
use NexoForge\Content\ContentWriter;
use NexoForge\Content\PreparedContent;
use NexoForge\Snapshots\Snapshots;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

/** T2: the reusable tree → markup pipeline and the apply-by-markup writer. */
final class ContentPipelineTest extends WP_UnitTestCase {

	use McpClient;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
		wp_set_current_user( $this->ai_id );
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

	private function page( string $html = '<h1>Old</h1>' ): \WP_Post {
		$prepared = ( new ContentPipeline() )->prepare( self::hero( $html ) );
		$this->assertNotWPError( $prepared );
		$result = ( new ContentWriter() )->apply( null, $prepared, array( 'type' => 'page', 'title' => 'Page', 'status' => 'draft' ) );
		$this->assertNotWPError( $result );
		return get_post( $result['id'] );
	}

	/** @return list<int> */
	private function snapshot_ids( int $id ): array {
		return array_map( 'intval', get_posts( array( 'post_type' => Snapshots::POST_TYPE, 'post_parent' => $id, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) );
	}

	/** @group divi */
	public function test_prepare_for_a_new_page_returns_markup_without_a_base_fingerprint(): void {
		$count    = wp_count_posts( 'page' )->draft;
		$prepared = ( new ContentPipeline() )->prepare( self::hero() );

		$this->assertInstanceOf( PreparedContent::class, $prepared );
		$this->assertNull( $prepared->base_sha256 );
		$this->assertSame( array(), $prepared->warnings );
		$this->assertStringContainsString( 'NexoForge', $prepared->markup );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** @group divi */
	public function test_prepare_for_an_existing_page_fingerprints_its_current_content_and_writes_nothing(): void {
		$post = $this->page();

		$prepared = ( new ContentPipeline() )->prepare( self::hero( '<h2>Proposal</h2>' ), $post );

		$this->assertNotWPError( $prepared );
		$this->assertSame( hash( 'sha256', $post->post_content ), $prepared->base_sha256 );
		$this->assertSame( PreparedContent::fingerprint( $post->post_content ), $prepared->base_sha256 );
		$this->assertStringContainsString( 'Proposal', $prepared->markup );
		$this->assertSame( $post->post_content, get_post( $post->ID )->post_content );
		$this->assertSame( array(), $this->snapshot_ids( $post->ID ) );
	}

	/** @group divi */
	public function test_the_fingerprint_follows_the_stored_content_not_the_proposal(): void {
		$post = $this->page();
		$one  = ( new ContentPipeline() )->prepare( self::hero( 'A' ), $post );
		wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => $post->post_content . '<!-- changed -->' ) ) );
		$two  = ( new ContentPipeline() )->prepare( self::hero( 'A' ), get_post( $post->ID ) );

		$this->assertSame( $one->markup, $two->markup );
		$this->assertNotSame( $one->base_sha256, $two->base_sha256 );
	}

	/** @group divi */
	public function test_prepare_returns_the_same_errors_as_the_tools(): void {
		$invalid = ( new ContentPipeline() )->prepare( array( array( 'name' => 'divi/not-a-module' ) ) );
		$bad     = self::hero();
		$bad[0]['children'][0]['children'][0]['children'][0]['attrs']['title'] = 'javascript:alert(1)';
		$unsafe  = ( new ContentPipeline() )->prepare( $bad );

		$this->assertWPError( $invalid );
		$this->assertSame( 'nexoforge_invalid_tree', $invalid->get_error_code() );
		$this->assertWPError( $unsafe );
		$this->assertSame( 'nexoforge_unsafe_url', $unsafe->get_error_code() );
	}

	/** @group divi */
	public function test_apply_to_an_existing_page_snapshots_the_old_version_before_writing_it(): void {
		$post = $this->page( '<h1>Old</h1>' );
		$log  = array();
		add_filter(
			'wp_insert_post_data',
			static function ( $data ) use ( $post, &$log ) {
				$log[] = array( $data['post_type'], (string) get_post( $post->ID )->post_content );
				return $data;
			}
		);
		$prepared = ( new ContentPipeline() )->prepare( self::hero( '<h2>New</h2>' ), $post );

		$result = ( new ContentWriter() )->apply( $post, $prepared, array( 'title' => 'Renamed' ) );

		$this->assertSame( array( 'id' => $post->ID, 'status' => 'draft', 'link' => get_permalink( $post->ID ) ), $result );
		$this->assertSame( Snapshots::POST_TYPE, $log[0][0] );
		$this->assertSame( $post->post_content, $log[0][1] );
		$this->assertSame( 'page', $log[1][0] );
		$snapshots = $this->snapshot_ids( $post->ID );
		$this->assertCount( 1, $snapshots );
		$this->assertSame( $post->post_content, get_post( $snapshots[0] )->post_content );
		$this->assertSame( $prepared->markup, get_post( $post->ID )->post_content );
		$this->assertSame( 'Renamed', get_the_title( $post->ID ) );
		$this->assertSame( 'on', get_post_meta( $post->ID, '_et_pb_use_divi_5', true ) );
	}

	/** @group divi */
	public function test_apply_stores_the_given_markup_byte_for_byte_and_does_not_validate_it(): void {
		$post   = $this->page();
		$markup = '<!-- wp:divi/not-a-real-module {"x":1} /-->';

		$result = ( new ContentWriter() )->apply( $post, $markup, array() );

		$this->assertNotWPError( $result );
		$this->assertSame( $markup, get_post( $post->ID )->post_content );
		$this->assertCount( 1, $this->snapshot_ids( $post->ID ) );
	}

	/** @group divi */
	public function test_apply_passes_the_prepared_warnings_on(): void {
		$post     = $this->page();
		$prepared = new PreparedContent( '<!-- wp:divi/placeholder /-->', array( 'careful' ), PreparedContent::fingerprint( $post->post_content ) );

		$result = ( new ContentWriter() )->apply( $post, $prepared, array() );

		$this->assertSame( array( 'careful' ), $result['warnings'] );
	}

	/** @group divi */
	public function test_apply_creates_a_new_page_without_a_snapshot(): void {
		$prepared = ( new ContentPipeline() )->prepare( self::hero() );

		$result = ( new ContentWriter() )->apply( null, $prepared, array( 'type' => 'page', 'title' => 'Fresh', 'status' => 'draft' ) );

		$this->assertSame( array( 'id', 'status', 'link' ), array_keys( $result ) );
		$this->assertSame( $prepared->markup, get_post( $result['id'] )->post_content );
		$this->assertSame( 'Fresh', get_the_title( $result['id'] ) );
		$this->assertSame( 'off', get_post_meta( $result['id'], '_et_pb_show_page_creation', true ) );
		$this->assertSame( array(), $this->snapshot_ids( $result['id'] ) );
	}

	/** @group divi */
	public function test_apply_refuses_markup_over_two_megabytes_and_stores_and_snapshots_nothing(): void {
		$post  = $this->page();
		$count = wp_count_posts( 'page' )->draft;
		$big   = str_repeat( 'a', \NexoForge\Content\TreeValidator::MAX_BYTES + 1 );
		$writer = new ContentWriter();

		$update = $writer->apply( $post, $big, array( 'title' => 'Changed' ) );
		$create = $writer->apply( null, new PreparedContent( $big ), array( 'type' => 'page', 'title' => 'x', 'status' => 'draft' ) );

		foreach ( array( $update, $create ) as $error ) {
			$this->assertWPError( $error );
			$this->assertSame( 'nexoforge_tree_too_large', $error->get_error_code() );
			$this->assertSame( 'The content is larger than 2 MB. Split it into several pages.', $error->get_error_message() );
		}
		$this->assertSame( $post->post_content, get_post( $post->ID )->post_content );
		$this->assertSame( 'Page', get_the_title( $post->ID ) );
		$this->assertSame( array(), $this->snapshot_ids( $post->ID ) );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** @group divi */
	public function test_apply_accepts_markup_of_exactly_two_megabytes(): void {
		$post   = $this->page();
		$markup = str_repeat( 'a', \NexoForge\Content\TreeValidator::MAX_BYTES );

		$result = ( new ContentWriter() )->apply( $post, $markup, array() );

		$this->assertNotWPError( $result );
	}

	/** @group divi */
	public function test_apply_without_markup_changes_only_the_fields_and_still_snapshots(): void {
		$post = $this->page();

		$result = ( new ContentWriter() )->apply( $post, null, array( 'title' => 'Only title' ) );

		$this->assertNotWPError( $result );
		$this->assertSame( 'Only title', get_the_title( $post->ID ) );
		$this->assertSame( $post->post_content, get_post( $post->ID )->post_content );
		$this->assertCount( 1, $this->snapshot_ids( $post->ID ) );
	}

	public function test_creating_without_markup_is_refused(): void {
		$count  = wp_count_posts( 'page' )->draft;
		$result = ( new ContentWriter() )->apply( null, null, array( 'type' => 'page', 'title' => 'x', 'status' => 'draft' ) );

		$this->assertWPError( $result );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}
}
