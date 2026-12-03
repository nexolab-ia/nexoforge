<?php
/**
 * PHPUnit bootstrap: loads the WordPress test library against the local stack
 * (separate `wordpress_test` database) with Divi 5 active when installed and NexoForge loaded.
 */

$plugin_dir = dirname( __DIR__ );

// Unlocks test-only seams in the plugin (e.g. NexoForge\OAuth\Cimd::seam()); never defined in production.
define( 'NEXOFORGE_TESTING', true );

require_once $plugin_dir . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );

$wp_tests_dir = $plugin_dir . '/vendor/wp-phpunit/wp-phpunit';

require_once $wp_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $plugin_dir ): void {
		require $plugin_dir . '/nexoforge.php';
	}
);

tests_add_filter(
	'setup_theme',
	static function (): void {
		// Without Divi (CI job without the private zip) the default theme stays active.
		// NEXOFORGE_TESTS_WITHOUT_DIVI=1 simulates that locally even when Divi is installed.
		if ( ! getenv( 'NEXOFORGE_TESTS_WITHOUT_DIVI' ) && wp_get_theme( 'Divi' )->exists() ) {
			switch_theme( 'Divi' );
		}
	}
);

require $wp_tests_dir . '/includes/bootstrap.php';
