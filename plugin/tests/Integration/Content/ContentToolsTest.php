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

	/** @group divi */
	public function test_dangerous_url_protocols_are_neutralised(): void {
		foreach ( array( "java\tscript:alert(1)", 'javascript&#58;alert(1)', "jav&#x09;ascript&colon;alert(1)", 'data:text/html;base64,PHNjcmlwdD4=' ) as $url ) {
			$saved = $this->saved_link( $url );
			$this->assertDoesNotMatchRegularExpression( '/script\s*(:|&)|^data:|&#|&colon;/i', $saved, $url );
			$this->assertStringNotContainsString( ':alert', $saved, $url );
		}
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
}
