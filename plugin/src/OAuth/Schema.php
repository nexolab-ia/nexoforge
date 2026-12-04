<?php

namespace NexoForge\OAuth;

/**
 * Storage for OAuth: two custom tables, created with dbDelta.
 *
 *  - `{prefix}nexoforge_oauth_clients`: registered apps (T11c fills it through ClientRepository).
 *  - `{prefix}nexoforge_oauth_tokens`: authorization codes, access tokens and refresh tokens. Only
 *    sha256 hashes are stored; the plaintext exists once, in the HTTP response that issues it.
 *
 * Two tables because clients are long-lived records that admins list and delete, while tokens are
 * short-lived, high-churn rows that a daily cron purges.
 */
final class Schema {

	/** Bump when the table definitions change; the check on load re-runs dbDelta. */
	public const VERSION        = '3';
	public const VERSION_OPTION = 'nexoforge_oauth_db_version';
	public const PURGE_HOOK     = 'nexoforge_oauth_purge';

	/** Back-off marker of a failed install: while it lives, page loads skip dbDelta (activation does not). */
	public const FAILED_TRANSIENT = 'nexoforge_oauth_install_failed';
	public const RETRY_INTERVAL   = HOUR_IN_SECONDS;

	private static bool $install_failed = false;

	public static function clients_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'nexoforge_oauth_clients';
	}

	public static function tokens_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'nexoforge_oauth_tokens';
	}

	public function register(): void {
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 1 );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::PURGE_HOOK, array( self::class, 'purge' ) );
		add_action( 'admin_notices', array( self::class, 'render_install_notice' ) );
	}

	public static function activate(): void {
		self::install();
		self::schedule();
	}

	/**
	 * Cheap on every load: one (autoloaded) option comparison. A failed install is retried at most
	 * once per RETRY_INTERVAL (a transient marks the failure, so it also bounds the retries across
	 * requests); activating the plugin always retries at once.
	 */
	public static function maybe_upgrade(): void {
		if ( self::VERSION === get_option( self::VERSION_OPTION ) || self::VERSION === get_transient( self::FAILED_TRANSIENT ) ) { // a failure under an older schema never delays an upgrade
			return;
		}
		self::install();
	}

	/** @return bool True when both tables exist and the schema version was stored. */
	public static function install(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$clients = self::clients_table();
		$tokens  = self::tokens_table();

		dbDelta( "CREATE TABLE {$clients} (
			client_id varchar(190) NOT NULL,
			name varchar(255) NOT NULL,
			redirect_uris longtext NOT NULL,
			source varchar(20) NOT NULL,
			grant_types varchar(100) NOT NULL DEFAULT 'authorization_code refresh_token',
			created_at bigint(20) unsigned NOT NULL,
			last_used bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (client_id),
			KEY unused (source,last_used,created_at)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$tokens} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token_hash char(64) NOT NULL,
			type varchar(10) NOT NULL,
			client_id varchar(190) NOT NULL,
			family_id char(32) NOT NULL,
			resource varchar(2000) NOT NULL DEFAULT '',
			scope varchar(255) NOT NULL DEFAULT '',
			redirect_uri varchar(2000) NOT NULL DEFAULT '',
			code_challenge varchar(128) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL,
			expires_at bigint(20) unsigned NOT NULL,
			revoked tinyint(1) NOT NULL DEFAULT 0,
			used tinyint(1) NOT NULL DEFAULT 0,
			used_at bigint(20) unsigned DEFAULT NULL,
			grace_used tinyint(1) NOT NULL DEFAULT 0,
			created_at bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY family_id (family_id),
			KEY expires_at (expires_at)
		) {$charset};" );

		// dbDelta never removes a default, so tables created by schema 1 would keep `DEFAULT 'test'`.
		$source = self::table_exists( $clients ) ? $wpdb->get_row( "SHOW COLUMNS FROM {$clients} LIKE 'source'", ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( is_array( $source ) && null !== $source['Default'] ) {
			$wpdb->query( "ALTER TABLE {$clients} ALTER COLUMN source DROP DEFAULT" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		// dbDelta fails silently (no CREATE privilege, read-only DB, an ALTER that was refused...).
		// Only a verified install stores the version, so a broken one is retried (at most hourly) and
		// an admin hears of it. Checking the tables is not enough: a table created by an older schema
		// whose new column could not be added would pass, and every query touching that column would
		// then fail for good because the version says the upgrade is done.
		if ( ! self::table_exists( $clients ) || ! self::table_exists( $tokens )
			|| ! self::column_exists( $clients, 'grant_types' ) || ! self::column_exists( $tokens, 'grace_used' ) ) {
			self::$install_failed = true;
			set_transient( self::FAILED_TRANSIENT, self::VERSION, self::RETRY_INTERVAL ); // the failed schema version: see maybe_upgrade()
			return false;
		}
		self::$install_failed = false;
		delete_transient( self::FAILED_TRANSIENT );
		update_option( self::VERSION_OPTION, self::VERSION );
		return true;
	}

	private static function column_exists( string $table, string $column ): bool {
		global $wpdb;
		return null !== $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	public static function render_install_notice(): void {
		// The static flag covers the request that tried; the transient covers the ones that skipped the retry.
		if ( ! ( self::$install_failed || false !== get_transient( self::FAILED_TRANSIENT ) ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>'
			. esc_html__( 'NexoForge could not create its sign-in (OAuth) database tables, so “Sign in with WordPress” will not work. Check that the database user may create tables; NexoForge will try again within an hour, or at once when the plugin is reactivated.', 'nexoforge' )
			. '</p></div>';
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::PURGE_HOOK );
	}

	/**
	 * Deletes rows past their expiry, DCR clients that never got a token in 24 hours and CIMD
	 * clients beyond their cache bound. Rotated refresh tokens are kept until their own expiry on
	 * purpose: they are what lets us detect reuse of a stolen, already-rotated token.
	 */
	public static function purge(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::tokens_table() . ' WHERE expires_at < %d', time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		( new ClientRepository() )->purge_unused_dcr();
		Cimd::purge();
	}

	/** Used by uninstall.php. */
	public static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::tokens_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::clients_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_option( self::VERSION_OPTION );
		delete_option( Cimd::CACHE_OPTION );
		delete_transient( self::FAILED_TRANSIENT );
		RateLimiter::purge_all();
		self::unschedule();
	}
}
