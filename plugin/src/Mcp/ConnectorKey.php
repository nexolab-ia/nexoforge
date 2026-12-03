<?php

namespace NexoForge\Mcp;

/**
 * The per-site connector key that authorises MCP clients.
 *
 * Only a SHA-256 hash is stored. The key is a 256-bit random value, so a fast
 * unsalted hash is sufficient (there is nothing to brute-force). The plaintext
 * is returned once by generate() and never stored.
 */
final class ConnectorKey {

	public const HASH_OPTION = 'nexoforge_connector_key_hash';

	/**
	 * Creates a new key, replacing (and so invalidating) any previous one.
	 *
	 * @return string The plaintext key; show it once, it cannot be recovered.
	 */
	public function generate(): string {
		$key = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );

		// Autoload off: the hash is only needed on MCP requests.
		update_option( self::HASH_OPTION, hash( 'sha256', $key ), false );

		return $key;
	}

	public function verify( string $key ): bool {
		$stored = get_option( self::HASH_OPTION, '' );
		if ( '' === $key || ! is_string( $stored ) || '' === $stored ) {
			return false;
		}

		return hash_equals( $stored, hash( 'sha256', $key ) );
	}

	public function revoke(): void {
		delete_option( self::HASH_OPTION );
	}

	public function exists(): bool {
		return '' !== (string) get_option( self::HASH_OPTION, '' );
	}
}
