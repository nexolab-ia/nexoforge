<?php

namespace NexoForge\Tests\Integration\Content;

use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

/**
 * S9: validator follow-ups for real sites.
 *  - S9.1 pages saved by Divi's Visual Builder (component references with explicit nulls) round-trip;
 *  - S9.2 third-party PHP warnings in the trial render do not refuse a save;
 *  - S9.3 non-Divi named blocks are reported like other stray HTML.
 */
final class RealSitesTest extends WP_UnitTestCase {

	use McpClient;

	/** @var list<string> */
	private array $temp_files = array();

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
	}

	public function tear_down(): void {
		remove_all_filters( 'render_block' );
		foreach ( $this->temp_files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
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

	// ---------------------------------------------------------------- S9.1

	/**
	 * Real Divi 5 content with a component (global layout) reference, built by Divi itself:
	 * the D4 → D5 converter (the same code the Visual Builder's "convert" REST route runs) writes
	 * `divi/global-layout` with `localAttrs`; Divi's own block serializer then writes it with the
	 * newline layout of a saved page. A component snapshot is the one place where Divi keeps
	 * explicit nulls and empty collections (ModuleUtils::remove_empty_array_attributes).
	 *
	 * @return array{page:int,layout:int,content:string}
	 */
	private function component_page( bool $with_nulls = true ): array {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$layout = (int) wp_insert_post(
			array(
				'post_type'    => 'et_pb_layout',
				'post_status'  => 'publish',
				'post_title'   => 'Global text',
				'post_content' => '<!-- wp:divi/placeholder --><!-- wp:divi/text {"builderVersion":"5.19.1","content":{"innerContent":{"desktop":{"value":"<p>base</p>"}}}} /--><!-- /wp:divi/placeholder -->',
			)
		);
		$d4 = '[et_pb_section fb_built="1" _builder_version="4.27.0"][et_pb_row _builder_version="4.27.0"][et_pb_column type="4_4" _builder_version="4.27.0"]'
			. '[et_pb_text global_module="' . $layout . '" _builder_version="4.27.0" text_text_color="#f00" text_font_size="22px"]<p>x</p>[/et_pb_text]'
			. '[/et_pb_column][/et_pb_row][/et_pb_section]';

		$converted = \ET\Builder\Packages\Conversion\Conversion::maybeConvertContent( $d4, false );
		$blocks    = ( new \WP_Block_Parser() )->parse( $converted );

		$relay = static function ( array $block ) use ( &$relay, $with_nulls ): array {
			if ( 'divi/global-layout' === $block['blockName'] ) {
				$block['attrs']['localAttrOverridePaths'] = array();
				if ( $with_nulls ) {
					$block['attrs']['localAttrs']['module']['meta']['adminLabel']['desktop']['value'] = null;
				}
			}
			$block['innerBlocks']  = array_map( $relay, $block['innerBlocks'] );
			$block['innerContent'] = array();
			if ( array() !== $block['innerBlocks'] ) {
				$block['innerContent'][] = "\n";
				foreach ( $block['innerBlocks'] as $unused ) {
					$block['innerContent'][] = null;
					$block['innerContent'][] = "\n";
				}
			}
			return $block;
		};
		$root = array(
			'blockName'    => 'divi/placeholder',
			'attrs'        => array(),
			'innerBlocks'  => array_map( $relay, array_values( array_filter( $blocks, static fn( $b ) => null !== $b['blockName'] ) ) ),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
		$root['innerContent'] = array( "\n", null, "\n" );
		$content              = \ET\Builder\Migration\Utils\MigrationUtils::serialize_block( $root );

		$page = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'VB page', 'post_status' => 'publish', 'post_content' => wp_slash( $content ) ) );
		update_post_meta( $page, '_et_pb_use_builder', 'on' );
		update_post_meta( $page, '_et_pb_use_divi_5', 'on' );
		wp_set_current_user( 0 );

		return array( 'page' => $page, 'layout' => $layout, 'content' => $content );
	}

	/** @group divi */
	public function test_premise_divi_keeps_nulls_only_inside_component_snapshots(): void {
		$kept = \ET\Builder\Packages\ModuleUtils\ModuleUtils::remove_empty_array_attributes(
			array(
				'localAttrs'             => array( 'a' => array( 'value' => null ), 'b' => array() ),
				'localAttrOverridePaths' => array(),
				'other'                  => array( 'value' => null, 'keep' => 'x' ),
			)
		);

		$this->assertSame(
			array(
				'localAttrs'             => array( 'a' => array( 'value' => null ), 'b' => array() ),
				'localAttrOverridePaths' => array(),
				'other'                  => array( 'keep' => 'x' ),
			),
			$kept
		);
	}

	/** @group divi */
	public function test_fixture_is_real_divi_markup_with_a_null_in_the_component_snapshot(): void {
		$fixture = $this->component_page();

		$this->assertStringContainsString( '<!-- wp:divi/global-layout {"globalModule":"' . $fixture['layout'] . '","blockName":"divi/text","localAttrs":', $fixture['content'] );
		$this->assertStringContainsString( '"adminLabel":{"desktop":{"value":null}}', $fixture['content'] );
		$this->assertSame( $fixture['content'], get_post( $fixture['page'] )->post_content );
	}

	/** @group divi */
	public function test_get_content_keeps_component_references_and_their_nulls(): void {
		$fixture = $this->component_page();

		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $fixture['page'] ) )['tree'];

		$node = $tree[0]['children'][0]['children'][0]['children'][0];
		$this->assertSame( 'divi/global-layout', $node['name'] );
		$this->assertSame( (string) $fixture['layout'], $node['attrs']['globalModule'] );
		$this->assertArrayHasKey( 'value', $node['attrs']['localAttrs']['module']['meta']['adminLabel']['desktop'] );
		$this->assertNull( $node['attrs']['localAttrs']['module']['meta']['adminLabel']['desktop']['value'] );
	}

	/** @group divi */
	public function test_visual_builder_page_round_trips_unchanged(): void {
		$fixture = $this->component_page();
		$id      = $fixture['page'];

		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'];
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => $tree ) );

		$this->assertSame( $fixture['content'], get_post( $id )->post_content );
		$this->assertArrayNotHasKey( 'warnings', $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) ) );
	}

	/** @group divi */
	public function test_page_without_nulls_round_trips_unchanged_too(): void {
		$fixture = $this->component_page( false );
		$id      = $fixture['page'];

		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'];
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => $tree ) );

		$this->assertSame( $fixture['content'], get_post( $id )->post_content );
	}

	/** @group divi */
	public function test_nulls_outside_a_component_snapshot_are_still_rejected(): void {
		$fixture = $this->component_page();
		$tree    = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $fixture['page'] ) )['tree'];
		$tree[0]['children'][0]['children'][0]['children'][0]['attrs']['module']['meta'] = array( 'adminLabel' => array( 'desktop' => array( 'value' => null ) ) );

		$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $fixture['page'], 'tree' => $tree ) );

		$this->assertStringContainsString( 'attrs.module.meta.adminLabel.desktop.value: null is not allowed (omit the key)', $error );
		$this->assertSame( $fixture['content'], get_post( $fixture['page'] )->post_content );
	}

	/** @group divi */
	public function test_a_bare_innerContent_is_still_rejected_inside_a_snapshot(): void {
		$fixture = $this->component_page();
		$tree    = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $fixture['page'] ) )['tree'];
		$tree[0]['children'][0]['children'][0]['children'][0]['attrs']['localAttrs']['content']['innerContent'] = '<p>bare</p>';

		$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $fixture['page'], 'tree' => $tree ) );

		$this->assertStringContainsString( 'innerContent must be an object', $error );
	}

	/** @group divi */
	public function test_a_dangling_stored_layout_reference_round_trips_byte_identical(): void {
		$fixture = $this->component_page();
		wp_delete_post( $fixture['layout'], true );
		$this->assertNull( get_post( $fixture['layout'] ) );

		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $fixture['page'] ) )['tree'];
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $fixture['page'], 'tree' => $tree ) );

		$this->assertSame( $fixture['content'], get_post( $fixture['page'] )->post_content );
	}

	/** @group divi */
	public function test_a_layout_reference_not_in_stored_content_is_still_rejected_on_update(): void {
		$fixture = $this->component_page();
		wp_delete_post( $fixture['layout'], true );
		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $fixture['page'] ) )['tree'];
		$tree[0]['children'][0]['children'][0]['children'][0]['attrs']['globalModule'] = '99999999';

		$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $fixture['page'], 'tree' => $tree ) );

		$this->assertStringContainsString( 'globalModule must be the ID of an existing Divi Library layout you can read', $error );
		$this->assertSame( $fixture['content'], get_post( $fixture['page'] )->post_content );
	}

	/** @group divi */
	public function test_create_content_rejects_a_dangling_layout_reference_even_if_another_page_stores_it(): void {
		$fixture = $this->component_page();
		wp_delete_post( $fixture['layout'], true );
		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $fixture['page'] ) )['tree'];

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Copy', 'status' => 'draft', 'tree' => $tree ) );

		$this->assertStringContainsString( 'globalModule must be the ID of an existing Divi Library layout you can read', $error );
	}

	/** @group divi */
	public function test_a_stored_reference_to_a_layout_the_ai_user_cannot_read_round_trips_but_is_refused_as_new(): void {
		$fixture = $this->component_page();
		// The layout still exists, but now belongs to another user's private library: the AI user cannot read it.
		wp_update_post( array( 'ID' => $fixture['layout'], 'post_status' => 'private', 'post_author' => self::factory()->user->create( array( 'role' => 'administrator' ) ) ) );
		$this->assertSame( 'private', get_post( $fixture['layout'] )->post_status );

		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $fixture['page'] ) )['tree'];
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $fixture['page'], 'tree' => $tree ) );
		$this->assertSame( $fixture['content'], get_post( $fixture['page'] )->post_content );

		// The same id is a new reference on a page that does not store it: refused, on create and on update.
		$msg   = 'globalModule must be the ID of an existing Divi Library layout you can read';
		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Copy', 'status' => 'draft', 'tree' => $tree ) );
		$this->assertStringContainsString( $msg, $error );

		$other = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => wp_slash( '<!-- wp:divi/placeholder --><!-- /wp:divi/placeholder -->' ) ) );
		update_post_meta( $other, '_et_pb_use_builder', 'on' );
		update_post_meta( $other, '_et_pb_use_divi_5', 'on' );
		$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $other, 'tree' => $tree ) );
		$this->assertStringContainsString( $msg, $error );
		$this->assertStringNotContainsString( 'globalModule', get_post( $other )->post_content );
	}

	// ---------------------------------------------------------------- S9.2

	/** Registers a render_block hook defined in a file outside the plugin and Divi directories. */
	private function third_party_hook( string $marker, string $call ): string {
		$base = (string) tempnam( sys_get_temp_dir(), 'nxf-third-party-' );
		$file = $base . '.php';
		// tempnam() creates the extensionless file too: both go away in tear_down().
		$this->temp_files[] = $base;
		$code = "<?php\nadd_filter( 'render_block', static function ( \$content, \$block ) {\n"
			. "\tif ( str_contains( wp_json_encode( \$block['attrs'] ?? array() ), '" . $marker . "' ) ) {\n\t\t" . $call . "\n\t}\n\treturn \$content;\n}, 10, 2 );\n";
		file_put_contents( $file, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->temp_files[] = $file;
		require $file;
		return $file;
	}

	private function quiet_log(): string {
		return (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
	}

	/** @return array<string,array{0:int}> */
	public static function third_party_severities(): array {
		return array(
			'user warning'    => array( E_USER_WARNING ),
			'user notice'     => array( E_USER_NOTICE ),
			'user deprecated' => array( E_USER_DEPRECATED ),
		);
	}

	/**
	 * @dataProvider third_party_severities
	 * @group divi
	 */
	public function test_third_party_php_diagnostics_do_not_refuse_the_save_and_are_returned(int $severity): void {
		$marker = 'TP-' . $severity;
		$this->third_party_hook( $marker, "trigger_error( 'secret-detail from other plugin', {$severity} );" );
		$logged = $this->quiet_log();

		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Third', 'status' => 'draft', 'tree' => self::hero( $marker ) ) );
		$update  = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $created['id'], 'tree' => self::hero( $marker . ' again' ) ) );

		ini_set( 'error_log', $logged ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertStringContainsString( $marker, get_post( $created['id'] )->post_content );
		foreach ( array( $created, $update ) as $result ) {
			$this->assertNotEmpty( $result['warnings'] );
			$this->assertStringContainsString( 'outside Divi and NexoForge', $result['warnings'][0] );
			$this->assertStringNotContainsString( 'secret-detail', wp_json_encode( $result ) );
			// Unescaped slashes: wp_json_encode() would write "\/tmp" and make this check vacuous.
			$this->assertStringNotContainsString( sys_get_temp_dir(), wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
			$this->assertStringNotContainsString( ABSPATH, wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
		}
	}

	/** @group divi */
	public function test_third_party_diagnostics_are_logged_without_page_content(): void {
		$this->third_party_hook( 'LOGME', "trigger_error( 'careful', E_USER_WARNING );" );
		$log = tempnam( sys_get_temp_dir(), 'nxf-log-' );
		$this->temp_files[] = $log;
		$previous           = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( '<p>PAGE-BODY-LOGME</p>' ) ) );

		ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$logged = (string) file_get_contents( $log );
		$this->assertStringContainsString( 'NexoForge trial render', $logged );
		$this->assertStringContainsString( 'careful', $logged );
		$this->assertStringNotContainsString( 'PAGE-BODY', $logged );
	}

	/** S12.2: an update that skips the render (identical markup) must not repeat the previous call's warnings. */
	/** @group divi */
	public function test_identical_markup_update_does_not_return_stale_warnings(): void {
		$this->third_party_hook( 'STALE', "trigger_error( 'other plugin', E_USER_WARNING );" );
		$logged  = $this->quiet_log();
		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Stale', 'status' => 'draft', 'tree' => self::hero( 'STALE' ) ) );

		$changed = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $created['id'], 'tree' => self::hero( 'STALE two' ) ) );
		$same    = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $created['id'], 'tree' => $this->tool_ok( 'nexoforge-get-content', array( 'id' => $created['id'] ) )['tree'] ) );
		ini_set( 'error_log', $logged ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$this->assertNotEmpty( $created['warnings'] );
		$this->assertNotEmpty( $changed['warnings'] );
		$this->assertArrayNotHasKey( 'warnings', $same );
	}

	/** @group divi */
	public function test_a_clean_render_has_no_warnings_key(): void {
		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Clean', 'status' => 'draft', 'tree' => self::hero() ) );

		$this->assertArrayNotHasKey( 'warnings', $created );
	}

	/** @group divi */
	public function test_third_party_exceptions_still_refuse_the_save(): void {
		$this->third_party_hook( 'TP-THROW', "throw new \\RuntimeException( 'third party boom' );" );
		$logged = $this->quiet_log();
		$count  = wp_count_posts( 'page' )->draft;

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( 'TP-THROW' ) ) );

		ini_set( 'error_log', $logged ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertStringStartsWith( 'The page would not render.', $error );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** @group divi */
	public function test_warnings_from_a_file_inside_the_plugin_still_refuse_the_save(): void {
		// This test file lives inside the plugin directory.
		add_filter(
			'render_block',
			static function ( $content, $block ) {
				if ( str_contains( wp_json_encode( $block['attrs'] ?? array() ), 'FIRST-PARTY' ) ) {
					trigger_error( 'first party', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
				}
				return $content;
			},
			10,
			2
		);
		$logged = $this->quiet_log();
		$count  = wp_count_posts( 'page' )->draft;

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( 'FIRST-PARTY' ) ) );

		ini_set( 'error_log', $logged ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertStringStartsWith( 'The page would not render.', $error );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** @group divi */
	public function test_first_party_means_the_divi_theme_and_this_plugin(): void {
		$this->assertTrue( \NexoForge\Content\TrialRender::is_first_party( NEXOFORGE_DIR . '/src/Content/Abilities.php' ) );
		$this->assertTrue( \NexoForge\Content\TrialRender::is_first_party( wp_get_theme( 'Divi' )->get_stylesheet_directory() . '/functions.php' ) );
		$this->assertFalse( \NexoForge\Content\TrialRender::is_first_party( WP_PLUGIN_DIR . '/other-plugin/other.php' ) );
		$this->assertFalse( \NexoForge\Content\TrialRender::is_first_party( ABSPATH . 'wp-includes/functions.php' ) );
		$this->assertFalse( \NexoForge\Content\TrialRender::is_first_party( NEXOFORGE_DIR . '-evil/x.php' ) );
	}

	// ---------------------------------------------------------------- S9.2 attribution, noise

	private const CORE_WARNING = "wp_sprintf( '%s', array( 'a' => array() ) );";

	/** @group divi */
	public function test_a_core_diagnostic_raised_on_behalf_of_plugin_code_still_refuses_the_save(): void {
		// This test file lives inside the plugin directory: the nearest non-core frame is first-party.
		add_filter(
			'render_block',
			static function ( $content, $block ) {
				if ( str_contains( wp_json_encode( $block['attrs'] ?? array() ), 'CORE-FIRST' ) ) {
					wp_sprintf( '%s', array( 'a' => array() ) ); // Core raises "Array to string conversion".
				}
				return $content;
			},
			10,
			2
		);
		$logged = $this->quiet_log();
		$count  = wp_count_posts( 'page' )->draft;

		$error = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( 'CORE-FIRST' ) ) );

		ini_set( 'error_log', $logged ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertStringStartsWith( 'The page would not render.', $error );
		$this->assertSame( $count, wp_count_posts( 'page' )->draft );
	}

	/** @group divi */
	public function test_a_core_diagnostic_raised_on_behalf_of_third_party_code_passes_with_a_warning(): void {
		$this->third_party_hook( 'CORE-THIRD', self::CORE_WARNING );
		$logged = $this->quiet_log();

		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( 'CORE-THIRD' ) ) );

		ini_set( 'error_log', $logged ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertCount( 1, $created['warnings'] );
		$this->assertStringContainsString( 'outside Divi and NexoForge (WordPress)', $created['warnings'][0] );
	}

	/** @group divi */
	public function test_the_same_diagnostic_is_logged_and_reported_once_per_render(): void {
		$this->third_party_hook( 'REPEAT', "for ( \$i = 0; \$i < 5; \$i++ ) { trigger_error( 'again', E_USER_WARNING ); }" );
		$log                = (string) tempnam( sys_get_temp_dir(), 'nxf-log-' );
		$this->temp_files[] = $log;
		$previous           = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => self::hero( 'REPEAT' ) ) );

		ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertCount( 1, $created['warnings'] );
		$this->assertSame( 1, substr_count( (string) file_get_contents( $log ), 'NexoForge trial render' ) );
	}

	/** @group divi */
	public function test_logged_lines_are_capped_per_render_with_a_final_suppressed_line(): void {
		$this->third_party_hook(
			'CAP',
			"trigger_error( 'a', E_USER_WARNING ); trigger_error( 'b', E_USER_NOTICE ); trigger_error( 'c', E_USER_DEPRECATED );"
		);
		$log                = (string) tempnam( sys_get_temp_dir(), 'nxf-log-' );
		$this->temp_files[] = $log;
		$previous           = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$trial  = new \NexoForge\Content\TrialRender( 2 );
		$result = $trial->run( \NexoForge\Content\TreeSerializer::serialize( self::hero( 'CAP' ), ( new \NexoForge\Divi\Gateway() )->version() ) );

		ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ) ) );
		$this->assertTrue( $result );
		$this->assertCount( 3, $trial->warnings() );
		$this->assertCount( 3, $lines );
		$this->assertStringContainsString( 'PHP warning ignored', $lines[0] );
		$this->assertStringContainsString( 'PHP notice ignored', $lines[1] );
		$this->assertStringEndsWith( 'NexoForge trial render: … 1 more suppressed', $lines[2] );
	}

	// ---------------------------------------------------------------- S9.1 builderVersion

	private function versioned_page(): array {
		$tree    = array( array( 'name' => 'divi/section', 'attrs' => array( 'builderVersion' => '4.27.0' ), 'children' => array( array( 'name' => 'divi/row' ) ) ) );
		$content = \NexoForge\Content\TreeSerializer::serialize( $tree, ( new \NexoForge\Divi\Gateway() )->version(), array( '4.27.0' ) );
		$id      = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => wp_slash( $content ) ) );
		update_post_meta( $id, '_et_pb_use_divi_5', 'on' );
		return array( 'id' => $id, 'content' => $content );
	}

	/** @group divi */
	public function test_a_page_with_an_older_builder_version_round_trips_byte_identical(): void {
		$page = $this->versioned_page();
		$this->assertStringContainsString( '"builderVersion":"4.27.0"', $page['content'] );

		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $page['id'] ) )['tree'];
		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $page['id'], 'tree' => $tree ) );

		$this->assertSame( '4.27.0', $tree[0]['attrs']['builderVersion'] );
		$this->assertSame( $page['content'], get_post( $page['id'] )->post_content );
	}

	/** @group divi */
	public function test_a_client_cannot_introduce_a_builder_version_the_page_does_not_have(): void {
		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Plain', 'status' => 'draft', 'tree' => self::hero() ) );
		$tree    = self::hero();
		$tree[0]['attrs']['builderVersion']                                = '4.27.0';
		$tree[0]['children'][0]['attrs']['builderVersion']                 = '1.0-evil';

		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $created['id'], 'tree' => $tree ) );

		$content = get_post( $created['id'] )->post_content;
		$this->assertStringNotContainsString( '4.27.0', $content );
		$this->assertStringNotContainsString( 'evil', $content );
		$this->assertStringContainsString( '"builderVersion":"' . ( new \NexoForge\Divi\Gateway() )->version() . '"', $content );
	}

	/** @group divi */
	public function test_a_new_node_can_reuse_a_version_the_page_already_stores_but_nothing_else(): void {
		$page = $this->versioned_page();
		$tree = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $page['id'] ) )['tree'];
		$tree[0]['children'][] = array( 'name' => 'divi/row', 'attrs' => array( 'builderVersion' => '4.27.0' ) );
		$tree[0]['children'][] = array( 'name' => 'divi/row', 'attrs' => array( 'builderVersion' => '3.0' ) );

		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $page['id'], 'tree' => $tree ) );

		$content = get_post( $page['id'] )->post_content;
		$this->assertSame( 2, substr_count( $content, '4.27.0' ) );
		$this->assertStringNotContainsString( '"3.0"', $content );
	}

	/** @group divi */
	public function test_create_content_ignores_supplied_builder_versions(): void {
		$tree                                  = self::hero();
		$tree[0]['attrs']['builderVersion']    = '4.27.0';

		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'New', 'status' => 'draft', 'tree' => $tree ) );

		$this->assertStringNotContainsString( '4.27.0', get_post( $created['id'] )->post_content );
	}

	// ---------------------------------------------------------------- S9.3

	private function mixed_page(): int {
		$id      = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Mixed', 'status' => 'draft', 'tree' => self::hero() ) )['id'];
		$content = get_post( $id )->post_content;
		$para    = "<!-- wp:paragraph -->\n<p>Hola</p>\n<!-- /wp:paragraph -->";
		$group   = "<!-- wp:group {\"className\":\"nota\"} -->\n<div class=\"wp-block-group nota\"><!-- wp:heading -->\n<h2>Titulo</h2>\n<!-- /wp:heading --></div>\n<!-- /wp:group -->";
		$content = str_replace( '<!-- wp:divi/section ', $para . "\n<!-- wp:divi/section ", $content );
		$content = str_replace( '<!-- /wp:divi/placeholder -->', $group . "\n<!-- /wp:divi/placeholder -->", $content );
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $content ) ) );
		return $id;
	}

	/** @group divi */
	public function test_non_divi_blocks_are_reported_in_legacy_html_and_kept_out_of_the_tree(): void {
		$id = $this->mixed_page();

		$result = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) );

		$this->assertTrue( $result['is_divi5'] );
		$this->assertStringContainsString( "<!-- wp:paragraph -->\n<p>Hola</p>\n<!-- /wp:paragraph -->", $result['legacy_html'] );
		$this->assertStringContainsString( '<!-- wp:group {"className":"nota"} -->', $result['legacy_html'] );
		$this->assertStringContainsString( '<h2>Titulo</h2>', $result['legacy_html'] );
		$this->assertStringContainsString( '<!-- /wp:group -->', $result['legacy_html'] );
		$this->assertNotEmpty( $result['warnings'] );
		$this->assertStringContainsString( 'update-content', $result['warnings'][0] );
		$this->assertStringContainsString( 'core/paragraph', implode( ' ', $result['warnings'] ) );
		$this->assertStringContainsString( 'core/group', implode( ' ', $result['warnings'] ) );
		$names = wp_list_pluck( $result['tree'], 'name' );
		$this->assertSame( array( 'divi/section' ), $names );
		$this->assertStringNotContainsString( 'core/', wp_json_encode( $result['tree'] ) );
	}

	/** @group divi */
	public function test_update_replaces_the_whole_content_and_the_snapshot_keeps_the_non_divi_blocks(): void {
		$id       = $this->mixed_page();
		$original = get_post( $id )->post_content;
		$tree     = $this->tool_ok( 'nexoforge-get-content', array( 'id' => $id ) )['tree'];

		$this->tool_ok( 'nexoforge-update-content', array( 'id' => $id, 'tree' => $tree ) );

		$this->assertStringNotContainsString( 'wp:paragraph', get_post( $id )->post_content );
		$snapshot = $this->tool_ok( 'nexoforge-list-snapshots', array( 'id' => $id ) )['snapshots'][0]['snapshot_id'];
		$this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $snapshot ) );
		$this->assertSame( $original, get_post( $id )->post_content );
	}

	public function test_update_description_is_explicit_about_non_divi_blocks(): void {
		$update = wp_get_ability( 'nexoforge/update-content' )->get_description();
		$get    = wp_get_ability( 'nexoforge/get-content' )->get_description();

		$this->assertStringContainsString( 'non-Divi blocks', $update );
		$this->assertStringContainsString( 'replaces the whole content', $update );
		$this->assertStringContainsString( 'non-Divi blocks', $get );
	}

	public function test_the_skill_documents_the_s9_behaviour(): void {
		$pitfalls = (string) file_get_contents( NEXOFORGE_DIR . '/skill/pitfalls.md' );
		$workflow = (string) file_get_contents( NEXOFORGE_DIR . '/skill/workflow.md' );

		$this->assertStringContainsString( 'localAttrs', $pitfalls );
		$this->assertStringContainsString( '`warnings`: PHP warnings raised by other plugins', $pitfalls );
		$this->assertStringContainsString( 'core/paragraph', $pitfalls );
		$this->assertStringContainsString( 'Blocks that are not Divi modules', $workflow );
		$this->assertStringContainsString( 'divi/global-layout', $workflow );
	}
}
