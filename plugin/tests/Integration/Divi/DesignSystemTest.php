<?php

namespace NexoForge\Tests\Integration\Divi;

use ET\Builder\Packages\GlobalData\GlobalData;
use ET\Builder\Packages\GlobalData\GlobalPreset;
use NexoForge\Divi\Gateway;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

final class DesignSystemTest extends WP_UnitTestCase {

	use McpClient;

	private const TOOLS = array( 'nexoforge-get-design-system', 'nexoforge-list-modules', 'nexoforge-get-module-schema' );

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
		$this->reset_divi_caches();
	}

	public function tear_down(): void {
		$this->reset_divi_caches();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** Divi caches option reads in statics that survive the per-test DB rollback. */
	private function reset_divi_caches(): void {
		foreach ( array( GlobalData::class => '_cached_data', GlobalPreset::class => '_data' ) as $class => $prop ) {
			$ref = new \ReflectionProperty( $class, $prop );
			$ref->setAccessible( true );
			$ref->setValue( null, GlobalData::class === $class ? array( 'colors' => null, 'variables' => null ) + (array) $ref->getValue() : null );
		}
	}

	/** @return array<string,mixed> */
	private function tool_result( string $tool, array $arguments = array() ): array {
		$call = $this->call_tool( $tool, $arguments );
		$this->assertArrayNotHasKey( 'error', $call, wp_json_encode( $call ) );
		$this->assertNotTrue( $call['result']['isError'] ?? false, wp_json_encode( $call ) );
		return $call['result']['structuredContent'] ?? json_decode( $call['result']['content'][0]['text'], true );
	}

	private function seed_design_system(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		GlobalData::set_global_colors( array(
			'gcid-nf-brand' => array( 'color' => '#ff0000', 'label' => 'Brand red', 'status' => 'active', 'lastUpdated' => '2026-01-01T00:00:00.000Z', 'usedInPosts' => array() ),
		) );
		$this->assertNull( GlobalData::set_global_variables( array(
			'numbers' => array( 'gvid-nf-radius' => array( 'label' => 'Radius', 'value' => '12px', 'order' => 1, 'status' => 'active' ) ),
		) ) );
		GlobalPreset::save_data( array(
			'module' => array(
				'divi/text' => array(
					'default' => 'nf-preset-1',
					'items'   => array(
						'nf-preset-1' => array( 'id' => 'nf-preset-1', 'name' => 'Lead text', 'moduleName' => 'divi/text', 'type' => 'module', 'version' => '5.19.1', 'attrs' => array(), 'styleAttrs' => array() ),
						'nf-preset-2' => array( 'id' => 'nf-preset-2', 'name' => 'Small text', 'moduleName' => 'divi/text', 'type' => 'module', 'version' => '5.19.1', 'attrs' => array(), 'styleAttrs' => array() ),
					),
				),
			),
		) );
		wp_set_current_user( 0 );
	}

	/** @group divi */
	public function test_tools_are_listed_for_the_connector_key(): void {
		$headers = $this->bearer( ( new \NexoForge\Mcp\ConnectorKey() )->generate() );
		$init    = $this->initialize( $headers );
		$headers['Mcp-Session-Id'] = $init->get_headers()['Mcp-Session-Id'] ?? '';

		$list = $this->payload( $this->rpc( 'tools/list', array(), $headers, array(), 2 ) );

		foreach ( self::TOOLS as $tool ) {
			$this->assertContains( $tool, wp_list_pluck( $list['result']['tools'], 'name' ) );
		}
	}

	/** @group divi */
	public function test_abilities_are_read_only_private_and_need_edit_pages(): void {
		foreach ( array( 'get-design-system', 'list-modules', 'get-module-schema' ) as $slug ) {
			$ability = wp_get_ability( 'nexoforge/' . $slug );
			$this->assertNotNull( $ability, $slug );
			$this->assertSame( 'nexoforge', $ability->get_category() );
			$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
			$this->assertArrayNotHasKey( 'mcp', $ability->get_meta() );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
			$this->assertNotTrue( $ability->check_permissions(), $slug );
			wp_set_current_user( $this->ai_id );
			$this->assertTrue( $ability->check_permissions(), $slug );
		}
	}

	/** @group divi */
	public function test_access_off_is_403_for_the_tools(): void {
		$key = ( new \NexoForge\Mcp\ConnectorKey() )->generate();
		update_option( \NexoForge\Access\AiUser::ACCESS_OPTION, '0' );

		$this->assertSame( 403, $this->initialize( $this->bearer( $key ) )->get_status() );
	}

	/** @group divi */
	public function test_design_system_on_an_empty_site_has_empty_lists(): void {
		$result = $this->tool_result( 'nexoforge-get-design-system' );

		$this->assertIsArray( $result['colors'] );
		$this->assertNotContains( 'gcid-nf-brand', wp_list_pluck( $result['colors'], 'id' ) );
		foreach ( array( 'fonts', 'numbers', 'colors', 'gradients' ) as $type ) {
			$this->assertIsArray( $result['variables'][ $type ], $type );
		}
		$this->assertSame( array(), $result['variables']['numbers'] );
		$this->assertEmpty( (array) $result['presets']['module'] );
		$this->assertEmpty( (array) $result['presets']['group'] );
	}

	/** @group divi */
	public function test_design_system_returns_seeded_data_normalised(): void {
		$this->seed_design_system();

		$result = $this->tool_result( 'nexoforge-get-design-system' );

		$colors = array_column( $result['colors'], null, 'id' );
		$this->assertSame(
			array( 'id' => 'gcid-nf-brand', 'label' => 'Brand red', 'color' => '#ff0000', 'status' => 'active' ),
			$colors['gcid-nf-brand']
		);
		$this->assertSame(
			array( array( 'id' => 'gvid-nf-radius', 'label' => 'Radius', 'value' => '12px' ) ),
			$result['variables']['numbers']
		);
		$this->assertSame(
			array(
				array( 'id' => 'nf-preset-1', 'name' => 'Lead text', 'isDefault' => true ),
				array( 'id' => 'nf-preset-2', 'name' => 'Small text', 'isDefault' => false ),
			),
			$result['presets']['module']['divi/text']
		);
	}

	/** @group divi */
	public function test_gateway_normalises_the_same_data(): void {
		$this->seed_design_system();
		$gateway = new Gateway();

		$this->assertContains( 'gcid-nf-brand', wp_list_pluck( $gateway->global_colors(), 'id' ) );
		$this->assertSame( 'Radius', $gateway->global_variables()['numbers'][0]['label'] );
		$this->assertCount( 2, $gateway->presets()['module']['divi/text'] );
	}

	/** @group divi */
	public function test_list_modules_returns_core_modules(): void {
		$modules = $this->tool_result( 'nexoforge-list-modules' );
		$modules = $modules['modules'] ?? $modules;
		$byName  = array_column( $modules, null, 'name' );

		$this->assertGreaterThanOrEqual( 100, count( $modules ) );
		foreach ( array( 'divi/text', 'divi/section', 'divi/row', 'divi/column', 'divi/button' ) as $name ) {
			$this->assertArrayHasKey( $name, $byName );
		}
		$this->assertSame( array( 'name', 'title', 'description', 'category', 'children' ), array_keys( $byName['divi/text'] ) );
		$this->assertSame( 'Text', $byName['divi/text']['title'] );
		$this->assertSame( array( 'divi/row' ), $byName['divi/section']['children'] );
	}

	/** @group divi */
	public function test_module_schema_for_text_is_compact_and_has_content_path(): void {
		$schema = $this->tool_result( 'nexoforge-get-module-schema', array( 'name' => 'divi/text' ) );

		$this->assertSame( 'divi/text', $schema['name'] );
		$this->assertSame( 'Text', $schema['title'] );
		$this->assertArrayHasKey( 'children', $schema );
		$paths = wp_list_pluck( $schema['attributes']['content']['fields'], 'path' );
		$this->assertContains( 'content.innerContent', $paths );
		$this->assertLessThan( 30 * 1024, strlen( (string) wp_json_encode( $schema ) ) );
		$this->assertStringNotContainsString( 'styleProps', (string) wp_json_encode( $schema ) );
		$this->assertStringNotContainsString( '{{selector}}', (string) wp_json_encode( $schema ) );
	}

	/** @group divi */
	public function test_unknown_module_is_a_tool_error(): void {
		$call = $this->call_tool( 'nexoforge-get-module-schema', array( 'name' => 'divi/nope' ) );

		$this->assertTrue( $call['result']['isError'] ?? false, wp_json_encode( $call ) );
		$this->assertStringContainsString( 'Unknown Divi module "divi/nope"', $call['result']['content'][0]['text'] );
	}

	/** @group divi */
	public function test_gateway_reports_unavailable_divi_apis(): void {
		$gateway = new Gateway( array( 'GlobalData' => 'Missing\\Class' ) );

		$error = $gateway->global_colors();
		$this->assertWPError( $error );
		$this->assertSame( 'nexoforge_divi_unavailable', $error->get_error_code() );
	}
}
