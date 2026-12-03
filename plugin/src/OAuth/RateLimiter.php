<?php

namespace NexoForge\OAuth;

/**
 * Fixed-window counters kept in transients. Keys are hashed with the site salt, so neither IP
 * addresses nor host names end up readable in the options table.
 *
 * Not atomic (two simultaneous requests can both read the same count); that is fine for abuse
 * throttling, where being off by one under a race is harmless.
 */
final class RateLimiter {

	/** Prefix of every transient this class writes (uninstall removes them by it). */
	public const PREFIX = 'nf_rl_';

	/**
	 * Counts one hit on `$bucket`.
	 *
	 * @return int 0 when allowed, otherwise the seconds until the window ends (always > 0).
	 */
	public static function hit( string $bucket, int $limit, int $window ): int {
		$key   = self::PREFIX . substr( hash_hmac( 'sha256', $bucket, wp_salt() ), 0, 40 );
		$now   = time();
		$state = get_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state[0], $state[1] ) || $state[1] + $window <= $now ) {
			$state = array( 0, $now );
		}
		if ( $state[0] >= $limit ) {
			return max( 1, $state[1] + $window - $now );
		}
		set_transient( $key, array( $state[0] + 1, $state[1] ), max( 1, $state[1] + $window - $now ) );
		return 0;
	}

	/** Removes every counter (plugin uninstall). With an external object cache they simply expire. */
	public static function purge_all(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_' . self::PREFIX ) . '%',
			$wpdb->esc_like( '_transient_timeout_' . self::PREFIX ) . '%'
		) );
	}
}
