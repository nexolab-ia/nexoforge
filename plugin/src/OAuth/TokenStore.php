<?php

namespace NexoForge\OAuth;

/**
 * Authorization codes, access tokens and refresh tokens. Plaintext values are returned once by
 * issue(); only their sha256 hashes are stored (they are 256-bit random values, so a
 * fast unsalted hash is enough: there is nothing to brute-force).
 */
final class TokenStore {

	public const CODE    = 'code';
	public const ACCESS  = 'access';
	public const REFRESH = 'refresh';

	public const CODE_TTL    = 60;
	public const ACCESS_TTL  = HOUR_IN_SECONDS;
	public const REFRESH_TTL = 30 * DAY_IN_SECONDS;

	/** Seconds in which a just-rotated refresh token may be retried (lost response), see refresh_grace_successors(). */
	public const REFRESH_GRACE = 30;

	/** `grace_used` values: on a rotated token, its one retry was spent; on a successor, it was revoked by that retry. */
	public const GRACE_CLAIMED    = 1;
	public const GRACE_SUPERSEDED = 2;

	public static function hash( string $plain ): string {
		return hash( 'sha256', $plain );
	}

	public static function random( string $prefix = '' ): string {
		return $prefix . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
	}

	public static function new_family(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * @param array{client_id:string,family_id:string,resource:string,scope:string,user_id:int,redirect_uri?:string,code_challenge?:string} $data
	 * @return string The plaintext value (show once).
	 */
	public function issue( string $type, array $data, int $ttl ): string {
		global $wpdb;
		$plain = self::random( array( self::CODE => 'nfc_', self::ACCESS => 'nfa_', self::REFRESH => 'nfr_' )[ $type ] ?? '' );
		$now   = time();
		$ok    = $wpdb->insert( Schema::tokens_table(), array(
			'token_hash'     => self::hash( $plain ),
			'type'           => $type,
			'client_id'      => $data['client_id'],
			'family_id'      => $data['family_id'],
			'resource'       => $data['resource'],
			'scope'          => $data['scope'],
			'redirect_uri'   => $data['redirect_uri'] ?? '',
			'code_challenge' => $data['code_challenge'] ?? '',
			'user_id'        => $data['user_id'],
			'expires_at'     => $now + $ttl,
			'created_at'     => $now,
		) );
		if ( 1 !== $ok ) {
			throw new \RuntimeException( 'NexoForge: could not store an OAuth token.' );
		}
		return $plain;
	}

	/** @return array<string,mixed>|null */
	public function find( string $plain, ?string $type = null ): ?array {
		global $wpdb;
		if ( '' === $plain || strlen( $plain ) > 512 ) {
			return null;
		}
		$hash = self::hash( $plain );
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::tokens_table() . ' WHERE token_hash = %s', $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return null;
		}
		if ( null !== $type && $row['type'] !== $type ) {
			return null;
		}
		return $row;
	}

	/** @return array<string,mixed>|null */
	public function find_by_id( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::tokens_table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $row ) ? $row : null;
	}

	/**
	 * A valid access token row (right type, unexpired, unrevoked, bound to the MCP endpoint, and
	 * its approving user still exists and may manage options), or null. The user rule is the one
	 * the token endpoint applies on code exchange and refresh; when it fails the whole family is
	 * revoked, so the tokens stay dead even if the user is promoted again.
	 */
	public function find_active_access( string $plain ): ?array {
		$row = $this->find( $plain, self::ACCESS );
		if ( null === $row || (int) $row['revoked'] || (int) $row['expires_at'] < time() ) {
			return null;
		}
		if ( ! hash_equals( Endpoints::resource(), (string) $row['resource'] ) ) {
			return null;
		}
		if ( ! $this->client_exists( (string) $row['client_id'] ) ) {
			// Orphan: its client was removed. Nothing may keep working under a client that is gone.
			$this->revoke_family( (string) $row['family_id'] );
			return null;
		}
		if ( ! get_userdata( (int) $row['user_id'] ) || ! user_can( (int) $row['user_id'], 'manage_options' ) ) {
			$this->revoke_family( (string) $row['family_id'] );
			return null;
		}
		return $row;
	}

	/**
	 * Runs `$work` atomically: committed when it returns, rolled back when it throws (the exception
	 * is rethrown). Inside a transaction somebody else owns (autocommit off, e.g. the WordPress
	 * test suite) a savepoint is used instead, so the outer transaction is never committed.
	 *
	 * @template T
	 * @param callable():T $work
	 * @return T
	 */
	public function transaction( callable $work ) {
		global $wpdb;
		$nested = 0 === (int) $wpdb->get_var( 'SELECT @@autocommit' );
		if ( false === $wpdb->query( $nested ? 'SAVEPOINT nexoforge_oauth' : 'START TRANSACTION' ) ) {
			throw new \RuntimeException( 'NexoForge: could not start an OAuth transaction.' );
		}
		try {
			$result = $work();
		} catch ( \Throwable $e ) {
			$wpdb->query( $nested ? 'ROLLBACK TO SAVEPOINT nexoforge_oauth' : 'ROLLBACK' );
			throw $e;
		}
		// A failed COMMIT means nothing was stored: reporting success would hand the client tokens
		// (or burn its code) that do not exist.
		if ( false === $wpdb->query( $nested ? 'RELEASE SAVEPOINT nexoforge_oauth' : 'COMMIT' ) ) {
			$wpdb->query( $nested ? 'ROLLBACK TO SAVEPOINT nexoforge_oauth' : 'ROLLBACK' );
			throw new \RuntimeException( 'NexoForge: could not commit an OAuth transaction.' );
		}
		return $result;
	}

	/**
	 * Retry grace for a refresh token that was rotated a moment ago (the client may never have
	 * received the response). Returns the ids of the rotated token's still-unused successors (to be
	 * superseded) when ALL of these hold, otherwise null (the caller revokes the family):
	 *  - it was rotated at most REFRESH_GRACE seconds ago and its one retry is not spent yet
	 *    (claim_grace() makes "one" atomic);
	 *  - none of its successor refresh tokens was rotated or revoked, and at least one exists.
	 * Successors are the rows of the family issued after it (higher id). Access tokens carry no
	 * usage marker, so "used" means a successor refresh token was exchanged.
	 *
	 * @param array<string,mixed> $row The used refresh row presented again.
	 * @return list<int>|null
	 */
	public function refresh_grace_successors( array $row ): ?array {
		global $wpdb;
		if ( ! (int) $row['used'] || (int) $row['grace_used'] || null === $row['used_at'] || time() - (int) $row['used_at'] > self::REFRESH_GRACE ) {
			return null;
		}
		$successors = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'SELECT id, type, used, revoked FROM ' . Schema::tokens_table() . ' WHERE family_id = %s AND id > %d AND type IN (%s, %s)',
			(string) $row['family_id'],
			(int) $row['id'],
			self::ACCESS,
			self::REFRESH
		), ARRAY_A );
		$refresh_seen = false;
		$ids          = array();
		foreach ( $successors as $successor ) {
			if ( self::REFRESH === $successor['type'] ) {
				if ( (int) $successor['used'] || (int) $successor['revoked'] ) {
					return null;
				}
				$refresh_seen = true;
			}
			if ( ! (int) $successor['revoked'] ) {
				$ids[] = (int) $successor['id'];
			}
		}
		return $refresh_seen ? $ids : null;
	}

	/**
	 * Atomically spends the one retry of a rotated refresh token. False when it was spent already
	 * (a second retry, or a concurrent one that got there first): the caller revokes the family.
	 */
	public function claim_grace( int $id ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'UPDATE ' . Schema::tokens_table() . ' SET grace_used = ' . self::GRACE_CLAIMED . ' WHERE id = %d AND used = 1 AND revoked = 0 AND grace_used = 0',
			$id
		) );
	}

	/**
	 * Revokes the successors a grace retry replaces and marks them as such: presenting one of them
	 * later is a reuse signal (the app never received it, so only a copy that leaked can come back).
	 *
	 * @param list<int> $ids
	 */
	public function supersede_rows( array $ids ): void {
		global $wpdb;
		foreach ( $ids as $id ) {
			$wpdb->update( Schema::tokens_table(), array( 'revoked' => 1, 'grace_used' => self::GRACE_SUPERSEDED ), array( 'id' => $id ) );
		}
	}

	/**
	 * Atomically marks a code/refresh row as used. False when somebody else got there first, or the
	 * row is revoked or expired: exactly one caller can ever consume a row.
	 */
	public function consume( int $id ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'UPDATE ' . Schema::tokens_table() . ' SET used = 1, used_at = %d WHERE id = %d AND used = 0 AND revoked = 0 AND expires_at >= %d',
			time(),
			$id,
			time()
		) );
	}

	/** Whether a client row (any source) exists for `$client_id`. */
	public function client_exists( string $client_id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::clients_table() . ' WHERE client_id = %s', $client_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Revokes every token row of `$client_id` (all families, codes included). */
	public function revoke_client( string $client_id ): void {
		global $wpdb;
		$wpdb->update( Schema::tokens_table(), array( 'revoked' => 1 ), array( 'client_id' => $client_id ) );
	}

	/** Revokes every live token row, whatever client it belongs to (even one without a client row). */
	public function revoke_all(): void {
		global $wpdb;
		$wpdb->update( Schema::tokens_table(), array( 'revoked' => 1 ), array( 'revoked' => 0 ) );
	}

	public function revoke_family( string $family_id ): void {
		global $wpdb;
		$wpdb->update( Schema::tokens_table(), array( 'revoked' => 1 ), array( 'family_id' => $family_id ) );
	}

	public function revoke_row( int $id ): void {
		global $wpdb;
		$wpdb->update( Schema::tokens_table(), array( 'revoked' => 1 ), array( 'id' => $id ) );
	}
}
