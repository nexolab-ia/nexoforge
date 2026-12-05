<?php

namespace NexoForge\Tests\Integration\Content;

use NexoForge\Access\AiUser;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

final class ContentToolsTest extends WP_UnitTestCase {

	use McpClient;

	private const TOOLS = array(
		'list-content',
		'get-content',
		'create-content',
		'update-content',
		'delete-content',
		'upload-media',
	);

	// 1x1 transparent PNG.
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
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
									array( 'name' => 'divi/button', 'attrs' => array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'text' => 'Start', 'linkUrl' => 'https://example.com/' ) ) ) ) ) ),
								),
							),
						),
					),
				),
			),
		);
	}

	/** @return array<string,mixed> */
	private function create( array $extra = array() ): array {
		return $this->tool_ok( 'nexoforge-create-content', array_merge( array( 'type' => 'page', 'title' => 'Hero', 'status' => 'draft', 'tree' => self::hero() ), $extra ) );
	}

	private function fake_http( string $body, string $type = 'image/png', int $code = 200 ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) use ( $body, $type, $code ) {
				if ( ! empty( $args['filename'] ) ) {
					file_put_contents( $args['filename'], $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				}
				return array(
					'headers'  => array( 'content-type' => $type ),
					'body'     => '',
					'response' => array( 'code' => $code, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => $args['filename'] ?? null,
				);
			},
			10,
			2
		);
	}

	public function test_tools_are_listed_and_private_with_annotations(): void {
		$headers = $this->bearer( ( new \NexoForge\Mcp\ConnectorKey() )->generate() );
		$init    = $this->initialize( $headers );
		$headers['Mcp-Session-Id'] = $init->get_headers()['Mcp-Session-Id'] ?? '';
		$names   = wp_list_pluck( $this->payload( $this->rpc( 'tools/list', array(), $headers, array(), 2 ) )['result']['tools'], 'name' );

		$expected = array(
			'list-content'   => array( true, false, true ),
			'get-content'    => array( true, false, true ),
			'create-content' => array( false, false, false ),
			'update-content' => array( false, true, true ),
			'delete-content' => array( false, true, true ),
			'upload-media'   => array( false, false, false ),
		);
		foreach ( self::TOOLS as $slug ) {
			$this->assertContains( 'nexoforge-' . $slug, $names, $slug );
			$ability = wp_get_ability( 'nexoforge/' . $slug );
			$this->assertSame( 'nexoforge', $ability->get_category() );
			$this->assertArrayNotHasKey( 'mcp', $ability->get_meta() );
			$a = $ability->get_meta()['annotations'];
			$this->assertSame( $expected[ $slug ], array( $a['readonly'], $a['destructive'], $a['idempotent'] ), $slug );
		}
	}

	/** @group divi */
	public function test_create_draft_stores_divi5_markup_and_meta(): void {
		$result = $this->create();

		$this->assertSame( 'draft', $result['status'] );
		$post = get_post( $result['id'] );
		$this->assertSame( 'page', $post->post_type );
		$this->assertSame( 'Hero', $post->post_title );
		$this->assertSame( $this->ai_id, (int) $post->post_author );
		$this->assertSame( get_permalink( $post ), $result['link'] );

		$blocks = parse_blocks( $post->post_content );
		$this->assertSame( 'divi/placeholder', $blocks[0]['blockName'] );
		$section = array_values( array_filter( $blocks[0]['innerBlocks'], static fn( $b ) => null !== $b['blockName'] ) )[0];
		$this->assertSame( 'divi/section', $section['blockName'] );
		$this->assertSame( (string) wp_get_theme( 'Divi' )->get( 'Version' ), $section['attrs']['builderVersion'] );

		$this->assertSame( 'on', get_post_meta( $post->ID, '_et_pb_use_builder', true ) );
		$this->assertSame( 'on', get_post_meta( $post->ID, '_et_pb_use_divi_5', true ) );
	}

	/** @group divi */
	public function test_create_publish_publishes_by_default(): void {
		$result = $this->create( array( 'status' => 'publish', 'type' => 'post', 'title' => 'News' ) );

		$this->assertSame( 'publish', $result['status'] );
		$this->assertSame( 'publish', get_post_status( $result['id'] ) );
		$this->assertSame( 'post', get_post_type( $result['id'] ) );
	}

	/** @group divi */
	public function test_create_project(): void {
		$result = $this->create( array( 'type' => 'project', 'title' => 'Case study' ) );

		$this->assertSame( 'project', get_post_type( $result['id'] ) );
	}

	public function test_create_rejects_other_types_and_statuses(): void {
		$count = wp_count_posts( 'page' )->draft;

		$call = $this->call_tool( 'nexoforge-create-content', array( 'type' => 'attachment', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero() ) );
		$this->assertTrue( $call['result']['isError'] ?? isset( $call['error'] ), wp_json_encode( $call ) );
		$call = $this->call_tool( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'private', 'tree' => self::hero() ) );
		$this->assertTrue( $call['result']['isError'] ?? isset( $call['error'] ), wp_json_encode( $call ) );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** @group divi */
	public function test_draft_only_blocks_publish_with_a_clear_message(): void {
		update_option( AiUser::DRAFT_OPTION, '1' );
		$before = wp_count_posts( 'page' );

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'publish', 'tree' => self::hero() ) );

		$this->assertSame( 'Publishing is not allowed for the AI user on this site: it can only save drafts. Use status "draft".', $error );
		$this->assertEquals( $before, wp_count_posts( 'page' ) );

		$this->assertSame( 'draft', $this->create()['status'] );
	}

	/** @group divi */
	public function test_draft_only_blocks_update_to_publish(): void {
		$id = $this->create()['id'];
		update_option( AiUser::DRAFT_OPTION, '1' );

		$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id, 'status' => 'publish' ) );

		$this->assertStringContainsString( 'Use status "draft"', $error );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	/** @group divi */
	public function test_get_content_returns_the_compact_tree(): void {
		$created = $this->create();

		$result = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $created['id'] ) );

		$this->assertSame( array( 'id', 'title', 'status', 'type', 'link', 'is_divi5', 'tree' ), array_keys( $result ) );
		$this->assertSame( 'Hero', $result['title'] );
		$this->assertSame( 'draft', $result['status'] );
		$this->assertTrue( $result['is_divi5'] );
		$section = $result['tree'][0];
		$this->assertSame( 'divi/section', $section['name'] );
		$this->assertSame( 'divi/row', $section['children'][0]['name'] );
		$column = $section['children'][0]['children'][0];
		$this->assertSame( array( 'divi/text', 'divi/button' ), wp_list_pluck( $column['children'], 'name' ) );
		$this->assertSame( '<h1>NexoForge</h1>', $column['children'][0]['attrs']['content']['innerContent']['desktop']['value'] );
		$this->assertStringNotContainsString( 'builderVersion', (string) wp_json_encode( $result['tree'] ) );
		$this->assertStringNotContainsString( 'placeholder', (string) wp_json_encode( $result['tree'] ) );
	}

	public function test_get_content_unknown_id_and_other_types_fail(): void {
		$this->assertStringContainsString( 'No content found with ID 999999', $this->tool_failure( 'nexoforge-get-content', array( 'id' => 999999 ) ) );

		$att = self::factory()->attachment->create_object( array( 'file' => 'x.png', 'post_mime_type' => 'image/png' ) );
		$this->assertStringContainsString( 'is not a page, post or project', $this->tool_failure( 'nexoforge-get-content', array( 'id' => $att ) ) );
	}

	/** @group divi */
	public function test_list_content_filters_and_shape(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$plain = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Plain human page', 'post_status' => 'publish', 'post_content' => '<p>old</p>' ) );
		$mine  = $this->create( array( 'title' => 'Zebra hero' ) )['id'];
		$this->create( array( 'type' => 'post', 'title' => 'A post' ) );

		$pages = $this->tool_ok( 'nexoforge-list-content', array( 'type' => 'page' ) );
		$byId  = array_column( $pages['items'], null, 'id' );

		$this->assertSame( array( 'id', 'title', 'status', 'type', 'modified', 'link', 'is_divi5' ), array_keys( $byId[ $mine ] ) );
		$this->assertTrue( $byId[ $mine ]['is_divi5'] );
		$this->assertFalse( $byId[ $plain ]['is_divi5'] );
		$this->assertSame( 'page', $byId[ $mine ]['type'] );
		$this->assertNotContains( 'A post', wp_list_pluck( $pages['items'], 'title' ) );

		$drafts = $this->tool_ok( 'nexoforge-list-content', array( 'type' => 'page', 'status' => 'draft' ) );
		$this->assertSame( array( $mine ), wp_list_pluck( $drafts['items'], 'id' ) );

		$found = $this->tool_ok( 'nexoforge-list-content', array( 'type' => 'page', 'search' => 'Zebra' ) );
		$this->assertSame( array( $mine ), wp_list_pluck( $found['items'], 'id' ) );

		$paged = $this->tool_ok( 'nexoforge-list-content', array( 'type' => 'page', 'per_page' => 1, 'page' => 2 ) );
		$this->assertCount( 1, $paged['items'] );
		$this->assertSame( 2, $paged['page'] );
		$this->assertGreaterThanOrEqual( 2, $paged['total'] );
	}

	public function test_list_content_per_page_is_capped_at_50(): void {
		$call = $this->call_tool( 'nexoforge-list-content', array( 'type' => 'page', 'per_page' => 51 ) );

		$this->assertTrue( $call['result']['isError'] ?? isset( $call['error'] ), wp_json_encode( $call ) );
	}

	/** @group divi */
	public function test_update_changes_title_status_and_tree(): void {
		$id = $this->create()['id'];

		$result = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'New title', 'status' => 'publish', 'tree' => self::hero( '<h2>Changed</h2>' ) ) );

		$this->assertSame( array( 'id' => $id, 'status' => 'publish', 'link' => get_permalink( $id ) ), $result );
		$this->assertSame( 'New title', get_the_title( $id ) );
		$this->assertStringContainsString( 'Changed', get_post( $id )->post_content );
		$this->assertSame( 'on', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
	}

	/** @group divi */
	public function test_update_without_changes_is_an_error(): void {
		$id = $this->create()['id'];

		$this->assertStringContainsString( 'Nothing to update', $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id ) ) );
	}

	/** @group divi */
	public function test_invalid_tree_lists_every_problem_and_saves_nothing(): void {
		$id    = $this->create()['id'];
		$saved = get_post( $id )->post_content;
		$tree  = array(
			array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array(
				array( 'name' => 'divi/foo' ),
				array( 'name' => 'divi/text', 'attrs' => array( 'a' ) ),
			) ) ) ) ) ),
			array( 'name' => 'divi/text' ),
		);

		$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id, 'tree' => $tree ) );

		$this->assertStringContainsString( 'tree[0].children[0].children[0].children[0]: unknown module divi/foo', $error );
		$this->assertStringContainsString( 'tree[0].children[0].children[0].children[1]: attrs must be an object', $error );
		$this->assertStringContainsString( 'tree[1]: divi/text cannot be at the top level', $error );
		$this->assertSame( $saved, get_post( $id )->post_content );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'nexoforge_snapshot', 'post_parent' => $id, 'post_status' => 'any' ) ) );

		$count  = wp_count_posts( 'page' )->draft;
		$create = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $tree ) );
		$this->assertStringContainsString( 'unknown module divi/foo', $create );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/**
	 * A section whose background holds $gradient (and optionally a background image).
	 *
	 * @param array<string,mixed> $gradient
	 * @return array<int,array<string,mixed>>
	 */
	private static function gradient_section( array $gradient, ?string $image = null ): array {
		$value = array( 'color' => '#101010', 'gradient' => $gradient );
		if ( null !== $image ) {
			$value['image'] = array( 'url' => $image, 'size' => 'cover', 'position' => 'center', 'repeat' => 'no-repeat' );
		}
		$tree                                 = self::hero( '<h1>Hola</h1>' );
		$tree[0]['attrs']['module']['decoration']['background']['desktop']['value'] = $value;
		return $tree;
	}

	/** @return array<string,mixed> */
	private static function stops( string $from = '0', string $to = '100' ): array {
		return array(
			'enabled'   => 'on',
			'type'      => 'linear',
			'direction' => '180deg',
			'stops'     => array( array( 'position' => $from, 'color' => 'rgba(0,0,0,0.6)' ), array( 'position' => $to, 'color' => 'rgba(0,0,0,0.8)' ) ),
		);
	}

	/** The CSS rules Divi prints for the sections of a published page (module counters run on across tests, hence \d+). */
	private function rendered_css( int $id ): string {
		$post = get_post( $id );
		$this->go_to( get_permalink( $post ) );
		ob_start();
		$html = apply_filters( 'the_content', $post->post_content );
		do_action( 'wp_head' );
		do_action( 'wp_footer' );
		$out = $html . ob_get_clean();
		preg_match_all( '/\.et_pb_section_\d+\s*\{[^}]*\}/', $out, $rules );
		return implode( "\n", $rules[0] );
	}

	/**
	 * B18: a stop position with a unit ("0%") makes Divi drop every stop, so the CSS became
	 * `background-image:url(…),!important` and the section lost its image. Both create and update refuse it.
	 *
	 * @group divi
	 */
	public function test_a_gradient_stop_position_with_a_unit_is_refused_and_saves_nothing(): void {
		$id    = $this->create()['id'];
		$saved = get_post( $id )->post_content;
		$tree  = self::gradient_section( self::stops( '0%', '100%' ), 'https://example.com/hero.jpg' );
		$path  = 'tree[0].attrs.module.decoration.background.desktop.value.gradient.stops';

		$update = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id, 'tree' => $tree ) );
		$this->assertStringContainsString( 'The content tree has 2 problems:', $update );
		$this->assertStringContainsString( "- {$path}.0.position: \"0%\" is not a valid stop position; use a plain number without a unit, e.g. \"0\" or \"100\" (the unit comes from gradient.length)", $update );
		$this->assertStringContainsString( "- {$path}.1.position: \"100%\" is not a valid stop position; use a plain number without a unit, e.g. \"0\" or \"100\" (the unit comes from gradient.length)", $update );
		$this->assertSame( $saved, get_post( $id )->post_content );

		$count  = wp_count_posts( 'page' )->draft;
		$create = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $tree ) );
		$this->assertStringContainsString( 'is not a valid stop position', $create );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** @group divi */
	public function test_a_gradient_needs_two_stops_that_are_objects_with_a_position_and_a_colour(): void {
		$path = 'tree[0].attrs.module.decoration.background.desktop.value.gradient.stops';
		$one  = self::stops();
		$one['stops'] = array( $one['stops'][0] );
		$bad  = self::stops();
		$bad['stops'] = array( 'red', array( 'color' => '#ffffff' ), array( 'position' => '100', 'color' => '' ) );

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::gradient_section( $one ) ) );
		$this->assertStringContainsString( "- {$path}: a gradient needs at least 2 stops, e.g. [{\"position\":\"0\",\"color\":\"#000000\"},{\"position\":\"100\",\"color\":\"#ffffff\"}]", $error );

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::gradient_section( $bad ) ) );
		$this->assertStringContainsString( "- {$path}.0: a stop must be an object like {\"position\":\"0\",\"color\":\"#000000\"}", $error );
		$this->assertStringContainsString( "- {$path}.1.position: a stop needs a position, a plain number such as \"0\" or \"100\"", $error );
		$this->assertStringContainsString( "- {$path}.2.color: a stop needs a colour string such as \"#000000\" or \"rgba(0,0,0,0.5)\"", $error );
	}

	/** @group divi */
	public function test_a_valid_gradient_is_accepted_and_stored(): void {
		$result = $this->create( array( 'tree' => self::gradient_section( self::stops( '0', '62.5' ) ) ) );

		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $result['id'] ) )['tree'];
		$this->assertSame( self::stops( '0', '62.5' ), $tree[0]['attrs']['module']['decoration']['background']['desktop']['value']['gradient'] );
	}

	/**
	 * The gradient renders as Divi CSS, and with overlaysImage it is drawn above the image: both are in one declaration.
	 *
	 * @group divi
	 */
	public function test_a_valid_gradient_and_a_background_image_render_together(): void {
		$tree   = self::gradient_section( self::stops() + array( 'overlaysImage' => 'on' ), 'https://example.com/hero.jpg' );
		$result = $this->create( array( 'status' => 'publish', 'tree' => $tree ) );
		$css    = $this->rendered_css( $result['id'] );

		$this->assertStringContainsString( "url('https://example.com/hero.jpg')", $css );
		$this->assertMatchesRegularExpression( '/background-image:\s*linear-gradient\(180deg,rgba\(0,0,0,0\.6\) 0%,rgba\(0,0,0,0\.8\) 100%\),\s*url\(/', $css );
		$this->assertStringNotContainsString( ',!important', $css );
	}

	/** A gradient the person turned off keeps whatever stops it had. */
	/** @group divi */
	public function test_a_disabled_gradient_is_not_checked(): void {
		$gradient = array( 'enabled' => 'off', 'stops' => array( array( 'position' => '0%', 'color' => '#000' ) ) );

		$this->assertArrayHasKey( 'id', $this->create( array( 'tree' => self::gradient_section( $gradient ) ) ) );
	}

	/** @group divi */
	public function test_too_many_nodes_is_a_tool_error(): void {
		$modules = array_fill( 0, 2001, array( 'name' => 'divi/divider' ) );
		$tree    = array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => $modules ) ) ) ) ) );

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $tree ) );

		$this->assertStringContainsString( 'too many nodes', $error );
	}

	/** The AI user has no unfiltered_html: kses must neither break the markup nor let scripts through. */
	/** @group divi */
	public function test_kses_keeps_valid_markup_and_strips_scripts(): void {
		$result = $this->create( array( 'tree' => self::hero( '<h2>Hola</h2><script>alert(1)</script>' ) ) );

		$this->assertFalse( user_can( $this->ai_id, 'unfiltered_html' ) );
		$content = get_post( $result['id'] )->post_content;
		$this->assertStringNotContainsString( '<script', $content );

		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $result['id'] ) )['tree'];
		$text = $tree[0]['children'][0]['children'][0]['children'][0];
		$this->assertSame( 'divi/text', $text['name'] );
		$this->assertStringContainsString( '<h2>Hola</h2>', $text['attrs']['content']['innerContent']['desktop']['value'] );
		$this->assertStringNotContainsString( '<script', $text['attrs']['content']['innerContent']['desktop']['value'] );
	}

	/** @group divi */
	public function test_saved_page_renders_text_and_button_modules(): void {
		$result = $this->create( array( 'status' => 'publish', 'tree' => self::hero( '<h2>Hola</h2>' ) ) );

		$post = get_post( $result['id'] );
		$this->go_to( get_permalink( $post ) );
		$this->assertTrue( is_page( $post->ID ) );
		$html = apply_filters( 'the_content', $post->post_content );

		$this->assertStringContainsString( 'et_pb_text', $html );
		$this->assertStringContainsString( '<h2>Hola</h2>', $html );
		$this->assertStringContainsString( 'et_pb_button', $html );
	}

	/** @group divi */
	public function test_delete_moves_to_trash_and_never_force_deletes(): void {
		$id = $this->create( array( 'status' => 'publish' ) )['id'];

		$result = $this->tool_ok( 'nexoforge-delete-content', array( 'id' => $id ) );

		$this->assertSame( array( 'id' => $id, 'status' => 'trash' ), $result );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertNotEmpty( get_posts( array( 'post_type' => 'nexoforge_snapshot', 'post_parent' => $id, 'post_status' => 'any' ) ) );
		$this->assertStringContainsString( 'already in the trash', $this->tool_failure( 'nexoforge-delete-content', array( 'id' => $id ) ) );
	}

	/** @group divi */
	public function test_delete_requires_the_meta_cap(): void {
		$id = $this->create( array( 'status' => 'publish' ) )['id'];
		update_option( AiUser::DRAFT_OPTION, '1' );

		$error = $this->tool_failure( 'nexoforge-delete-content', array( 'id' => $id ) );

		$this->assertStringContainsString( 'not allowed to delete', $error );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_upload_media_sideloads_an_image(): void {
		$this->fake_http( (string) base64_decode( self::PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$result = $this->tool_ok( 'nexoforge-upload-media', array( 'url' => 'https://images.example.org/path/hero.png?x=1', 'title' => 'Hero image', 'alt' => 'A hero' ) );

		$this->assertSame( array( 'id', 'url' ), array_keys( $result ) );
		$this->assertSame( 'attachment', get_post_type( $result['id'] ) );
		$this->assertSame( 'image/png', get_post_mime_type( $result['id'] ) );
		$this->assertSame( 'Hero image', get_the_title( $result['id'] ) );
		$this->assertSame( 'A hero', get_post_meta( $result['id'], '_wp_attachment_image_alt', true ) );
		$this->assertSame( wp_get_attachment_url( $result['id'] ), $result['url'] );
		$this->assertStringEndsWith( '.png', $result['url'] );
	}

	public function test_upload_media_rejects_non_images(): void {
		$this->fake_http( '<?php echo 1;', 'text/plain' );
		$attachments = (int) wp_count_posts( 'attachment' )->inherit;

		$error = $this->tool_failure( 'nexoforge-upload-media', array( 'url' => 'https://images.example.org/evil.png' ) );

		$this->assertStringContainsString( 'not a supported image', $error );
		$this->assertSame( $attachments, (int) wp_count_posts( 'attachment' )->inherit );
	}

	public function test_upload_media_rejects_oversized_images(): void {
		$this->fake_http( (string) base64_decode( self::PNG ) . str_repeat( 'a', 10 * 1024 * 1024 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertStringContainsString( 'larger than 10 MB', $this->tool_failure( 'nexoforge-upload-media', array( 'url' => 'https://images.example.org/big.png' ) ) );
	}

	public function test_upload_media_only_accepts_http_and_https(): void {
		foreach ( array( 'ftp://images.example.org/a.png', 'file:///etc/passwd', 'javascript:alert(1)', 'not a url' ) as $url ) {
			$this->assertStringContainsString( 'Only http and https URLs', $this->tool_failure( 'nexoforge-upload-media', array( 'url' => $url ) ), $url );
		}
	}

	public function test_upload_media_rejects_private_addresses(): void {
		foreach ( array( 'http://127.0.0.1/a.png', 'http://localhost/a.png', 'http://10.0.0.5/a.png' ) as $url ) {
			$this->tool_failure( 'nexoforge-upload-media', array( 'url' => $url ) );
		}
		$this->assertSame( 0, (int) wp_count_posts( 'attachment' )->inherit );
	}

	/** Creates a media library item whose file lives under the uploads directory. */
	private function attachment( string $file = '2024/05/hero.jpg', int $parent = 0, string $mime = 'image/jpeg' ): int {
		$id = self::factory()->attachment->create_object( $file, $parent, array( 'post_mime_type' => $mime, 'post_title' => 'Hero' ) );
		update_post_meta( $id, '_wp_attachment_metadata', array( 'file' => $file, 'sizes' => array( 'medium' => array( 'file' => preg_replace( '/\.jpg$/', '-300x200.jpg', basename( $file ) ), 'width' => 300, 'height' => 200 ) ) ) );
		return $id;
	}

	/** @param list<string> $fetched Receives every URL requested over HTTP. */
	private function track_http( array &$fetched ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$fetched ) {
				$fetched[] = $url;
				return new \WP_Error( 'blocked', 'no network in tests' );
			},
			10,
			3
		);
	}

	public function test_upload_media_reuses_an_attachment_given_by_its_own_url(): void {
		$id      = $this->attachment();
		$fetched = array();
		$this->track_http( $fetched );
		$count = (int) wp_count_posts( 'attachment' )->inherit;
		$url   = wp_get_attachment_url( $id );

		$result = $this->tool_ok( 'nexoforge-upload-media', array( 'url' => $url, 'title' => 'Ignored', 'alt' => 'Ignored' ) );

		$this->assertSame( array( 'id' => $id, 'url' => $url, 'reused' => true ), $result );
		$this->assertSame( array(), $fetched );
		$this->assertSame( $count, (int) wp_count_posts( 'attachment' )->inherit );
		$this->assertSame( 'Hero', get_the_title( $id ) );
		$this->assertSame( '', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	public function test_upload_media_maps_resized_and_scaled_variants_to_the_original(): void {
		$id      = $this->attachment();
		$fetched = array();
		$this->track_http( $fetched );
		$base = dirname( wp_get_attachment_url( $id ) );

		foreach ( array( '/hero-300x200.jpg', '/hero-300x200.jpg?ver=2', '/hero-scaled.jpg', '/hero-scaled-300x200.jpg' ) as $tail ) {
			$result = $this->tool_ok( 'nexoforge-upload-media', array( 'url' => $base . $tail ) );
			$this->assertSame( $id, $result['id'], $tail );
			$this->assertTrue( $result['reused'], $tail );
		}
		$this->assertSame( array(), $fetched );
	}

	public function test_upload_media_maps_a_scaled_attachment_from_its_unscaled_name(): void {
		$id = $this->attachment( '2024/05/big-scaled.jpg' );
		update_post_meta( $id, '_wp_attachment_metadata', array( 'file' => '2024/05/big-scaled.jpg', 'original_image' => 'big.jpg', 'sizes' => array() ) );
		$fetched = array();
		$this->track_http( $fetched );

		$result = $this->tool_ok( 'nexoforge-upload-media', array( 'url' => dirname( wp_get_attachment_url( $id ) ) . '/big-1024x768.jpg' ) );

		$this->assertSame( $id, $result['id'] );
		$this->assertSame( array(), $fetched );
	}

	public function test_upload_media_recognises_the_site_host_case_insensitively_and_with_default_ports(): void {
		$id      = $this->attachment();
		$fetched = array();
		$this->track_http( $fetched );
		$url  = wp_get_attachment_url( $id );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		foreach ( array( str_replace( $host, strtoupper( $host ), $url ), str_replace( $host, $host . ':80', $url ) ) as $variant ) {
			$this->assertSame( $id, $this->tool_ok( 'nexoforge-upload-media', array( 'url' => $variant ) )['id'], $variant );
		}
		$this->assertSame( array(), $fetched );
	}

	public function test_upload_media_refuses_other_urls_of_this_site_without_any_request(): void {
		$fetched = array();
		$this->track_http( $fetched );
		$count = (int) wp_count_posts( 'attachment' )->inherit;
		$home  = untrailingslashit( home_url() );
		$up    = wp_get_upload_dir()['baseurl'];

		foreach ( array( $home . '/wp-login.php', $home . '/a-page/', $up . '/2024/05/no-such-file.jpg', $up . '/../wp-config.php', strtoupper( $home ) . '/x.png' ) as $url ) {
			$error = $this->tool_failure( 'nexoforge-upload-media', array( 'url' => $url ) );
			$this->assertStringContainsString( 'belongs to this site', $error, $url );
			$this->assertStringContainsString( 'existing media', $error, $url );
		}
		$this->assertSame( array(), $fetched );
		$this->assertSame( $count, (int) wp_count_posts( 'attachment' )->inherit );
	}

	public function test_upload_media_refuses_an_own_attachment_the_user_cannot_read(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$parent = self::factory()->post->create( array( 'post_author' => $admin, 'post_status' => 'private' ) );
		$id     = $this->attachment( '2024/05/secret.jpg', $parent );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse( current_user_can( 'read_post', $id ) );
		$fetched = array();
		$this->track_http( $fetched );

		$result = ( new \NexoForge\Content\MediaUploader() )->upload( wp_get_attachment_url( $id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_same_site_url', $result->get_error_code() );
		$this->assertSame( array(), $fetched );
	}

	public function test_upload_media_refuses_own_attachments_that_are_not_supported_images(): void {
		$fetched = array();
		$this->track_http( $fetched );
		$up = wp_get_upload_dir()['baseurl'];
		foreach ( array( 'doc.pdf' => 'application/pdf', 'clip.mp4' => 'video/mp4', 'pic.svg' => 'image/svg+xml', 'pic.bmp' => 'image/bmp' ) as $name => $mime ) {
			$this->attachment( '2024/05/' . $name, 0, $mime );
			$this->assertStringContainsString( 'belongs to this site', $this->tool_failure( 'nexoforge-upload-media', array( 'url' => $up . '/2024/05/' . $name ) ), $name );
		}
		foreach ( array( 'a.jpg' => 'image/jpeg', 'a.png' => 'image/png', 'a.gif' => 'image/gif', 'a.webp' => 'image/webp', 'a.avif' => 'image/avif' ) as $name => $mime ) {
			$id = $this->attachment( '2024/06/' . $name, 0, $mime );
			$this->assertSame( $id, $this->tool_ok( 'nexoforge-upload-media', array( 'url' => $up . '/2024/06/' . $name ) )['id'], $name );
		}
		$this->assertSame( array(), $fetched );
	}

	public function test_upload_media_reuses_file_names_containing_two_dots_but_refuses_traversal(): void {
		$id      = $this->attachment( '2024/05/my..photo.jpg' );
		$fetched = array();
		$this->track_http( $fetched );
		$up = wp_get_upload_dir()['baseurl'];

		$this->assertSame( $id, $this->tool_ok( 'nexoforge-upload-media', array( 'url' => $up . '/2024/05/my..photo.jpg' ) )['id'] );
		foreach ( array( $up . '/2024/../hero.jpg', $up . '/2024/%2e%2e/hero.jpg', $up . '/../wp-config.php' ) as $url ) {
			$this->assertStringContainsString( 'belongs to this site', $this->tool_failure( 'nexoforge-upload-media', array( 'url' => $url ) ), $url );
		}
		$this->assertSame( array(), $fetched );
	}

	public function test_upload_media_treats_a_trailing_dot_host_as_the_same_site(): void {
		$id      = $this->attachment();
		$fetched = array();
		$this->track_http( $fetched );
		$url  = wp_get_attachment_url( $id );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		$this->assertSame( $id, $this->tool_ok( 'nexoforge-upload-media', array( 'url' => str_replace( $host, $host . '.', $url ) ) )['id'] );
		$this->assertTrue( \NexoForge\Content\MediaUploader::is_same_site( 'https://' . $host . './wp-login.php' ) );
		$this->assertSame( array(), $fetched );
	}

	public function test_upload_media_still_downloads_external_urls_with_a_look_alike_host(): void {
		$this->fake_http( (string) base64_decode( self::PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$result = $this->tool_ok( 'nexoforge-upload-media', array( 'url' => 'https://' . $host . '.evil.example.org/hero.png' ) );

		$this->assertSame( array( 'id', 'url' ), array_keys( $result ) );
	}

	/** @return array<string,list<string>> Attribute leaf names that hold URLs, from the site's Divi schema. */
	private function schema_url_leaves(): array {
		$class = '\ET\Builder\Packages\ModuleLibrary\ModuleRegistration';
		$found = array( 'upload' => array(), 'text' => array() );
		$walk  = static function ( $node, string $module ) use ( &$walk, &$found ): void {
			if ( ! is_array( $node ) ) {
				return;
			}
			if ( isset( $node['component']['name'] ) && 'field' === ( $node['component']['type'] ?? '' ) ) {
				$leaf = $node['subName'] ?? ( isset( $node['attrName'] ) ? (string) preg_replace( '/^.*\./', '', $node['attrName'] ) : '' );
				if ( 'divi/upload' === $node['component']['name'] && '' !== $leaf ) {
					$found['upload'][ $leaf ][] = $module;
				} elseif ( 'divi/text' === $node['component']['name'] && '' !== $leaf && preg_match( '/url|href|src|uri/i', $leaf ) ) {
					$found['text'][ $leaf ][] = $module;
				}
			}
			foreach ( $node as $child ) {
				$walk( $child, $module );
			}
		};
		foreach ( $class::get_all_core_modules_metadata() as $meta ) {
			$walk( $meta['attributes'] ?? array(), (string) ( $meta['name'] ?? '' ) );
		}
		return $found;
	}

	/** @group divi */
	public function test_every_url_attribute_of_the_divi_schema_is_detected_as_a_url_key(): void {
		$found = $this->schema_url_leaves();
		$this->assertNotEmpty( $found['upload'] );
		$this->assertNotEmpty( $found['text'] );
		// "innerContent" is the audio file of divi/audio but the text of every other module: it falls under the generic deny-list.
		unset( $found['upload']['innerContent'] );
		// Group options that metadata does not enumerate (Divi's link and background groups).
		$keys = array_merge( array_keys( $found['upload'] ), array_keys( $found['text'] ), array( 'url', 'linkUrl', 'mp4', 'webm', 'srcset', 'backgroundImage', 'imageUrl' ) );
		foreach ( array_unique( $keys ) as $key ) {
			$this->assertTrue( \NexoForge\Content\TreeSerializer::is_url_key( $key ), $key );
		}
	}

	public function test_url_keys_neutralise_every_protocol_outside_the_wordpress_allow_list(): void {
		foreach ( array( 'srcset', 'mp4', 'webm', 'backgroundImage', 'imageUrl', 'facebookUrl', 'redirectUrl', 'src' ) as $key ) {
			foreach ( array( 'file:///etc/passwd', 'blob:https://x/1', 'filesystem:https://x/t', 'view-source:https://x', 'ftp-ish:abc', 'javascript:alert(1)', "jav\tascript&colon;alert(1)" ) as $value ) {
				$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) ), false );
				$this->assertDoesNotMatchRegularExpression( '/^\s*(file|blob|filesystem|view-source|ftp-ish|javascript)\s*:|script\s*(:|&)/i', $out[0]['attrs'][ $key ], "$key $value" );
			}
		}
	}

	public function test_zero_padded_and_semicolon_less_numeric_references_cannot_hide_a_scheme(): void {
		$values = array( 'javascript&#0000000000058;alert(1)', "java&#0000000009;script:alert(1)", 'javascript&#58alert(1)', 'javascript&#x3aalert(1)', 'javascript&#X00003A;alert(1)', 'jav&#x0000000000061;script:alert(1)' );
		foreach ( array( 'linkUrl', 'srcset', 'title' ) as $key ) {
			foreach ( $values as $value ) {
				$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) ), false )[0]['attrs'][ $key ];
				// What a browser would see: numeric references decoded (with or without ";"), tabs dropped.
				$seen = preg_replace( '/[\t\r\n\0]/', '', preg_replace_callback( '/&#(?:x0*([0-9a-f]+)|0*([0-9]+));?/i', static fn( $m ) => chr( '' !== $m[1] ? hexdec( $m[1] ) : (int) $m[2] ), $out ) );
				$this->assertDoesNotMatchRegularExpression( '/^\s*javascript:/i', (string) $seen, "$key $value" );
			}
		}
	}

	public function test_stacked_schemes_beyond_the_round_limit_are_cleared_not_left_live(): void {
		$stacked = str_repeat( 'javascript:', 11 ) . 'alert(1)';
		foreach ( array( 'linkUrl' => $stacked, 'src' => $stacked, 'srcset' => $stacked . ' 1x', 'title' => $stacked ) as $key => $value ) {
			$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) ), false );
			$this->assertStringNotContainsStringIgnoringCase( 'javascript:', $out[0]['attrs'][ $key ], $key );
		}
	}

	public function test_url_keys_keep_allowed_relative_anchor_and_query_values(): void {
		$values = array( 'https://example.com/a.jpg', 'http://example.com/', 'mailto:a@b.c', 'tel:+34123', '/img/a.jpg', 'img/a.jpg', '#top', '?page=2', '../a.jpg', 'HTTPS://EXAMPLE.COM/x', '/shop?time=10:30', '?t=10:30', '#a:b', 'img/a:b.jpg', '../x?y=1:2' );
		foreach ( array( 'srcset', 'mp4', 'backgroundImage', 'linkUrl' ) as $key ) {
			foreach ( $values as $value ) {
				$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) ), false );
				$this->assertSame( $value, $out[0]['attrs'][ $key ], "$key $value" );
			}
		}
	}

	public function test_srcset_candidates_are_checked_one_by_one(): void {
		$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( 'srcset' => 'https://a.test/a.jpg 1x, javascript:alert(1) 2x, /b.jpg 3x' ) ) ), false );

		$this->assertStringContainsString( 'https://a.test/a.jpg 1x', $out[0]['attrs']['srcset'] );
		$this->assertStringContainsString( '/b.jpg 3x', $out[0]['attrs']['srcset'] );
		$this->assertStringNotContainsString( 'javascript', $out[0]['attrs']['srcset'] );
	}

	public function test_other_keys_deny_file_blob_filesystem_and_view_source_but_keep_text(): void {
		foreach ( array( 'file:///etc/passwd', 'blob:https://x/1', 'filesystem:https://x/t', 'view-source:https://x', "view-\tsource&colon;https://x", 'FILE:///x' ) as $value ) {
			$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( 'whatever' => $value ) ) ), false );
			$this->assertDoesNotMatchRegularExpression( '/^\s*(file|blob|filesystem|view-?\s*source)\s*(:|&)/i', $out[0]['attrs']['whatever'], $value );
		}
		$texts = array( 'Oferta:50%', 'Nota: importante', 'File: informe.pdf', 'Blob: 5', 'Filesystem: ext4', 'View-source: nunca' );
		foreach ( array( 'whatever', 'title', 'content' ) as $key ) {
			$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => $texts ) ) ), false );
			$this->assertSame( $texts, $out[0]['attrs'][ $key ], $key );
		}
	}

	public function test_other_keys_neutralise_padded_and_whitespace_separated_dangerous_schemes(): void {
		$values = array(
			'java' . str_repeat( "\t", 300 ) . 'script:alert(1)',
			'java' . str_repeat( "\n", 500 ) . 'script:alert(1)',
			'java' . str_repeat( "\0", 400 ) . 'script:alert(1)',
			'java' . str_repeat( "\t\r\n \0", 100 ) . 'script&colon;alert(1)',
			'j' . str_repeat( '&#9;', 150 ) . 'avascript:alert(1)',
			"javascript:\talert(1)",
			"javascript:\nalert(1)",
			"javascript:\0alert(1)",
			"  javascript:\talert(1)",
			"file:\t///etc/passwd",
		);
		foreach ( array( 'whatever', 'title' ) as $key ) {
			foreach ( $values as $value ) {
				$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) ), false );
				$plain = preg_replace( '/[\t\r\n\0 ]|&#9;/', '', str_ireplace( '&colon;', ':', $out[0]['attrs'][ $key ] ) );
				$this->assertDoesNotMatchRegularExpression( '/^(javascript|file):/i', (string) $plain, $key . ' ' . substr( $value, 0, 30 ) );
			}
		}
	}

	public function test_scheme_scan_is_linear_for_a_megabyte_of_entities(): void {
		$value = str_repeat( '&#9;', 262144 ) . 'javascript:alert(1)'; // ~1 MB.
		foreach ( array( 'whatever', 'linkUrl' ) as $key ) {
			$start = microtime( true );
			$out   = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) ), false );
			$time  = microtime( true ) - $start;

			$this->assertLessThan( 10.0, $time, $key ); // Generous for slow CI runners; the quadratic scan never finished in 300 s.
			$this->assertStringNotContainsString( 'javascript', $out[0]['attrs'][ $key ], $key );
		}
	}

	public function test_a_megabyte_of_plain_text_without_colons_is_returned_identical_and_fast(): void {
		$value = str_repeat( 'Texto normal sin dos puntos. ', 36000 ); // ~1 MB.
		$tabs  = str_repeat( 'a&#9;', 200000 ) . 'fin'; // Looks like a scheme but never reaches a colon.
		foreach ( array( 'whatever', 'linkUrl' ) as $key ) {
			foreach ( array( $value, $tabs ) as $text ) {
				$start = microtime( true );
				$out   = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => $text ) ) ), false );
				$time  = microtime( true ) - $start;

				$this->assertLessThan( 10.0, $time, $key ); // Generous for slow CI runners; the quadratic scan never finished in 300 s.
				$this->assertSame( $text, $out[0]['attrs'][ $key ], $key );
			}
		}
	}

	/** @return array<int,array<string,mixed>> */
	private function button_tree( string $url ): array {
		return array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array(
			array( 'name' => 'divi/button', 'attrs' => array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'text' => 'Go', 'linkUrl' => $url ) ) ) ) ) ),
		) ) ) ) ) ) );
	}

	private function saved_link( string $url ): string {
		$id   = $this->create( array( 'tree' => $this->button_tree( $url ) ) )['id'];
		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'];
		return $tree[0]['children'][0]['children'][0]['children'][0]['attrs']['button']['innerContent']['desktop']['value']['linkUrl'];
	}

	/** @return list<array<string,string>> */
	private static function unsafe_values(): array {
		return array(
			array( 'linkUrl', 'javascript:alert(1)' ),
			array( 'linkUrl', "java\tscript:alert(1)" ),
			array( 'linkUrl', 'javascript&#58;alert(1)' ),
			array( 'linkUrl', 'jav&#x09;ascript&colon;alert(1)' ),
			array( 'linkUrl', 'javascript&#0000000000058;alert(1)' ),
			array( 'linkUrl', 'javascript&#58alert(1)' ),
			array( 'linkUrl', str_repeat( 'javascript:', 11 ) . 'alert(1)' ),
			array( 'linkUrl', 'data:text/html;base64,PHNjcmlwdD4=' ),
			array( 'linkUrl', 'data:algo' ),
			array( 'linkUrl', 'file:///etc/passwd' ),
			array( 'srcset', 'https://a.test/a.jpg 1x, java&#9;script:alert(1) 2x' ),
			array( 'title', "java\tscript:alert(1)" ),
			array( 'title', 'jav&#x09;ascript&colon;alert(1)' ),
			array( 'title', 'vbscript:x' ),
			array( 'title', 'data:text/html,hola' ),
			array( 'title', 'file:///etc/passwd' ),
		);
	}

	/** @param array<string,mixed> $attrs */
	private function text_tree_with( array $attrs ): array {
		return array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array(
			array( 'name' => 'divi/text', 'attrs' => $attrs ),
		) ) ) ) ) ) );
	}

	/** S11.1: the detection API reports path and scheme, never the value; kses markup stays silent. */
	public function test_unsafe_urls_reports_path_and_scheme_without_the_value(): void {
		$tree = array( array( 'name' => 'divi/section', 'attrs' => array( 'a' => array( 'b' => array( 'ok', "java\tscript:SECRETVALUE" ) ), 'c' => '<script>x()</script><p>hi</p>' ), 'children' => array(
			array( 'name' => 'divi/button', 'attrs' => array( 'linkUrl' => 'https://ok.test', 'srcset' => 'data:text/html,SECRETVALUE 1x' ) ),
		) ) );

		$found = \NexoForge\Content\TreeSerializer::unsafe_urls( $tree );

		$this->assertSame(
			array(
				array( 'path' => 'tree[0].attrs.a.b.1', 'scheme' => 'javascript' ),
				array( 'path' => 'tree[0].children[0].attrs.srcset', 'scheme' => 'data' ),
			),
			$found
		);
		$this->assertStringNotContainsString( 'SECRETVALUE', (string) wp_json_encode( $found ) );
	}

	/** Filter and rejection share one detection: unsafe_urls() flags a value exactly when sanitize() changes it. */
	public function test_unsafe_urls_and_sanitize_agree_on_every_value(): void {
		$values = array_merge(
			array_column( self::unsafe_values(), 1 ),
			array( 'https://a.test', '/x?y=1:2', 'mailto:a@b.c', 'Nota: importante', 'data:algo', 'Data:2024', 'data: algo', 'data:texto sin coma', 'Oferta:50%', '#a:b' )
		);
		foreach ( array( 'linkUrl', 'srcset', 'backgroundImage', 'title', 'content', 'whatever' ) as $key ) {
			foreach ( $values as $value ) {
				$tree    = array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) );
				$changed = \NexoForge\Content\TreeSerializer::sanitize( $tree, false )[0]['attrs'][ $key ] !== $value;
				$this->assertSame( $changed, array() !== \NexoForge\Content\TreeSerializer::unsafe_urls( $tree ), "$key $value" );
			}
		}
	}

	/** S11.2 */
	public function test_text_starting_with_data_is_untouched_and_real_data_urls_are_dangerous_under_other_keys(): void {
		$texts = array( 'data:algo', 'Data:2024', 'data: algo', 'data:texto sin coma', 'DATA:', 'data:a,b', 'data:text/html texto, con coma', 'data: algo, más texto', 'data:text/html', 'data:text/html ;a=1' );
		foreach ( array( 'whatever', 'title', 'content' ) as $key ) {
			foreach ( $texts as $text ) {
				$tree = array( array( 'name' => 'divi/text', 'attrs' => array( $key => $text ) ) );
				$this->assertSame( $text, \NexoForge\Content\TreeSerializer::sanitize( $tree, false )[0]['attrs'][ $key ], "$key $text" );
				$this->assertSame( array(), \NexoForge\Content\TreeSerializer::unsafe_urls( $tree ), "$key $text" );
			}
		}
		$urls = array(
			'data:text/html,hola',
			'data:text/html;charset=utf-8,hola',
			'data:image/svg+xml;base64,PHN2Zz4=',
			'data:,hola',
			'data:;base64,AAAA',
			"da\tta:text/html,x",
			'data&colon;text/html,x',
			'data&#58;text/html,x',
			"data:\ttext/html,x",
			'data:text/ht&#109;l,x',
			'data:text' . str_repeat( "\t", 400 ) . '/html,x',
			'DATA:TEXT/HTML,x',
			'javascript:data:algo',
			'data:text/html ,<p>x',
			'data: text/html;base64 ,x',
			'data:text/html;a=1&b=2,x',
			'data:text/html;a=1&amp;b=2,x',
			'data:text/html;a=b c d,x',
			'data: ,x',
			'data:text/html&#44;x',
			"data:text/html;a=\t1\n,x",
		);
		foreach ( array( 'whatever', 'title' ) as $key ) {
			foreach ( $urls as $url ) {
				$tree = array( array( 'name' => 'divi/text', 'attrs' => array( $key => $url ) ) );
				$this->assertNotSame( $url, \NexoForge\Content\TreeSerializer::sanitize( $tree, false )[0]['attrs'][ $key ], "$key $url" );
				$this->assertCount( 1, \NexoForge\Content\TreeSerializer::unsafe_urls( $tree ), "$key $url" );
			}
		}
	}

	/** S13.1: whitespace between "data:" and the media type: only dangerous media types make it a data URL. */
	public function test_prose_with_whitespace_after_data_is_untouched_but_dangerous_media_types_are_refused(): void {
		$texts = array(
			'Data: input/output, summary',
			'Data: n/a; pending, TBD',
			'Data: si/no, gracias',
			'Data: 2024/2025, resumen',
			'data:&#32;input/output, summary',
			'data:&nbsp;input/output, summary',
			"data:\tinput/output, summary",
			'data: textual/plain, x',
		);
		// With whitespace, any real media type (IANA top-level type) still counts: classic script
		// loading runs data URLs of almost any type, so no "dangerous types" list is complete.
		$urls  = array(
			'data: text/plain, hola',
			"data:\n text/plain;charset=x, y",
			'data: application/json, x',
			'data: image/png;base64,x',
			'data: application/xmlish, x',
			'data: text/xml2, x',
			'data: application/x-javascript,alert(1)',
			'data: text/jscript,x',
			'data: text/livescript,x',
			'data: application/x-ecmascript,x',
			'data: Font/woff2,x',
			'data: unregistered/foo+xml,<x/>',
			'data: x-custom/thing,alert(1)',
			'data: text/html ,<p>x',
			"data:\ttext/html,x",
			'data: image/svg+xml;base64,x',
			'data: application/atom+xml,x',
			'data: TEXT/HTML,x',
			'data: application/xhtml+xml,x',
			'data: text/xml,x',
			'data: application/xml,x',
			'data: text/javascript,x',
			'data: application/javascript,x',
			'data: text/ecmascript,x',
			'data: application/ecmascript,x',
			'data:&#32;text/html,x',
			'data:&#9;text/html,x',
			'data:&Tab;text/html,x',
			"data:\n\n  text/html;charset=utf-8,x",
			'data: ,x',
			'data:text/plain,x',
			'data:,x',
			'data:;base64,x',
		);
		foreach ( array( 'whatever', 'title' ) as $key ) {
			foreach ( $texts as $text ) {
				$tree = array( array( 'name' => 'divi/text', 'attrs' => array( $key => $text ) ) );
				$this->assertSame( $text, \NexoForge\Content\TreeSerializer::sanitize( $tree, false )[0]['attrs'][ $key ], "$key $text" );
				$this->assertSame( array(), \NexoForge\Content\TreeSerializer::unsafe_urls( $tree ), "$key $text" );
			}
			foreach ( $urls as $url ) {
				$tree = array( array( 'name' => 'divi/text', 'attrs' => array( $key => $url ) ) );
				$this->assertCount( 1, \NexoForge\Content\TreeSerializer::unsafe_urls( $tree ), "$key $url" );
				$this->assertNotSame( $url, \NexoForge\Content\TreeSerializer::sanitize( $tree, false )[0]['attrs'][ $key ], "$key $url" );
			}
		}
		foreach ( array( 'linkUrl', 'src' ) as $key ) {
			foreach ( array( 'Data: input/output, summary', 'data: text/plain, hola' ) as $value ) {
				$tree = array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) );
				$this->assertCount( 1, \NexoForge\Content\TreeSerializer::unsafe_urls( $tree ), "$key $value" );
			}
		}
	}

	public function test_data_prefix_with_whitespace_scan_is_linear_for_a_megabyte(): void {
		// value => true when it is prose (kept), false when it is a data URL (refused).
		$values = array(
			'data: ' . str_repeat( 'input/output, ', 70000 )                     => true,
			'data:' . str_repeat( ' ', 1000000 ) . 'text/plain, x'               => false,
			'data:' . str_repeat( '&#32;', 200000 ) . 'text/plain, x'            => false,
			'data: text/plain' . str_repeat( ';a=b', 250000 )                    => true,
			'data: ' . str_repeat( 'a/b ', 250000 )                              => true,
			// A megabyte head terminated by a comma exercises both head regexes.
			'data: input/output' . str_repeat( ';a=b', 250000 ) . ', x'          => true,
			'data: text/plain' . str_repeat( ';a=b', 250000 ) . ', x'            => false,
		);
		foreach ( $values as $value => $prose ) {
			$value = (string) $value;
			$start = microtime( true );
			$out   = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( 'whatever' => $value ) ) ), false );
			$this->assertLessThan( 10.0, microtime( true ) - $start );
			if ( $prose ) {
				$this->assertSame( $value, $out[0]['attrs']['whatever'] );
			} else {
				$this->assertNotSame( $value, $out[0]['attrs']['whatever'] );
			}
		}
	}

	public function test_data_prefix_scan_is_linear_for_a_megabyte(): void {
		foreach ( array( 'data:' . str_repeat( "\t", 1000000 ) . 'algo', 'data:' . str_repeat( 'a', 1000000 ), 'data:text/html' . str_repeat( ';a', 400000 ), 'data:' . str_repeat( ' ', 1000000 ) . 'algo', 'data:' . str_repeat( '&', 1000000 ), 'data:text/html;a=' . str_repeat( '&amp', 250000 ), 'data:' . str_repeat( 'a b ', 250000 ) ) as $value ) {
			$start = microtime( true );
			$out   = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( 'whatever' => $value ) ) ), false );
			$this->assertLessThan( 10.0, microtime( true ) - $start );
			$this->assertSame( $value, $out[0]['attrs']['whatever'] );
		}
	}

	/** Under URL keys data: stays refused (S10.2), also when it looks like text. */
	public function test_data_stays_refused_under_url_keys(): void {
		foreach ( array( 'linkUrl', 'src', 'srcset', 'backgroundImage' ) as $key ) {
			foreach ( array( 'data:algo', 'data:text/html,x', 'Data:2024' ) as $value ) {
				$tree = array( array( 'name' => 'divi/text', 'attrs' => array( $key => $value ) ) );
				$this->assertSame( array( array( 'path' => "tree[0].attrs.$key", 'scheme' => 'data' ) ), \NexoForge\Content\TreeSerializer::unsafe_urls( $tree ), "$key $value" );
			}
		}
	}

	/** S11.1 @group divi */
	public function test_update_refuses_unsafe_values_names_each_one_and_changes_nothing(): void {
		$id    = $this->create()['id'];
		$saved = get_post( $id )->post_content;
		foreach ( self::unsafe_values() as list( $key, $value ) ) {
			$tree  = $this->text_tree_with( array( $key => $value, 'other' => array( $key => array( 'ok', $value ) ) ) );
			$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'Changed', 'tree' => $tree ) );

			$this->assertStringContainsString( "tree[0].children[0].children[0].children[0].attrs.$key: ", $error, "$key $value" );
			$this->assertStringContainsString( 'tree[0].children[0].children[0].children[0].attrs.other.' . $key . '.1: ', $error, "$key $value" );
			$this->assertMatchesRegularExpression( '/attrs\.' . $key . ': [a-z\-]+: is not allowed/', $error, "$key $value" );
			$this->assertStringContainsString( 'Nothing was saved', $error );
			$this->assertStringNotContainsString( 'alert(1)', $error );
			$this->assertStringNotContainsString( 'etc/passwd', $error );
			$this->assertSame( $saved, get_post( $id )->post_content, "$key $value" );
			$this->assertSame( 'Hero', get_the_title( $id ) );
			$this->assertSame( 0, $this->snapshots( $id ), "$key $value" );
		}
	}

	/** S11.1 @group divi */
	public function test_more_than_fifty_unsafe_values_list_fifty_and_count_the_rest(): void {
		$attrs = array();
		for ( $n = 0; $n < 53; $n++ ) {
			$attrs[ 'title' . $n ] = 'javascript:alert(1)';
		}
		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $this->text_tree_with( $attrs ) ) );

		$this->assertStringContainsString( '53 values', $error );
		$this->assertSame( 50, substr_count( $error, ': javascript: is not allowed' ) );
		$this->assertStringContainsString( '…and 3 more', $error );
		$this->assertStringNotContainsString( 'attrs.title50', $error );
	}

	/** S11.1 @group divi */
	public function test_reason_names_the_scheme_and_every_offending_value_is_listed_once(): void {
		$tree  = $this->text_tree_with( array( 'linkUrl' => "java\tscript:alert(1)", 'title' => 'file:///etc/passwd', 'label' => 'Nota: bien' ) );
		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $tree ) );

		$this->assertStringContainsString( '2 values', $error );
		$this->assertStringContainsString( 'attrs.linkUrl: javascript: is not allowed', $error );
		$this->assertStringContainsString( 'attrs.title: file: is not allowed', $error );
		$this->assertStringNotContainsString( 'attrs.label', $error );
	}

	/** S11.1 @group divi */
	public function test_create_refuses_unsafe_values_with_a_validation_error_and_stores_nothing(): void {
		wp_set_current_user( $this->ai_id );
		$this->assertFalse( user_can( $this->ai_id, 'unfiltered_html' ) );
		$count = wp_count_posts( 'page' )->draft;
		foreach ( self::unsafe_values() as list( $key, $value ) ) {
			$result = ( new \NexoForge\Content\Abilities() )->create_content( array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $this->text_tree_with( array( $key => $value ) ) ) );

			$this->assertWPError( $result, "$key $value" );
			$this->assertSame( 'nexoforge_unsafe_url', $result->get_error_code(), "$key $value" );
		}
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );

		$via_tool = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $this->text_tree_with( array( 'linkUrl' => 'javascript:alert(1)' ) ) ) );
		$this->assertStringContainsString( 'javascript: is not allowed', $via_tool );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** S11.1: kses of markup stays silent; safe URLs and text with colons still save. @group divi */
	public function test_markup_is_still_cleaned_silently_and_safe_values_save(): void {
		$tree = $this->text_tree_with( array(
			'content'  => array( 'innerContent' => array( 'desktop' => array( 'value' => '<p onclick="x()">Hola</p><script>alert(1)</script>' ) ) ),
			'linkUrl'  => 'https://example.com/?a=1',
			'subtitle' => 'Nota: 10:30',
		) );
		$id   = $this->create( array( 'tree' => $tree ) )['id'];

		$text = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'][0]['children'][0]['children'][0]['children'][0]['attrs'];
		$this->assertSame( '<p>Hola</p>alert(1)', $text['content']['innerContent']['desktop']['value'] );
		$this->assertSame( 'Nota: 10:30', $text['subtitle'] );
	}

	/** S11.2 through the tools. @group divi */
	public function test_text_starting_with_data_is_saved_unchanged(): void {
		$texts = array( 'data:algo', 'Data:2024', 'data: algo', 'data:texto sin coma' );
		$id    = $this->create()['id'];
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => $this->text_tree_with( array( 'subtitle' => $texts[0], 'extra' => array_slice( $texts, 1 ) ) ) ) );

		$attrs = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'][0]['children'][0]['children'][0]['children'][0]['attrs'];
		$this->assertSame( $texts[0], $attrs['subtitle'] );
		$this->assertSame( array_slice( $texts, 1 ), $attrs['extra'] );
	}

	/** Users with unfiltered_html keep today's behaviour: the protocol filter does not run for them. @group divi */
	public function test_users_with_unfiltered_html_are_not_filtered(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$value  = "java\tscript:alert(1)";
		$result = ( new \NexoForge\Content\Abilities() )->create_content( array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $this->text_tree_with( array( 'linkUrl' => $value, 'subtitle' => 'data:text/html,x' ) ) ) );

		$this->assertIsArray( $result );
		$this->assertStringContainsString( 'data:text/html,x', get_post( $result['id'] )->post_content );
		$this->assertStringContainsString( 'java\\tscript:alert(1)', get_post( $result['id'] )->post_content ); // JSON-escaped tab, untouched.

		// Today's validator rule for a plain leading script scheme still applies to everyone.
		$plain = ( new \NexoForge\Content\Abilities() )->create_content( array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $this->text_tree_with( array( 'linkUrl' => 'javascript:alert(1)' ) ) ) );
		$this->assertWPError( $plain );
		$this->assertSame( 'nexoforge_invalid_tree', $plain->get_error_code() );
		$this->assertStringContainsString( 'unsafe URL scheme', $plain->get_error_message() );
	}

	/** @group divi */
	public function test_safe_urls_are_untouched(): void {
		foreach ( array( 'https://example.com', 'https://example.com/a?x=1&y=2', 'mailto:a@b.c', '/contacto', '/contacto?a=1&b=2', '#sección', 'tel:+34123456' ) as $url ) {
			// WordPress's own kses stores "&" inside block comments as "&amp;" (same URL once decoded).
			$this->assertSame( $url, wp_specialchars_decode( $this->saved_link( $url ), ENT_QUOTES ) );
		}
	}

	/** @group divi */
	public function test_plain_text_with_a_colon_is_not_mangled(): void {
		$tree = self::hero( '<p>Nota: 10:30 abrimos</p>' );
		$id   = $this->create( array( 'tree' => $tree ) )['id'];

		$out = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'];

		$this->assertSame( '<p>Nota: 10:30 abrimos</p>', $out[0]['children'][0]['children'][0]['children'][0]['attrs']['content']['innerContent']['desktop']['value'] );
	}

	private function classic_page(): int {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Clásica', 'post_status' => 'publish', 'post_content' => "<p>Texto clásico</p>\n\n<p>Segundo</p>" ) );
		wp_set_current_user( 0 );
		return $id;
	}

	public function test_get_content_of_a_non_divi_page_returns_legacy_html(): void {
		$id = $this->classic_page();

		$result = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) );

		$this->assertFalse( $result['is_divi5'] );
		$this->assertSame( array(), $result['tree'] );
		$this->assertSame( "<p>Texto clásico</p>\n\n<p>Segundo</p>", $result['legacy_html'] );
		$this->assertStringNotContainsString( 'freeform', (string) wp_json_encode( $result ) );
	}

	/** @group divi */
	public function test_clean_divi_pages_have_no_legacy_html_nor_warnings(): void {
		$result = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $this->create()['id'] ) );

		$this->assertArrayNotHasKey( 'legacy_html', $result );
		$this->assertArrayNotHasKey( 'warnings', $result );
	}

	/** @group divi */
	public function test_stray_html_between_divi_blocks_is_exposed_not_dropped(): void {
		$id      = $this->create()['id'];
		$content = get_post( $id )->post_content;
		$content = preg_replace( '#(<!-- wp:divi/section )#', "<p>Nota humana</p>\n$1", $content, 1 );
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $content . "\n<p>Final</p>" ) ) );

		$result = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) );

		$this->assertTrue( $result['is_divi5'] );
		$this->assertStringContainsString( '<p>Nota humana</p>', $result['legacy_html'] );
		$this->assertStringContainsString( '<p>Final</p>', $result['legacy_html'] );
		$this->assertNotEmpty( $result['warnings'] );
		$this->assertStringContainsString( 'update-content', $result['warnings'][0] );
		$this->assertStringNotContainsString( 'freeform', (string) wp_json_encode( $result['tree'] ) );
	}

	public function test_descriptions_say_update_replaces_stray_html(): void {
		$get = wp_get_ability( 'nexoforge/get-content' )->get_description();
		$this->assertStringContainsString( 'legacy_html', $get );
		$this->assertStringContainsString( 'warnings', $get );
		$this->assertStringContainsString( 'text module', wp_get_ability( 'nexoforge/update-content' )->get_description() );
	}

	public function test_plain_text_with_colons_stays_byte_identical_under_any_key(): void {
		$texts = array( 'Email:', 'Precios:', 'Offer:50%', 'Horario: 9:00', 'Data: 5' );
		$tree  = array( array( 'name' => 'divi/text', 'attrs' => array() ) );
		foreach ( array( 'text', 'title', 'label', 'description', 'innerContent' ) as $key ) {
			$tree[0]['attrs'] = array( $key => $texts, 'nested' => array( $key => array( 'value' => $texts[0] ) ) );
			$out              = \NexoForge\Content\TreeSerializer::sanitize( $tree, false );
			$this->assertSame( $tree[0]['attrs'], $out[0]['attrs'], $key );
		}
	}

	public function test_url_keys_are_matched_as_whole_segments(): void {
		foreach ( array( 'url', 'linkUrl', 'href', 'src', 'image_src', 'link-target' ) as $key ) {
			$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( $key => 'javascript:alert(1)' ) ) ), false );
			$this->assertStringNotContainsString( 'javascript:', $out[0]['attrs'][ $key ], $key );
		}
		foreach ( array( "java\tscript:alert(1)", 'javascript&#58;alert(1)', 'vbscript:x', 'data:text/html;base64,PHNjcmlwdD4=' ) as $value ) {
			$out = \NexoForge\Content\TreeSerializer::sanitize( array( array( 'name' => 'divi/text', 'attrs' => array( 'whatever' => $value ) ) ), false );
			$this->assertDoesNotMatchRegularExpression( '/script\s*(:|&)|^data:|&#/i', $out[0]['attrs']['whatever'], $value );
		}
	}

	/** @group divi */
	public function test_update_converts_a_classic_page_and_the_snapshot_restores_it_exactly(): void {
		$id       = $this->classic_page();
		$original = get_post( $id )->post_content;

		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => self::hero( '<h2>Nuevo</h2>' ) ) );

		$this->assertStringNotContainsString( 'Texto clásico', get_post( $id )->post_content );
		$this->assertSame( 'on', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
		$this->assertTrue( $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['is_divi5'] );

		$snapshot = $this->tool_ok( 'nexoforge-list-snapshots', array( 'id' => $id ) )['snapshots'][0]['snapshot_id'];
		$this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $snapshot ) );

		$this->assertSame( $original, get_post( $id )->post_content );
		$this->assertSame( '', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
	}

	public function test_update_description_says_non_divi_content_is_replaced(): void {
		$this->assertStringContainsString( 'replaced, not merged', wp_get_ability( 'nexoforge/update-content' )->get_description() );
	}

	/** @return array<string,mixed> */
	private static function bare_tree(): array {
		$tree = self::hero();
		$tree[0]['children'][0]['children'][0]['children'][0]['attrs'] = array( 'content' => array( 'innerContent' => '<p>x</p>' ) );
		return $tree;
	}

	/** @return array<string,mixed> */
	private static function null_tree(): array {
		$tree = self::hero();
		$tree[0]['children'][0]['children'][0]['children'][1]['attrs']['button']['innerContent']['desktop']['value']['text'] = null;
		return $tree;
	}

	private function snapshots( int $id ): int {
		return count( get_posts( array( 'post_type' => 'nexoforge_snapshot', 'post_parent' => $id, 'post_status' => 'any', 'numberposts' => -1 ) ) );
	}

	/** @group divi */
	public function test_create_rejects_trees_divi_cannot_render_and_creates_nothing(): void {
		$count = wp_count_posts( 'page' )->draft;

		foreach ( array( self::bare_tree(), self::null_tree() ) as $tree ) {
			$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => $tree ) );
			$this->assertMatchesRegularExpression( '/innerContent must be an object|null is not allowed/', $error );
		}
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** @group divi */
	public function test_update_rejects_trees_divi_cannot_render_and_changes_nothing(): void {
		$id    = $this->create()['id'];
		$saved = get_post( $id )->post_content;

		foreach ( array( self::bare_tree(), self::null_tree() ) as $tree ) {
			$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'Changed', 'tree' => $tree ) );
			$this->assertMatchesRegularExpression( '/innerContent must be an object|null is not allowed/', $error );
		}
		$this->assertSame( $saved, get_post( $id )->post_content );
		$this->assertSame( 'Hero', get_the_title( $id ) );
		$this->assertSame( 0, $this->snapshots( $id ) );
	}

	/** @group divi */
	public function test_get_then_update_with_the_same_tree_keeps_our_own_pages_byte_identical(): void {
		$id    = $this->create()['id'];
		$saved = get_post( $id )->post_content;
		$tree  = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'];

		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => $tree ) );

		$this->assertSame( $saved, get_post( $id )->post_content );
	}

	/** @group divi */
	public function test_valid_tree_still_saves_after_the_trial_render(): void {
		$id = $this->create()['id'];
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => self::hero( '<h2>Again</h2>' ) ) );

		$this->assertStringContainsString( 'Again', get_post( $id )->post_content );
		$this->assertSame( 1, $this->snapshots( $id ) );
	}

	/** The guard itself: a render failure the validator cannot foresee still blocks the save. */
	/** @group divi */
	public function test_trial_render_failure_blocks_create_and_update(): void {
		$id    = $this->create()['id'];
		$saved = get_post( $id )->post_content;
		$count = wp_count_posts( 'page' )->draft;

		add_filter(
			'render_block',
			static function ( $content, $block ) {
				if ( str_contains( wp_json_encode( $block['attrs'] ?? array() ), 'BOOM-MARKER' ) ) {
					throw new \RuntimeException( 'boom from render' );
				}
				return $content;
			},
			10,
			2
		);

		$create = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( 'BOOM-MARKER' ) ) );
		$update = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id, 'tree' => self::hero( 'BOOM-MARKER' ) ) );

		$this->assertStringStartsWith( 'The page would not render. Check the module attributes against get-module-schema.', $create );
		$this->assertStringContainsString( 'divi/text', $create );
		$this->assertStringContainsString( 'divi/text', $update );
		$this->assertStringNotContainsString( 'boom from render', $create );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
		$this->assertSame( $saved, get_post( $id )->post_content );
		$this->assertSame( 0, $this->snapshots( $id ) );
		remove_all_filters( 'render_block' );
	}

	/** @group divi */
	public function test_trial_render_error_does_not_leak_server_paths(): void {
		add_filter(
			'render_block',
			static function ( $content, $block ) {
				if ( str_contains( wp_json_encode( $block['attrs'] ?? array() ), 'LEAK-MARKER' ) ) {
					throw new \RuntimeException( 'failed in /var/www/html/secret/path.php on line 3' );
				}
				return $content;
			},
			10,
			2
		);
		$logged = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( 'LEAK-MARKER' ) ) );

		ini_set( 'error_log', (string) $logged ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertStringNotContainsString( '/var/www/html/secret/path.php', $error );
		$this->assertStringNotContainsString( 'secret', $error );
		$this->assertStringContainsString( 'divi/text', $error );
		remove_all_filters( 'render_block' );
	}

	/** @group divi */
	public function test_trial_render_turns_warnings_into_failures_and_restores_the_handler(): void {
		add_filter(
			'render_block',
			static function ( $content, $block ) {
				if ( str_contains( wp_json_encode( $block['attrs'] ?? array() ), 'WARN-MARKER' ) ) {
					trigger_error( 'careful', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
				}
				return $content;
			},
			10,
			2
		);
		$previous = set_error_handler( static fn() => false );
		restore_error_handler();
		$level = ob_get_level();

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( 'WARN-MARKER' ) ) );

		$this->assertStringStartsWith( 'The page would not render. Check the module attributes against get-module-schema.', $error );
		$this->assertStringNotContainsString( 'careful', $error );
		$this->assertSame( $level, ob_get_level() );
		$probe = set_error_handler( static fn() => false );
		restore_error_handler();
		$this->assertSame( $previous, $probe );
		remove_all_filters( 'render_block' );
	}

	/** Counts the blocks the trial render (do_blocks) renders while $call runs. */
	private function renders_during( callable $call ): int {
		$count = 0;
		$probe = static function ( $parsed ) use ( &$count ) {
			++$count;
			return $parsed;
		};
		add_filter( 'render_block_data', $probe, 1 );
		try {
			$call();
		} finally {
			remove_filter( 'render_block_data', $probe, 1 );
		}
		return $count;
	}

	/** S12.2: markup byte-identical to what is stored already renders on the site: no second render. */
	/** @group divi */
	public function test_update_with_markup_identical_to_the_stored_content_skips_the_trial_render(): void {
		$created = $this->create();
		$id      = $created['id'];
		$saved   = get_post( $id )->post_content;
		$tree    = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'];

		$result = array();
		$renders = $this->renders_during(
			function () use ( $id, $tree, &$result ): void {
				$result = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'title' => 'Renamed', 'tree' => $tree ) );
			}
		);

		$this->assertSame( 0, $renders );
		$this->assertSame( array( 'id' => $id, 'status' => 'draft', 'link' => get_permalink( $id ) ), $result );
		$this->assertSame( $saved, get_post( $id )->post_content );
		$this->assertSame( 'Renamed', get_the_title( $id ) );
		$this->assertSame( 1, $this->snapshots( $id ) );
		$this->assertSame( 'on', get_post_meta( $id, '_et_pb_use_divi_5', true ) );
	}

	/** @group divi */
	public function test_update_with_different_markup_still_renders_before_saving(): void {
		$id = $this->create()['id'];

		$renders = $this->renders_during(
			function () use ( $id ): void {
				$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => self::hero( '<h2>Changed</h2>' ) ) );
			}
		);

		$this->assertGreaterThan( 0, $renders );
		$this->assertStringContainsString( 'Changed', get_post( $id )->post_content );
	}

	/** @group divi */
	public function test_create_always_renders_even_when_the_same_markup_is_stored_elsewhere(): void {
		$this->create();

		$renders = $this->renders_during( fn() => $this->create() );

		$this->assertGreaterThan( 0, $renders );
	}

	/** The shortcut is not a validation bypass: an invalid tree is refused whether or not it matches anything stored. */
	/** @group divi */
	public function test_identical_markup_shortcut_does_not_skip_validation(): void {
		$id    = $this->create()['id'];
		$saved = get_post( $id )->post_content;
		$tree  = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'];
		$tree[0]['children'][] = array( 'name' => 'divi/not-a-module' );

		$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $id, 'tree' => $tree ) );

		$this->assertStringContainsString( 'unknown module divi/not-a-module', $error );
		$this->assertSame( $saved, get_post( $id )->post_content );
		$this->assertSame( 0, $this->snapshots( $id ) );
	}
}
