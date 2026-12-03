<?php

namespace NexoForge\Tests\Integration;

use NexoForge\Environment;
use NexoForge\Plugin;
use WP_UnitTestCase;

final class PluginTest extends WP_UnitTestCase {

	public function tear_down(): void {
		switch_theme( 'Divi' );
		parent::tear_down();
	}

	public function test_plugin_boots_with_version(): void {
		$this->assertTrue( defined( 'NEXOFORGE_VERSION' ) );
		$this->assertInstanceOf( Plugin::class, Plugin::instance() );
	}

	public function test_bundled_mcp_adapter_is_loadable(): void {
		$this->assertTrue( class_exists( \WP\MCP\Core\McpAdapter::class ) );
	}

	public function test_detects_divi_5_when_active(): void {
		$this->assertSame( 'Divi', get_template() );
		$this->assertTrue( Environment::is_divi5_active() );
	}

	public function test_reports_missing_divi_with_admin_notice_on_other_theme(): void {
		$this->assertTrue( wp_get_theme( 'twentytwentyfive' )->exists() );
		switch_theme( 'twentytwentyfive' );

		$this->assertFalse( Environment::is_divi5_active() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Plugin::instance()->render_environment_notice();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'NexoForge needs the Divi 5 theme', $html );
	}

	public function test_ships_spanish_translation(): void {
		switch_to_locale( 'es_ES' );

		$translated = __( 'NexoForge needs the Divi 5 theme (or a child theme of it) to be active.', 'nexoforge' );

		restore_previous_locale();

		$this->assertSame( 'NexoForge necesita que el tema Divi 5 (o un tema hijo de Divi 5) esté activo.', $translated );
	}

	public function test_no_admin_notice_when_divi_5_active(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Plugin::instance()->render_environment_notice();
		$this->assertSame( '', ob_get_clean() );
	}
}
