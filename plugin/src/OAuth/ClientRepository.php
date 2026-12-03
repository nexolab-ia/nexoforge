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
 * Stored CIMD clients are re-checked through `REFRESH_FILTER` every time `find()` reads them, so the
 * resolver can serve them from its cache, refresh them or drop them.
 *
 * `find()` may therefore make the server fetch an attacker-chosen URL: only the authorize page
 * calls it, after the user is logged in and may manage options (Cimd refuses to fetch otherwise).
 * Every other path (token endpoint, anything unauthenticated) uses `find_stored()`.
 *
 * `create()` validates what every source must satisfy: non-empty id, at least one redirect URI,
 * each an absolute http(s) URL (or a private-use scheme) without a fragment. It never overwrites.
 */
final class ClientRepository {

	public const RESOLVE_FILTER = 'nexoforge_oauth_resolve_client';
	public const REFRESH_FILTER = 'nexoforge_oauth_refresh_client';

	/** DCR clients that never got a token are removed after this long. */
	public const UNUSED_DCR_TTL = DAY_IN_SECONDS;

	/** A DCR client younger than this is never evicted (its user may still be on the consent page). */
	public const EVICTION_MIN_AGE = 15 * MINUTE_IN_SECONDS;

	/** Filter: private-use URI schemes without a dot that may be registered (reverse-DNS ones never need listing). */
	public const ALLOWED_SCHEMES_FILTER = 'nexoforge_oauth_allowed_redirect_schemes';

	/**
	 * Default allow-list of dot-less private-use schemes: exact known MCP client schemes. Cursor
	 * registers `cursor://anysphere.cursor-retrieval/oauth/…/callback` (its MCP documentation;
	 * could not be re-verified when this was written, so it is the only entry). Anything else
	 * without a dot has to be added through the filter.
	 */
	public const DEFAULT_ALLOWED_SCHEMES = array( 'cursor' );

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
	 * @param list<string>|null $grant_types Null: Client::DEFAULT_GRANTS.
	 * @return Client|\WP_Error
	 */
	public function create( string $client_id, string $name, array $redirect_uris, string $source, ?array $grant_types = null ) {
		global $wpdb;
		$invalid = self::validate( $client_id, $redirect_uris );
		if ( null !== $invalid ) {
			return $invalid;
		}

		$name   = self::clean_name( $name, $client_id );
		$grants = self::clean_grants( $grant_types );
		$now    = time();
		$ok     = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'INSERT IGNORE INTO ' . Schema::clients_table() . ' (client_id, name, redirect_uris, source, grant_types, created_at) VALUES (%s, %s, %s, %s, %s, %d)',
			$client_id,
			$name,
			(string) wp_json_encode( array_values( $redirect_uris ), JSON_UNESCAPED_SLASHES ),
			substr( $source, 0, 20 ),
			implode( ' ', $grants ),
			$now
		) );
		if ( 1 !== $ok ) {
			return new \WP_Error( 'nexoforge_oauth_client_exists', 'A client with this id already exists.' );
		}
		return new Client( $client_id, $name, array_values( $redirect_uris ), substr( $source, 0, 20 ), $now, null, $grants );
	}

	/**
	 * Replaces the name and redirect URIs of a stored client (CIMD refresh). Same validation as create().
	 *
	 * @param list<string> $redirect_uris
	 * @param list<string>|null $grant_types Null: Client::DEFAULT_GRANTS.
	 * @return Client|\WP_Error
	 */
	public function update( string $client_id, string $name, array $redirect_uris, ?array $grant_types = null ) {
		global $wpdb;
		$invalid = self::validate( $client_id, $redirect_uris );
		if ( null !== $invalid ) {
			return $invalid;
		}
		$name = self::clean_name( $name, $client_id );
		$wpdb->update( Schema::clients_table(), array(
			'name'          => $name,
			'redirect_uris' => (string) wp_json_encode( array_values( $redirect_uris ), JSON_UNESCAPED_SLASHES ),
			'grant_types'   => implode( ' ', self::clean_grants( $grant_types ) ),
		), array( 'client_id' => $client_id ) );
		$client = $this->find_stored( $client_id );
		return $client ?? new \WP_Error( 'nexoforge_oauth_client_missing', 'The client does not exist.' );
	}

	/** Number of stored clients of `$source` that never got a token. */
	public function count_unused( string $source ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::clients_table() . ' WHERE source = %s AND last_used IS NULL', $source ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Deletes up to `$count` of the oldest DCR clients that never got a token (registration is open,
	 * so when the cap is reached the newest registration wins over the stalest one instead of being
	 * refused). A client that may be mid sign-in is never evicted: younger than EVICTION_MIN_AGE, or
	 * with an outstanding (unused, unrevoked, unexpired) authorization code. Tokens of the evicted
	 * clients are revoked with them.
	 *
	 * @return int How many clients were evicted (possibly fewer than `$count`).
	 */
	public function evict_oldest_unused_dcr( int $count ): int {
		global $wpdb;
		if ( $count <= 0 ) {
			return 0;
		}
		$ids = (array) $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'SELECT c.client_id FROM ' . Schema::clients_table() . ' c WHERE c.source = \'dcr\' AND c.last_used IS NULL AND c.created_at <= %d'
			. ' AND NOT EXISTS ( SELECT 1 FROM ' . Schema::tokens_table() . ' t WHERE t.client_id = c.client_id AND t.type = %s AND t.used = 0 AND t.revoked = 0 AND t.expires_at >= %d )'
			. ' ORDER BY c.created_at ASC, c.client_id ASC LIMIT %d',
			time() - self::EVICTION_MIN_AGE,
			TokenStore::CODE,
			time(),
			$count
		) );
		foreach ( $ids as $id ) {
			$this->delete( (string) $id );
		}
		return count( $ids );
	}

	/** Daily cron: DCR clients that never got a token and are older than UNUSED_DCR_TTL. */
	public function purge_unused_dcr(): void {
		global $wpdb;
		$ids = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT client_id FROM ' . Schema::clients_table() . " WHERE source = 'dcr' AND last_used IS NULL AND created_at < %d", time() - self::UNUSED_DCR_TTL ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $ids as $id ) {
			$this->delete( (string) $id );
		}
	}

	public function touch( string $client_id ): void {
		global $wpdb;
		$wpdb->update( Schema::clients_table(), array( 'last_used' => time() ), array( 'client_id' => $client_id ) );
	}

	/** Deletes the client and, in the same operation, revokes every token it was issued. */
	public function delete( string $client_id ): void {
		global $wpdb;
		( new TokenStore() )->revoke_client( $client_id );
		$wpdb->delete( Schema::clients_table(), array( 'client_id' => $client_id ) );
	}

	/**
	 * Redirect URI policy (an allow-list):
	 *  - `https` on any host;
	 *  - `http` only on loopback hosts (localhost, 127.0.0.1, [::1]; RFC 8252 §7.3), since a code
	 *    sent over plain http to a remote host can be read on the network;
	 *  - private-use schemes (RFC 8252 §7.1) only in reverse-DNS form, i.e. with at least one dot
	 *    (`com.example.app:/cb`), or when listed in `nexoforge_oauth_allowed_redirect_schemes`
	 *    (default: DEFAULT_ALLOWED_SCHEMES). Dot-less schemes such as `search-ms`, `ms-msdt` or
	 *    `intent` therefore never qualify by construction; the explicit deny-list below also
	 *    covers the browser-side schemes should a site add one to the filter by mistake.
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
		if ( in_array( $scheme, array( 'javascript', 'data', 'vbscript', 'file', 'blob', 'about', 'ftp', 'ftps', 'ws', 'wss', 'view-source', 'filesystem', 'chrome', 'resource', 'search-ms', 'ms-msdt', 'intent' ), true ) ) {
			return false;
		}
		if ( preg_match( '/^[a-z][a-z0-9-]*(?:\.[a-z0-9-]+)+$/', $scheme ) ) {
			return true;
		}
		$allowed = apply_filters( self::ALLOWED_SCHEMES_FILTER, self::DEFAULT_ALLOWED_SCHEMES );
		return is_array( $allowed ) && in_array( $scheme, array_map( static fn( $s ) => is_string( $s ) ? strtolower( $s ) : '', $allowed ), true );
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

	/**
	 * @param list<string>|null $grants
	 * @return list<string>
	 */
	private static function clean_grants( ?array $grants ): array {
		$clean = null === $grants ? array() : array_values( array_intersect( Client::DEFAULT_GRANTS, $grants ) );
		return array() === $clean ? Client::DEFAULT_GRANTS : $clean;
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
			null === $row['last_used'] ? null : (int) $row['last_used'],
			self::clean_grants( preg_split( '/ +/', trim( (string) ( $row['grant_types'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: null )
		);
	}
}
