<?php
/**
 * Removes NexoForge's OAuth data (tables, schema option, CIMD cache, rate-limit counters, cron), the approver-mail
 * queue and the proposal lock rows when the plugin is deleted.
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
	delete_option( 'nexoforge_oauth_cimd_cache' );
	delete_transient( 'nexoforge_oauth_install_failed' );
	// Rate-limit counters (RateLimiter::PREFIX): transients named nf_rl_<hash>, and their timeouts.
	$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->esc_like( '_transient_nf_rl_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_nf_rl_' ) . '%'
	) );
	wp_clear_scheduled_hook( 'nexoforge_oauth_purge' );
}

// Approver-mail queue (Proposals\Notifier): its two options and the cron event, with or without the autoloader.
delete_option( 'nexoforge_proposal_mail_queue' );
delete_option( 'nexoforge_proposal_mail_sent' );
wp_clear_scheduled_hook( 'nexoforge_send_proposal_mail' );

// Lock rows (Proposals\Lock::OPTION_PREFIX) that a crashed request never released.
global $wpdb;
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'nexoforge_lock_' ) . '%' ) ) as $nexoforge_lock ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	delete_option( $nexoforge_lock ); // also clears the object cache, unlike a plain DELETE
}
unset( $nexoforge_lock );

unset( $nexoforge_autoload );
