<?php

namespace NexoForge\OAuth;

/**
 * Authorization codes, access tokens and refresh tokens. Plaintext values are returned once by
 * the issue_* methods; only their sha256 hashes are stored (they are 256-bit random values, so a
 * fast unsalted hash is enough: there is nothing to brute-force).
 */
final class TokenStore {

	public const CODE    = 'code';
	public const ACCESS  = 'access';
	public const REFRESH = 'refresh';

	public const CODE_TTL    = 60;
	public const ACCESS_TTL  = HOUR_IN_SECONDS;
	public const REFRESH_TTL = 30 * DAY_IN_SECONDS;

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

	/** A valid access token row (right type, unexpired, unrevoked, bound to the MCP endpoint), or null. */
	public function find_active_access( string $plain ): ?array {
		$row = $this->find( $plain, self::ACCESS );
		if ( null === $row || (int) $row['revoked'] || (int) $row['expires_at'] < time() ) {
			return null;
		}
		return hash_equals( Endpoints::resource(), (string) $row['resource'] ) ? $row : null;
	}

	/**
	 * Atomically marks a code/refresh row as used. False when somebody else got there first, or the
	 * row is revoked or expired: exactly one caller can ever consume a row.
	 */
	public function consume( int $id ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'UPDATE ' . Schema::tokens_table() . ' SET used = 1 WHERE id = %d AND used = 0 AND revoked = 0 AND expires_at >= %d',
			$id,
			time()
		) );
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
