<?php
/**
 * Removes NexoForge's OAuth data (tables, schema option, cron) when the plugin is deleted.
 * Connector key, AI user and settings are left as they are.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$nexoforge_autoload = __DIR__ . '/vendor/autoload_packages.php';

if ( is_readable( $nexoforge_autoload ) ) {
	require_once $nexoforge_autoload;
	\NexoForge\OAuth\Schema::drop();
} else {
	// No autoloader (broken or partial install): do the same cleanup with plain WordPress calls.
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}nexoforge_oauth_tokens" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}nexoforge_oauth_clients" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	delete_option( 'nexoforge_oauth_db_version' );
	wp_clear_scheduled_hook( 'nexoforge_oauth_purge' );
}

unset( $nexoforge_autoload );
