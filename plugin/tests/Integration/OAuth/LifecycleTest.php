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

		// The first load after the back-off window retries and, with the table visible again, stores the version.
		remove_all_filters( 'query', 99 );
		delete_transient( Schema::FAILED_TRANSIENT );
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
			delete_transient( Schema::FAILED_TRANSIENT );
			Schema::maybe_upgrade();
			$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ), $column . ': retried and stored' );
		}
	}

	public function test_install_stores_the_version_when_both_tables_exist(): void {
		delete_option( Schema::VERSION_OPTION );
		Schema::install();
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
	}

	/** Counts the queries dbDelta issues for the OAuth tables (it DESCRIBEs each table it processes). */
	private function count_dbdelta_runs(): \Closure {
		$runs = 0;
		add_filter( 'query', static function ( $sql ) use ( &$runs ) {
			if ( 0 === stripos( ltrim( (string) $sql ), 'DESCRIBE' ) && str_contains( (string) $sql, 'nexoforge_oauth_clients' ) ) {
				++$runs;
			}
			return $sql;
		}, 98 );
		return static function () use ( &$runs ): int {
			return $runs;
		};
	}

	public function test_a_broken_install_does_not_rerun_dbdelta_on_every_load_but_keeps_warning(): void {
		delete_option( Schema::VERSION_OPTION );
		$this->hide_tokens_table();
		$runs = $this->count_dbdelta_runs();

		Schema::maybe_upgrade();
		$this->assertSame( 1, $runs(), 'the first load tries' );

		for ( $i = 0; $i < 5; $i++ ) {
			Schema::maybe_upgrade();
		}
		$this->assertSame( 1, $runs(), 'later loads inside the back-off window do not re-run dbDelta' );
		$this->assertFalse( get_option( Schema::VERSION_OPTION ), 'version still not stored' );
		$this->assertStringContainsString( 'notice-error', $this->notice_for( 'administrator' ), 'the warning stays visible during the back-off' );
		$this->assertStringNotContainsString( 'notice-error', $this->notice_for( 'editor' ) );

		// A request after the back-off expired tries again and, with the table visible, stores the version.
		remove_all_filters( 'query', 99 );
		delete_transient( Schema::FAILED_TRANSIENT );
		Schema::maybe_upgrade();
		$this->assertSame( 2, $runs(), 'the retry after the window runs dbDelta once more' );
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
		$this->assertStringNotContainsString( 'notice-error', $this->notice_for( 'administrator' ), 'notice gone after a good install' );
	}

	public function test_activation_retries_a_broken_install_even_inside_the_back_off_window(): void {
		delete_option( Schema::VERSION_OPTION );
		$this->hide_tokens_table();
		Schema::maybe_upgrade();
		remove_all_filters( 'query', 99 );

		Schema::activate();

		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
		$this->assertStringNotContainsString( 'notice-error', $this->notice_for( 'administrator' ) );
		Schema::maybe_upgrade(); // back-off marker cleared: nothing left to skip, version matches.
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
	}

	/** @return array{columns: array<string,array>, indexes: array<string,array>} Layout without column order (dbDelta appends new columns at the end). */
	private function layout( string $table ): array {
		global $wpdb;
		$columns = array();
		foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ) as $c ) { // phpcs:ignore
			$columns[ $c['Field'] ] = array( strtolower( $c['Type'] ), $c['Null'], $c['Default'], $c['Key'], $c['Extra'] );
		}
		ksort( $columns );
		$indexes = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $i ) { // phpcs:ignore
			$indexes[ $i['Key_name'] ]['unique']                    = '0' === (string) $i['Non_unique'];
			$indexes[ $i['Key_name'] ]['cols'][ (int) $i['Seq_in_index'] ] = $i['Column_name'];
		}
		ksort( $indexes );
		return array( 'columns' => $columns, 'indexes' => $indexes );
	}

	private function schema_1_or_2_tables( bool $schema_1 ): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$default = $schema_1 ? " DEFAULT 'test'" : '';
		$used_at = $schema_1 ? '' : 'used_at bigint(20) unsigned DEFAULT NULL,';
		$wpdb->query( 'CREATE TABLE ' . Schema::clients_table() . " (
			client_id varchar(190) NOT NULL, name varchar(255) NOT NULL, redirect_uris longtext NOT NULL,
			source varchar(20) NOT NULL{$default}, created_at bigint(20) unsigned NOT NULL,
			last_used bigint(20) unsigned DEFAULT NULL, PRIMARY KEY  (client_id)
		) {$charset}" ); // phpcs:ignore
		$wpdb->query( 'CREATE TABLE ' . Schema::tokens_table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT, token_hash char(64) NOT NULL, type varchar(10) NOT NULL,
			client_id varchar(190) NOT NULL, family_id char(32) NOT NULL, resource varchar(2000) NOT NULL DEFAULT '',
			scope varchar(255) NOT NULL DEFAULT '', redirect_uri varchar(2000) NOT NULL DEFAULT '',
			code_challenge varchar(128) NOT NULL DEFAULT '', user_id bigint(20) unsigned NOT NULL,
			expires_at bigint(20) unsigned NOT NULL, revoked tinyint(1) NOT NULL DEFAULT 0, used tinyint(1) NOT NULL DEFAULT 0,
			{$used_at} created_at bigint(20) unsigned NOT NULL, PRIMARY KEY  (id), UNIQUE KEY token_hash (token_hash),
			KEY family_id (family_id), KEY expires_at (expires_at)
		) {$charset}" ); // phpcs:ignore
	}

	/** @return array<string,array<int,array>> */
	public static function upgrade_sources(): array {
		return array( 'schema 1' => array( true ), 'schema 2' => array( false ) );
	}

	/** @dataProvider upgrade_sources */
	public function test_an_old_schema_upgrades_to_the_layout_of_a_fresh_install_and_keeps_its_rows( bool $schema_1 ): void {
		global $wpdb;
		$this->with_real_tables( function () use ( $schema_1, $wpdb ): void {
			// The reference: a fresh install at the current version.
			Schema::drop();
			Schema::install();
			$fresh = array( 'clients' => $this->layout( Schema::clients_table() ), 'tokens' => $this->layout( Schema::tokens_table() ) );

			// The old layout, with rows that must survive.
			Schema::drop();
			$this->schema_1_or_2_tables( $schema_1 );
			$wpdb->insert( Schema::clients_table(), array( 'client_id' => 'old-client', 'name' => 'Old', 'redirect_uris' => '["https://a.test/cb"]', 'source' => 'dcr', 'created_at' => 100 ) );
			$wpdb->insert( Schema::tokens_table(), array( 'token_hash' => str_repeat( 'a', 64 ), 'type' => 'refresh', 'client_id' => 'old-client', 'family_id' => str_repeat( 'f', 32 ), 'user_id' => 7, 'expires_at' => 4102444800, 'created_at' => 100 ) );
			$this->assertNotSame( $fresh['clients'], $this->layout( Schema::clients_table() ), 'the fixture really is an old layout' );
			$this->assertFalse( get_option( Schema::VERSION_OPTION ) );

			Schema::maybe_upgrade();

			$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
			$this->assertSame( $fresh['clients'], $this->layout( Schema::clients_table() ), 'clients: same columns and indexes as a fresh install' );
			$this->assertSame( $fresh['tokens'], $this->layout( Schema::tokens_table() ), 'tokens: same columns and indexes as a fresh install' );
			$client = $wpdb->get_row( 'SELECT * FROM ' . Schema::clients_table() . " WHERE client_id = 'old-client'", ARRAY_A ); // phpcs:ignore
			$this->assertSame( 'Old', $client['name'] );
			$this->assertSame( 'dcr', $client['source'] );
			$this->assertSame( 'authorization_code refresh_token', $client['grant_types'], 'existing clients get the default grants' );
			$token = $wpdb->get_row( 'SELECT * FROM ' . Schema::tokens_table() . ' WHERE token_hash = \'' . str_repeat( 'a', 64 ) . "'", ARRAY_A ); // phpcs:ignore
			$this->assertSame( '7', $token['user_id'] );
			$this->assertSame( '0', $token['grace_used'] );
			$this->assertNull( $token['used_at'] );
		} );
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
		set_transient( Schema::FAILED_TRANSIENT, Schema::VERSION, HOUR_IN_SECONDS );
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
		$this->assertNotNull( \NexoForge\Proposals\Lock::acquire( 't901' ) );
		get_option( 'nexoforge_lock_t901' ); // primes the cache
		add_option( 'nexoforge_lock_auto', 'x|1', '', true );
		foreach ( array( 'nexoforge_lock', 'nexoforgeXlock_a', 'xnexoforge_lock_a' ) as $k ) {
			update_option( $k, 'keep me', false );
		}
	}

	private function assertMailQueueGone(): void {
		$this->assertFalse( get_option( 'nexoforge_lock_mail' ), 'mail lock row removed' );
		$this->assertFalse( get_option( 'nexoforge_lock_t42' ), 'target lock row removed' );
		$this->assertSame( 'keep me', get_option( 'nexoforge_lockdown' ), 'a name that only starts like a lock is kept' );
		$this->assertSame( 'keep me', get_option( 'nexoforgeXlockXkeep' ), 'underscores are matched literally' );
		$this->assertFalse( get_option( 'nexoforge_lock_t901' ), 'a lock taken through Lock, cached, is removed' );
		$this->assertFalse( get_option( 'nexoforge_lock_auto' ), 'an autoloaded lock row is removed' );
		foreach ( array( 'nexoforge_lock', 'nexoforgeXlock_a', 'xnexoforge_lock_a' ) as $k ) {
			$this->assertSame( 'keep me', get_option( $k ), $k . ' is kept' );
		}
		$this->assertFalse( get_option( 'nexoforge_proposal_mail_queue' ), 'mail queue removed' );
		$this->assertFalse( get_option( 'nexoforge_proposal_mail_sent' ), 'mail throttle state removed' );
		$this->assertFalse( wp_next_scheduled( 'nexoforge_send_proposal_mail' ), 'mail cron event removed' );
	}

	private function assertLeftoversGone(): void {
		global $wpdb;
		$this->assertFalse( get_option( Cimd::CACHE_OPTION ), 'CIMD cache option removed' );
		$this->assertFalse( get_transient( Schema::FAILED_TRANSIENT ), 'install failure marker removed' );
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

	public function test_a_failure_recorded_under_an_older_schema_does_not_delay_the_upgrade(): void {
		$this->with_real_tables( function (): void {
			Schema::install();
			update_option( Schema::VERSION_OPTION, 'older' );
			set_transient( Schema::FAILED_TRANSIENT, 'older', HOUR_IN_SECONDS ); // failed before the plugin was updated

			Schema::maybe_upgrade();

			$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ), 'the new schema is installed at once' );
			$this->assertFalse( get_transient( Schema::FAILED_TRANSIENT ), 'the old failure marker is cleared' );
		} );
	}

	public function test_backoff_expires_and_rearms_while_still_broken(): void {
		delete_option( Schema::VERSION_OPTION );
		$this->hide_tokens_table();
		$runs = $this->count_dbdelta_runs();
		Schema::maybe_upgrade();
		$this->assertSame( Schema::VERSION, get_transient( Schema::FAILED_TRANSIENT ) );
		$this->assertEqualsWithDelta( time() + Schema::RETRY_INTERVAL, (int) get_option( '_transient_timeout_' . Schema::FAILED_TRANSIENT ), 5 );
		update_option( '_transient_timeout_' . Schema::FAILED_TRANSIENT, time() - 1 );
		Schema::maybe_upgrade();
		$this->assertSame( 2, $runs(), 'retried after expiry' );
		$this->assertFalse( get_option( Schema::VERSION_OPTION ), 'never stored while broken' );
		Schema::maybe_upgrade();
		$this->assertSame( 2, $runs(), 'back-off re-armed' );
	}

	public function test_an_older_failure_marker_with_broken_tables_retries_at_once(): void {
		update_option( Schema::VERSION_OPTION, '2' );
		set_transient( Schema::FAILED_TRANSIENT, '2', HOUR_IN_SECONDS );
		$this->hide_tokens_table();
		$runs = $this->count_dbdelta_runs();
		Schema::maybe_upgrade();
		$this->assertSame( 1, $runs() );
		$this->assertSame( '2', get_option( Schema::VERSION_OPTION ) );
		$this->assertSame( Schema::VERSION, get_transient( Schema::FAILED_TRANSIENT ) );
	}
}
function define_uninstall_constant(): void {
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'nexoforge/nexoforge.php' );
	}
}
