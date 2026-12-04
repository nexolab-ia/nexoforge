<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\Cimd;
use NexoForge\OAuth\RateLimiter;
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

	/** @group divi */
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

	public function test_install_does_not_store_the_version_when_a_column_added_by_an_upgrade_is_missing(): void {
		// dbDelta that could not ALTER an existing table leaves it without the new column; the tables
		// still exist, so a table check alone would store the version and never try again.
		foreach ( array( 'grace_used', 'grant_types' ) as $column ) {
			delete_option( Schema::VERSION_OPTION );
			add_filter( 'query', static function ( $sql ) use ( $column ) {
				return str_contains( (string) $sql, 'SHOW COLUMNS FROM' ) && str_contains( (string) $sql, "'" . $column . "'" )
					? str_replace( "'" . $column . "'", "'nexoforge_no_such_column'", (string) $sql )
					: $sql;
			}, 99 );

			Schema::maybe_upgrade();

			$this->assertFalse( get_option( Schema::VERSION_OPTION ), $column . ': version not stored' );
			$this->assertStringContainsString( 'notice-error', $this->notice_for( 'administrator' ), $column );
			remove_all_filters( 'query', 99 );
			Schema::maybe_upgrade();
			$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ), $column . ': retried and stored' );
		}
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

	/** Leftovers a used site has: the CIMD cache, rate-limit counters and an unrelated transient. */
	private function seed_leftovers(): void {
		update_option( Cimd::CACHE_OPTION, array( 'abc' => array( 'fetched_at' => 1, 'fresh_until' => 2, 'hard_until' => 3 ) ), false );
		RateLimiter::hit( 'dcr_ip_203.0.113.7', 10, HOUR_IN_SECONDS );
		RateLimiter::hit( 'cimd_host_example.test', 10, 600 );
		set_transient( 'unrelated_nexoforge_test', 'keep me', HOUR_IN_SECONDS );
	}

	/** The approver-mail queue (T6): its options and the cron event, which uninstall.php removes (Schema::drop() does not). */
	private function seed_mail_queue(): void {
		update_option( 'nexoforge_proposal_mail_queue', array( 5 => array() ), false );
		update_option( 'nexoforge_proposal_mail_sent', array( '1|page:5' => 1 ), false );
		wp_schedule_single_event( time() + 60, 'nexoforge_send_proposal_mail' );
		// Lock rows (Proposals\Lock) left by a crashed request, and look-alike names that must survive.
		add_option( 'nexoforge_lock_mail', 'dead|1', '', false );
		add_option( 'nexoforge_lock_t42', 'dead|1', '', false );
		add_option( 'nexoforge_lockdown', 'keep me', '', false );
		add_option( 'nexoforgeXlockXkeep', 'keep me', '', false );
	}

	private function assertMailQueueGone(): void {
		$this->assertFalse( get_option( 'nexoforge_lock_mail' ), 'mail lock row removed' );
		$this->assertFalse( get_option( 'nexoforge_lock_t42' ), 'target lock row removed' );
		$this->assertSame( 'keep me', get_option( 'nexoforge_lockdown' ), 'a name that only starts like a lock is kept' );
		$this->assertSame( 'keep me', get_option( 'nexoforgeXlockXkeep' ), 'underscores are matched literally' );
		$this->assertFalse( get_option( 'nexoforge_proposal_mail_queue' ), 'mail queue removed' );
		$this->assertFalse( get_option( 'nexoforge_proposal_mail_sent' ), 'mail throttle state removed' );
		$this->assertFalse( wp_next_scheduled( 'nexoforge_send_proposal_mail' ), 'mail cron event removed' );
	}

	private function assertLeftoversGone(): void {
		global $wpdb;
		$this->assertFalse( get_option( Cimd::CACHE_OPTION ), 'CIMD cache option removed' );
		$this->assertSame( array(), $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_nf\\_rl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_nf\\_rl\\_%'" ), 'rate-limit transients removed' ); // phpcs:ignore
		$this->assertSame( 'keep me', get_transient( 'unrelated_nexoforge_test' ), 'other transients are not touched' );
	}

	public function test_drop_removes_tables_option_and_cron(): void {
		$this->with_real_tables( function (): void {
			Schema::install();
			Schema::schedule();
			$this->seed_leftovers();
			$this->assertNotSame( array(), $GLOBALS['wpdb']->get_col( "SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '\\_transient\\_nf\\_rl\\_%'" ), 'the counters exist before' ); // phpcs:ignore
			$this->assertTrue( $this->table_exists( Schema::tokens_table() ) );
			$this->assertNotFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );

			Schema::drop();

			$this->assertFalse( $this->table_exists( Schema::tokens_table() ) );
			$this->assertFalse( $this->table_exists( Schema::clients_table() ) );
			$this->assertFalse( get_option( Schema::VERSION_OPTION ) );
			$this->assertFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );
			$this->assertLeftoversGone();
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
				$this->seed_leftovers();
				$this->seed_mail_queue();
				define_uninstall_constant();
				include $file; // __DIR__ has no vendor/ here.
				$this->assertFalse( $this->table_exists( Schema::tokens_table() ) );
				$this->assertFalse( $this->table_exists( Schema::clients_table() ) );
				$this->assertFalse( get_option( Schema::VERSION_OPTION ) );
				$this->assertFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );
				$this->assertLeftoversGone();
				$this->assertMailQueueGone();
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
			$this->seed_leftovers();
			$this->seed_mail_queue();
			define_uninstall_constant();
			include dirname( __DIR__, 3 ) . '/uninstall.php';
			$this->assertFalse( $this->table_exists( Schema::tokens_table() ) );
			$this->assertFalse( get_option( Schema::VERSION_OPTION ) );
			$this->assertFalse( wp_next_scheduled( Schema::PURGE_HOOK ) );
			$this->assertLeftoversGone();
			$this->assertMailQueueGone();
		} );
	}
}

function define_uninstall_constant(): void {
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'nexoforge/nexoforge.php' );
	}
}
