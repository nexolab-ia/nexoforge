<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\Schema;
use WP_UnitTestCase;

/**
 * Install verification (R4-002) and uninstall (R3-003).
 *
 * The WordPress test case turns CREATE/DROP TABLE into their TEMPORARY forms. The drop tests need
 * the real tables, so they lift those filters, and always rebuild the real tables afterwards.
 */
final class LifecycleTest extends WP_UnitTestCase {

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	private function notice_for( string $role ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		ob_start();
		do_action( 'admin_notices' );
		return (string) ob_get_clean();
	}

	/** Makes the existence check report the tokens table as missing. */
	private function hide_tokens_table(): void {
		add_filter( 'query', static function ( $sql ) {
			return 0 === stripos( ltrim( (string) $sql ), 'SHOW TABLES LIKE' ) && str_contains( (string) $sql, 'oauth_tokens' )
				? "SHOW TABLES LIKE 'nexoforge_hidden_table'"
				: $sql;
		}, 99 );
	}

	public function test_install_does_not_store_the_version_when_a_table_is_missing_and_warns_admins(): void {
		delete_option( Schema::VERSION_OPTION );
		$this->hide_tokens_table();

		Schema::maybe_upgrade();

		$this->assertFalse( get_option( Schema::VERSION_OPTION ), 'version not stored, so the next load retries' );
		$notice = $this->notice_for( 'administrator' );
		$this->assertStringContainsString( 'notice-error', $notice );
		$this->assertStringContainsString( 'NexoForge', $notice );
		$this->assertSame( '', $this->notice_for( 'editor' ), 'only manage_options users see it' );

		// The next load retries and, with the table visible again, stores the version.
		remove_all_filters( 'query', 99 );
		Schema::maybe_upgrade();
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
		$this->assertSame( '', $this->notice_for( 'administrator' ), 'notice gone after a good install' );
	}

	public function test_install_stores_the_version_when_both_tables_exist(): void {
		delete_option( Schema::VERSION_OPTION );
		Schema::install();
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
	}

	/** Runs `$body` against the real tables, then rebuilds them. */
	private function with_real_tables( callable $body ): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$body();
		} finally {
			global $wpdb;
			Schema::install();
			// DDL committed the test's transaction in the middle of the drop; commit the restored
			// version option too, or the later tests would see the half-uninstalled state.
			$wpdb->query( 'COMMIT' );
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
	}

	public function test_drop_removes_tables_option_and_cron(): void {
		$this->with_real_tables( function (): void {
			Schema::install();
			Schema::schedule();
			$this->assertTrue( $this->table_exists( Schema::tokens_table() ) );
			$this->assertNotFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );

			Schema::drop();

			$this->assertFalse( $this->table_exists( Schema::tokens_table() ) );
			$this->assertFalse( $this->table_exists( Schema::clients_table() ) );
			$this->assertFalse( get_option( Schema::VERSION_OPTION ) );
			$this->assertFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );
		} );
		$this->assertTrue( $this->table_exists( Schema::tokens_table() ), 'real tables restored for the other tests' );
	}

	public function test_uninstall_without_the_autoloader_still_cleans_up_and_never_fatals(): void {
		$dir = trailingslashit( sys_get_temp_dir() ) . 'nexoforge-uninstall-' . wp_generate_password( 8, false );
		mkdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$file = $dir . '/uninstall.php';
		copy( dirname( __DIR__, 3 ) . '/uninstall.php', $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		try {
			$this->with_real_tables( function () use ( $file ): void {
				Schema::install();
				Schema::schedule();
				define_uninstall_constant();
				include $file; // __DIR__ has no vendor/ here.
				$this->assertFalse( $this->table_exists( Schema::tokens_table() ) );
				$this->assertFalse( $this->table_exists( Schema::clients_table() ) );
				$this->assertFalse( get_option( Schema::VERSION_OPTION ) );
				$this->assertFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );
			} );
		} finally {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	public function test_uninstall_with_the_autoloader_uses_schema_drop(): void {
		$this->with_real_tables( function (): void {
			Schema::install();
			Schema::schedule();
			define_uninstall_constant();
			include dirname( __DIR__, 3 ) . '/uninstall.php';
			$this->assertFalse( $this->table_exists( Schema::tokens_table() ) );
			$this->assertFalse( get_option( Schema::VERSION_OPTION ) );
			$this->assertFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );
		} );
	}
}

function define_uninstall_constant(): void {
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'nexoforge/nexoforge.php' );
	}
}
