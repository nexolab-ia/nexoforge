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
	public const VERSION        = '1';
	public const VERSION_OPTION = 'nexoforge_oauth_db_version';
	public const PURGE_HOOK     = 'nexoforge_oauth_purge';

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
	}

	public static function activate(): void {
		self::install();
		self::schedule();
	}

	/** Cheap on every load: one (autoloaded) option comparison. */
	public static function maybe_upgrade(): void {
		if ( self::VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		self::install();
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$clients = self::clients_table();
		$tokens  = self::tokens_table();

		dbDelta( "CREATE TABLE {$clients} (
			client_id varchar(190) NOT NULL,
			name varchar(255) NOT NULL,
			redirect_uris longtext NOT NULL,
			source varchar(20) NOT NULL DEFAULT 'test',
			created_at bigint(20) unsigned NOT NULL,
			last_used bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (client_id)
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
			created_at bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY family_id (family_id),
			KEY expires_at (expires_at)
		) {$charset};" );

		update_option( self::VERSION_OPTION, self::VERSION );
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
	 * Deletes rows past their expiry. Rotated refresh tokens are kept until their own expiry on
	 * purpose: they are what lets us detect reuse of a stolen, already-rotated token.
	 */
	public static function purge(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::tokens_table() . ' WHERE expires_at < %d', time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Used by uninstall.php. */
	public static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::tokens_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::clients_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_option( self::VERSION_OPTION );
		self::unschedule();
	}
}
