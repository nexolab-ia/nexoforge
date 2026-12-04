<?php

namespace NexoForge\Proposals;

/**
 * A short-lived mutual-exclusion lock, so two reviewers approving proposals of the same page cannot
 * both pass the staleness check before either one writes (ContentWriter's strict check reads and then
 * writes: it is not atomic on its own).
 *
 * Why an options row and not MySQL GET_LOCK or a transient:
 *  - the lock is one `INSERT IGNORE` into wp_options, and option_name is unique, so exactly one
 *    request gets "1 row affected": atomic on every MySQL/MariaDB, with or without a persistent
 *    object cache (a transient lives in the object cache there and is not atomic);
 *  - GET_LOCK belongs to a database connection: it silently disappears with connection pools or
 *    proxies, WordPress may reconnect between calls, and a same-connection retry succeeds again.
 *
 * Failure mode: a request that dies while holding the lock (fatal error, killed PHP) leaves the row
 * behind; it stops blocking after TTL seconds, when the next caller takes it over with a compare-and-swap
 * on the old value (so two takers cannot both win). Until then the approvers get a "busy, try again" answer
 * and nothing is applied. The row is autoload=no.
 *
 * Trade-off (a lock with a TTL, not a lease that is renewed): a request that runs longer than TTL while it
 * holds the lock can be taken over by a second one, and then both are inside the critical section. An approval
 * writes a single post, far below TTL, so this is rare, and the design does not depend on the lock alone:
 * ContentWriter's strict mode compares the stored content with the proposal's fingerprint right before it writes, so
 * the takeover can only apply a proposal that is still valid, and the proposal is marked `applying` first, so
 * a second approval of the same proposal is settled by Review::resume, never applied blindly. What the lock
 * does not close is the few
 * milliseconds between ContentWriter's check and its write; renewing the lock would not close them either.
 * A longer TTL would only make a crashed request block approvals for longer. Tested by
 * ReviewTest::test_a_lock_taken_over_during_an_apply_cannot_make_a_stale_proposal_apply.
 */
final class Lock {

	public const OPTION_PREFIX = 'nexoforge_lock_';
	/** Seconds after which a lock that was never released may be taken over. */
	public const TTL = 60;

	/** The lock of one existing page or post: every decision about it takes this one. */
	public static function for_target( int $target ): string {
		return 't' . $target;
	}

	/** The lock of a proposal that has no target (a new page): it only protects against a double submit. */
	public static function for_proposal( int $proposal ): string {
		return 'p' . $proposal;
	}

	/**
	 * @return string|null The token to pass to release(), or null when somebody else holds it.
	 */
	public static function acquire( string $key ): ?string {
		global $wpdb;
		$name  = self::OPTION_PREFIX . $key;
		$token = wp_generate_password( 20, false ) . '|' . ( time() + self::TTL );

		for ( $try = 0; $try < 2; ++$try ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock cannot go through the options API: it must be one atomic statement and never cached.
			$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token ) );
			if ( 1 === (int) $added ) {
				self::forget( $name );
				return $token;
			}
			$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null === $current ) {
				continue; // released between the two statements
			}
			$expires = (int) substr( strrchr( '|' . (string) $current, '|' ), 1 );
			if ( $expires > time() ) {
				return null;
			}
			$took = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $current ) );
			// phpcs:enable
			self::forget( $name );
			return 1 === (int) $took ? $token : null;
		}
		return null;
	}

	/** Frees the lock, only when it is still the one that acquire() handed out (a taken-over lock stays with its new holder). */
	public static function release( string $key, string $token ): void {
		global $wpdb;
		$name = self::OPTION_PREFIX . $key;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::forget( $name );
	}

	private static function forget( string $name ): void {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}
}
