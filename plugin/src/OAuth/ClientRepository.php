<?php

namespace NexoForge\OAuth;

/**
 * Where OAuth clients live. T11b only reads and writes through here; T11c plugs in:
 *
 *  - DCR (`register` endpoint): call `create( $id, $name, $redirect_uris, 'dcr' )`.
 *  - CIMD: hook the `nexoforge_oauth_resolve_client` filter. `find()` calls it when the id is not
 *    stored; the callback fetches/validates the metadata document and returns the Client it
 *    stored with `create( $url, $name, $uris, 'cimd' )` (or the incoming null to refuse).
 *
 * Stored CIMD clients are re-checked through `REFRESH_FILTER` every time they are read, so the
 * resolver can serve them from its cache, refresh them or drop them.
 *
 * `create()` validates what every source must satisfy: non-empty id, at least one redirect URI,
 * each an absolute http(s) URL (or a private-use scheme) without a fragment. It never overwrites.
 */
final class ClientRepository {

	public const RESOLVE_FILTER = 'nexoforge_oauth_resolve_client';
	public const REFRESH_FILTER = 'nexoforge_oauth_refresh_client';

	/** DCR clients that never got a token are removed after this long. */
	public const UNUSED_DCR_TTL = 30 * DAY_IN_SECONDS;

	public function find( string $client_id ): ?Client {
		$stored = $this->find_stored( $client_id );
		if ( null !== $stored ) {
			if ( 'cimd' !== $stored->source ) {
				return $stored;
			}
			$refreshed = apply_filters( self::REFRESH_FILTER, $stored );
			return $refreshed instanceof Client && $refreshed->client_id === $client_id ? $refreshed : null;
		}
		if ( '' === $client_id || strlen( $client_id ) > 190 ) {
			return null;
		}

		$resolved = apply_filters( self::RESOLVE_FILTER, null, $client_id );
		return $resolved instanceof Client && $resolved->client_id === $client_id ? $resolved : null;
	}

	/** The stored row only: no resolving, no refreshing. */
	public function find_stored( string $client_id ): ?Client {
		if ( '' === $client_id || strlen( $client_id ) > 190 ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::clients_table() . ' WHERE client_id = %s', $client_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * @param list<string> $redirect_uris
	 * @return Client|\WP_Error
	 */
	public function create( string $client_id, string $name, array $redirect_uris, string $source ) {
		global $wpdb;
		$invalid = self::validate( $client_id, $redirect_uris );
		if ( null !== $invalid ) {
			return $invalid;
		}

		$name = self::clean_name( $name, $client_id );
		$now  = time();
		$ok   = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'INSERT IGNORE INTO ' . Schema::clients_table() . ' (client_id, name, redirect_uris, source, created_at) VALUES (%s, %s, %s, %s, %d)',
			$client_id,
			$name,
			(string) wp_json_encode( array_values( $redirect_uris ), JSON_UNESCAPED_SLASHES ),
			substr( $source, 0, 20 ),
			$now
		) );
		if ( 1 !== $ok ) {
			return new \WP_Error( 'nexoforge_oauth_client_exists', 'A client with this id already exists.' );
		}
		return new Client( $client_id, $name, array_values( $redirect_uris ), substr( $source, 0, 20 ), $now );
	}

	/**
	 * Replaces the name and redirect URIs of a stored client (CIMD refresh). Same validation as create().
	 *
	 * @param list<string> $redirect_uris
	 * @return Client|\WP_Error
	 */
	public function update( string $client_id, string $name, array $redirect_uris ) {
		global $wpdb;
		$invalid = self::validate( $client_id, $redirect_uris );
		if ( null !== $invalid ) {
			return $invalid;
		}
		$name = self::clean_name( $name, $client_id );
		$wpdb->update( Schema::clients_table(), array(
			'name'          => $name,
			'redirect_uris' => (string) wp_json_encode( array_values( $redirect_uris ), JSON_UNESCAPED_SLASHES ),
		), array( 'client_id' => $client_id ) );
		$client = $this->find_stored( $client_id );
		return $client ?? new \WP_Error( 'nexoforge_oauth_client_missing', 'The client does not exist.' );
	}

	/** Number of stored clients of `$source` that never got a token. */
	public function count_unused( string $source ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::clients_table() . ' WHERE source = %s AND last_used IS NULL', $source ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Daily cron: DCR clients that never got a token and are older than UNUSED_DCR_TTL. */
	public function purge_unused_dcr(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::clients_table() . " WHERE source = 'dcr' AND last_used IS NULL AND created_at < %d", time() - self::UNUSED_DCR_TTL ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function touch( string $client_id ): void {
		global $wpdb;
		$wpdb->update( Schema::clients_table(), array( 'last_used' => time() ), array( 'client_id' => $client_id ) );
	}

	public function delete( string $client_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::clients_table(), array( 'client_id' => $client_id ) );
	}

	/**
	 * Redirect URI policy:
	 *  - `https` on any host;
	 *  - `http` only on loopback hosts (localhost, 127.0.0.1, [::1]; RFC 8252 §7.3), since a code
	 *    sent over plain http to a remote host can be read on the network;
	 *  - private-use schemes (`cursor://…`, `com.example.app:/cb`; RFC 8252 §7.1) because native
	 *    apps register them, EXCEPT schemes a browser or OS treats as active content or a
	 *    different protocol (javascript, data, vbscript, file, blob, about, ftp, ws, wss, view-source…).
	 *    The user still sees the host/scheme on the consent page before anything is sent.
	 * No fragment, no embedded credentials, no whitespace/backslashes.
	 */
	public static function is_valid_redirect_uri( string $uri ): bool {
		if ( '' === $uri || strlen( $uri ) > 2000 || preg_match( '/[\x00-\x20\x7f#\\\\]/', $uri ) ) {
			return false;
		}
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return ! empty( $parts['host'] );
		}
		if ( 'http' === $scheme ) {
			return in_array( strtolower( (string) ( $parts['host'] ?? '' ) ), array( 'localhost', '127.0.0.1', '[::1]' ), true );
		}
		if ( in_array( $scheme, array( 'javascript', 'data', 'vbscript', 'file', 'blob', 'about', 'ftp', 'ftps', 'ws', 'wss', 'view-source', 'filesystem', 'chrome', 'resource' ), true ) ) {
			return false;
		}
		return (bool) preg_match( '/^[a-z][a-z0-9+.-]*$/', $scheme );
	}

	/** @param list<string> $redirect_uris */
	private static function validate( string $client_id, array $redirect_uris ): ?\WP_Error {
		if ( '' === $client_id || strlen( $client_id ) > 190 ) {
			return new \WP_Error( 'nexoforge_oauth_client_id', 'Invalid client_id.' );
		}
		if ( array() === $redirect_uris ) {
			return new \WP_Error( 'nexoforge_oauth_redirect_uris', 'At least one redirect URI is required.' );
		}
		foreach ( $redirect_uris as $uri ) {
			if ( ! is_string( $uri ) || ! self::is_valid_redirect_uri( $uri ) ) {
				return new \WP_Error( 'nexoforge_oauth_redirect_uris', 'Invalid redirect URI.' );
			}
		}
		return null;
	}

	private static function clean_name( string $name, string $fallback ): string {
		return '' === trim( $name ) ? $fallback : mb_substr( trim( wp_strip_all_tags( $name ) ), 0, 100 );
	}

	/** @param array<string,mixed> $row */
	private function hydrate( array $row ): Client {
		$uris = json_decode( (string) $row['redirect_uris'], true );
		$uris = is_array( $uris ) ? array_values( array_filter( $uris, 'is_string' ) ) : array();
		return new Client(
			(string) $row['client_id'],
			(string) $row['name'],
			$uris,
			(string) $row['source'],
			(int) $row['created_at'],
			null === $row['last_used'] ? null : (int) $row['last_used']
		);
	}
}
