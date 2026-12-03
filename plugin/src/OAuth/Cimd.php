<?php

namespace NexoForge\OAuth;

/**
 * OAuth Client ID Metadata Documents (draft-ietf-oauth-client-id-metadata-document, used by the
 * MCP authorization spec 2025-11-25): the client_id is an https URL and the document behind it
 * describes the client. Resolving one makes the server fetch an attacker-chosen URL, so every
 * step is defensive:
 *
 *  - URL: https, host, a path, no fragment / userinfo / dot segments / whitespace; ≤190 chars.
 *  - Who: only the authorize page makes the server fetch, and only after the user is logged in
 *    and may manage options (resolve() and refresh() re-check it themselves). The token endpoint
 *    and every unauthenticated path use stored clients only. A host written with a trailing dot is
 *    refused outright.
 *  - Host: IP literals, numeric tricks (decimal/hex/short IPv4), single-label names and
 *    `localhost` are refused; the name is resolved here and the answer pinned for the request
 *    (`CURLOPT_RESOLVE` through `http_api_curl`; the fetch is refused when cURL is not the transport
 *    WordPress will use, since without it the pin cannot be applied) and EVERY address must be public. Loopback, private,
 *    link-local (incl. 169.254.169.254), CGNAT, multicast, reserved, documentation, NAT64, 6to4,
 *    Teredo, ULA and IPv4-mapped forms are refused. WordPress' own `wp_safe_remote_get` check
 *    runs on top. Local development opts out with the `nexoforge_oauth_cimd_allow_private` filter.
 *  - Request: no redirects, ≤5 s, body capped at MAX_BYTES, HTTP 200 + `application/json` only.
 *  - Document: `client_id` equal to the URL, `redirect_uris` valid, public client only (no
 *    secret, `token_endpoint_auth_method` absent or "none", grant/response types lists of strings that include
 *    authorization_code / code; any non-string entry makes the document invalid, as in DCR).
 *  - Rate limit: HOST_LIMIT fetches per host and GLOBAL_LIMIT overall per window; failed fetches count.
 *    Refreshing a client that is already stored only spends the per-host budget, so a flood of new
 *    client_ids cannot keep known clients from refreshing.
 *
 * Caching: a resolved client is stored (source `cimd`) and its freshness is kept in the
 * CACHE_OPTION. `Cache-Control: max-age` is honoured clamped to [5 min, 24 h] (1 h without it).
 * The token endpoint never fetches for a code exchange and refuses (invalid_client) a stored client
 * past its 24 h hard bound (is_past_hard_bound()); a refresh grant whose refresh token is live and
 * the client's own may re-fetch such a client (refresh_for_token()): valid keeps the rotation going,
 * an invalid/missing document removes the client and revokes the family, an unavailable one refuses
 * with invalid_client and revokes nothing. A stale entry is refetched on use; when the fetch is merely unavailable (transport error, 5xx,
 * 429, rate limited) the stored copy is used only while it is younger than 24 h, after which the
 * client is refused. A refetch that returns an invalid or missing document removes the client.
 *
 * Test seams: `pre_http_request` (WordPress), the `nexoforge_oauth_cimd_resolve_host` filter, which
 * receives (null, host) and returns the list of IP addresses to use instead of DNS (no pin then),
 * and seam(), which replaces dns_get_record, gethostbynamel, curl_setopt and the cURL transport
 * probe so the real resolution and pin code can run in tests.
 */
final class Cimd {

	public const MAX_BYTES    = 5120;
	public const TIMEOUT      = 5;
	public const MIN_TTL      = 300;
	public const DEFAULT_TTL  = 3600;
	public const MAX_TTL      = 86400;
	public const HOST_LIMIT   = 10;
	public const HOST_WINDOW  = 600;
	public const GLOBAL_LIMIT = 60;
	public const GLOBAL_WINDOW = 600;

	public const CACHE_OPTION         = 'nexoforge_oauth_cimd_cache';
	public const ALLOW_PRIVATE_FILTER = 'nexoforge_oauth_cimd_allow_private';
	public const RESOLVE_HOST_FILTER  = 'nexoforge_oauth_cimd_resolve_host';

	/** Blocked IPv4 ranges (network, prefix length). */
	private const BLOCKED_V4 = array(
		array( '0.0.0.0', 8 ),
		array( '10.0.0.0', 8 ),
		array( '100.64.0.0', 10 ),
		array( '127.0.0.0', 8 ),
		array( '169.254.0.0', 16 ),
		array( '172.16.0.0', 12 ),
		array( '192.0.0.0', 24 ),
		array( '192.0.2.0', 24 ),
		array( '192.88.99.0', 24 ),
		array( '192.168.0.0', 16 ),
		array( '198.18.0.0', 15 ),
		array( '198.51.100.0', 24 ),
		array( '203.0.113.0', 24 ),
		array( '224.0.0.0', 4 ),
		array( '240.0.0.0', 4 ),
	);

	/** Blocked IPv6 ranges. IPv4-mapped (::ffff:0:0/96) is handled separately. */
	private const BLOCKED_V6 = array(
		array( '::', 96 ),          // unspecified, loopback, IPv4-compatible
		array( '64:ff9b::', 96 ),   // NAT64
		array( '64:ff9b:1::', 48 ), // local-use NAT64
		array( '100::', 64 ),       // discard
		array( '2001::', 32 ),      // Teredo
		array( '2001:db8::', 32 ),  // documentation
		array( '2002::', 16 ),      // 6to4
		array( 'fc00::', 7 ),       // unique local
		array( 'fe80::', 10 ),      // link-local
		array( 'fec0::', 10 ),      // site-local (deprecated)
		array( 'ff00::', 8 ),       // multicast
	);

	/** @var array<string,callable> */
	private static array $seams = array();

	/**
	 * Test seam: replace one of dns_get_record, gethostbynamel, curl_setopt, curl_transport (null
	 * restores it). It can replace SSRF inputs, so it only works when the tests define NEXOFORGE_TESTING
	 * (plugin/tests/bootstrap.php); anywhere else it throws.
	 */
	public static function seam( string $name, ?callable $replacement ): void {
		if ( ! defined( 'NEXOFORGE_TESTING' ) || true !== NEXOFORGE_TESTING ) {
			throw new \LogicException( 'Cimd::seam() is only available in the test suite.' );
		}
		if ( null === $replacement ) {
			unset( self::$seams[ $name ] );
			return;
		}
		self::$seams[ $name ] = $replacement;
	}

	public static function reset_seams(): void {
		if ( ! defined( 'NEXOFORGE_TESTING' ) || true !== NEXOFORGE_TESTING ) {
			return;
		}
		self::$seams = array();
	}

	/** True when the current user may make the server fetch a client metadata document. */
	private static function may_fetch(): bool {
		return is_user_logged_in() && current_user_can( 'manage_options' );
	}

	/** Whether `$client_id` is an https URL that could be a CIMD client_id (no network use). */
	public static function is_client_id_url( string $client_id ): bool {
		return str_starts_with( strtolower( $client_id ), 'https://' ) && null !== self::parse_url( $client_id );
	}

	public function register(): void {
		add_filter( ClientRepository::RESOLVE_FILTER, array( $this, 'resolve' ), 10, 2 );
		add_filter( ClientRepository::REFRESH_FILTER, array( $this, 'refresh' ), 10, 1 );
	}

	// -- Entry points (filters) -------------------------------------------------------------------

	/**
	 * `nexoforge_oauth_resolve_client`: an unknown client_id. Returns the new Client or the incoming value.
	 *
	 * @param mixed $client
	 * @return mixed
	 */
	public function resolve( $client, string $client_id ) {
		if ( $client instanceof Client || ! self::is_client_id_url( $client_id ) || ! self::may_fetch() ) {
			return $client;
		}
		$result = $this->fetch( $client_id, false );
		if ( 'ok' !== $result['status'] ) {
			return $client;
		}
		return $this->store( $client_id, $result, null ) ?? $client;
	}

	/**
	 * `nexoforge_oauth_refresh_client`: a stored CIMD client is being read. Serves it from the
	 * cache, refreshes it, or returns null to refuse it.
	 *
	 * @param mixed $client
	 * @return mixed
	 */
	public function refresh( $client ) {
		if ( ! $client instanceof Client || 'cimd' !== $client->source ) {
			return $client;
		}
		$key   = self::cache_key( $client->client_id );
		$cache = self::cache();
		$entry = $cache[ $key ] ?? null;
		$now   = time();
		if ( null !== $entry && $now < (int) $entry['fresh_until'] ) {
			return $client;
		}
		if ( ! self::may_fetch() ) {
			return $client; // Stored copy only: nobody who may not make us fetch gets a fetch.
		}
		$hard_until = null !== $entry ? (int) $entry['hard_until'] : $client->created_at + self::MAX_TTL;

		$result = $this->fetch( $client->client_id, true );
		if ( 'ok' === $result['status'] ) {
			$stored = $this->store( $client->client_id, $result, $client );
			if ( null !== $stored ) {
				return $stored;
			}
		} elseif ( 'unavailable' === $result['status'] && $now < $hard_until ) {
			return $client;
		}

		( new ClientRepository() )->delete( $client->client_id );
		self::forget( $key );
		return null;
	}

	/**
	 * Re-fetches a stored CIMD client on behalf of a caller that proved itself by presenting a live
	 * refresh token of that client (the token endpoint, after validating it). Same fetch rules as
	 * refresh(): SSRF checks and the per-host bucket, never the global one.
	 *
	 * @return string 'ok' (stored copy updated), 'invalid' (document invalid or gone: the client is
	 *                deleted, which revokes its tokens) or 'unavailable' (nothing changed; retry later).
	 */
	public function refresh_for_token( Client $client ): string {
		if ( 'cimd' !== $client->source ) {
			return 'ok';
		}
		$result = $this->fetch( $client->client_id, true );
		if ( 'unavailable' === $result['status'] ) {
			return 'unavailable';
		}
		if ( 'ok' === $result['status'] && null !== $this->store( $client->client_id, $result, $client ) ) {
			return 'ok';
		}
		( new ClientRepository() )->delete( $client->client_id );
		self::forget( self::cache_key( $client->client_id ) );
		return 'invalid';
	}

	/**
	 * True when a stored CIMD client is past its hard bound (24 h since it was last fetched, or since
	 * it was created when there is no cache entry): it may no longer be used, not even from the
	 * stored copy. No fetch happens here; the token endpoint uses it to refuse such clients.
	 */
	public static function is_past_hard_bound( Client $client ): bool {
		if ( 'cimd' !== $client->source ) {
			return false;
		}
		$entry = self::cache()[ self::cache_key( $client->client_id ) ] ?? null;
		$hard  = null !== $entry ? (int) $entry['hard_until'] : $client->created_at + self::MAX_TTL;
		return $hard < time();
	}

	/** Daily cron: drops CIMD clients (and cache entries) that are beyond their hard bound. */
	public static function purge(): void {
		global $wpdb;
		$now   = time();
		$cache = self::cache();
		$repo  = new ClientRepository();
		$rows  = (array) $wpdb->get_results( 'SELECT client_id, created_at FROM ' . Schema::clients_table() . " WHERE source = 'cimd'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$alive = array();
		foreach ( $rows as $row ) {
			$key        = self::cache_key( (string) $row['client_id'] );
			$hard_until = isset( $cache[ $key ] ) ? (int) $cache[ $key ]['hard_until'] : (int) $row['created_at'] + self::MAX_TTL;
			if ( $hard_until < $now ) {
				$repo->delete( (string) $row['client_id'] );
			} else {
				$alive[ $key ] = true;
			}
		}
		self::save_cache( array_intersect_key( $cache, $alive ) );
	}

	// -- Fetch ------------------------------------------------------------------------------------

	/**
	 * @param bool $refresh True for a client that is already stored (exempt from the global budget).
	 * @return array{status:string,document?:array<string,mixed>,ttl?:int}
	 *         status: ok | invalid (refuse for good) | unavailable (maybe temporary).
	 */
	private function fetch( string $url, bool $refresh ): array {
		$parts = self::parse_url( $url );
		if ( null === $parts ) {
			return array( 'status' => 'invalid' );
		}
		$host          = $parts['host'];
		$allow_private = (bool) apply_filters( self::ALLOW_PRIVATE_FILTER, false );

		if ( ! $allow_private && ! self::host_syntax_is_public( $host ) ) {
			return array( 'status' => 'invalid' );
		}
		if ( RateLimiter::hit( 'cimd_host_' . $host, self::HOST_LIMIT, self::HOST_WINDOW ) > 0
			|| ( ! $refresh && RateLimiter::hit( 'cimd_all', self::GLOBAL_LIMIT, self::GLOBAL_WINDOW ) > 0 ) ) {
			return array( 'status' => 'unavailable' );
		}

		$pin = null;
		if ( ! $allow_private ) {
			$ips = apply_filters( self::RESOLVE_HOST_FILTER, null, $host );
			if ( ! is_array( $ips ) && false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
				$ips = array( trim( $host, '[]' ) );
			}
			if ( ! is_array( $ips ) ) {
				$ips = self::dns( $host );
				$pin = $ips;
			}
			if ( array() === $ips ) {
				return array( 'status' => 'unavailable' );
			}
			foreach ( $ips as $ip ) {
				if ( ! is_string( $ip ) || ! self::is_public_ip( $ip ) ) {
					return array( 'status' => 'invalid' );
				}
			}
			// The pin is what stops WordPress/cURL from resolving the name again to something else
			// (DNS rebinding). Without cURL there is no pin, so there is no safe fetch.
			if ( null !== $pin && ! self::curl_is_the_transport() ) {
				return array( 'status' => 'unavailable' );
			}
		}

		$args = array(
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'limit_response_size' => self::MAX_BYTES + 1,
			'reject_unsafe_urls'  => ! $allow_private,
			'user-agent'          => 'NexoForge/' . ( defined( 'NEXOFORGE_VERSION' ) ? NEXOFORGE_VERSION : '1' ) . '; OAuth client metadata fetch',
			'headers'             => array( 'Accept' => 'application/json' ),
		);

		$pinner = null;
		if ( null !== $pin && array() !== $pin ) {
			$pinner = self::pin_hook( $host, $parts['port'], $pin );
			add_action( 'http_api_curl', $pinner );
		}
		try {
			$response = $allow_private ? wp_remote_get( $url, $args ) : wp_safe_remote_get( $url, $args );
		} finally {
			if ( null !== $pinner ) {
				remove_action( 'http_api_curl', $pinner );
			}
		}

		if ( is_wp_error( $response ) ) {
			return array( 'status' => 'unavailable' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 500 || 429 === $code || 408 === $code ) {
			return array( 'status' => 'unavailable' );
		}
		if ( 200 !== $code ) {
			return array( 'status' => 'invalid' );
		}
		$type = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( 'application/json' !== $type || strlen( $body ) > self::MAX_BYTES ) {
			return array( 'status' => 'invalid' );
		}
		$document = json_decode( $body, true );
		if ( ! is_array( $document ) || array() === $document || array_is_list( $document ) ) {
			return array( 'status' => 'invalid' );
		}
		if ( null === self::check_document( $document, $url ) ) {
			return array( 'status' => 'invalid' );
		}
		return array(
			'status'   => 'ok',
			'document' => $document,
			'ttl'      => self::ttl_from_cache_control( (string) wp_remote_retrieve_header( $response, 'cache-control' ) ),
		);
	}

	/**
	 * The `http_api_curl` callback that makes cURL connect to the validated addresses only
	 * (`CURLOPT_RESOLVE` entry `host:port:addr1,addr2`, IPv6 in brackets).
	 *
	 * @param list<string> $ips
	 */
	public static function pin_hook( string $host, int $port, array $ips ): \Closure {
		return static function ( $handle ) use ( $host, $port, $ips ): void {
			$addresses = array_map( static fn( $ip ) => str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip, $ips );
			if ( $handle instanceof \CurlHandle || is_resource( $handle ) ) {
				$setopt = self::$seams['curl_setopt'] ?? 'curl_setopt';
				$setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . implode( ',', $addresses ) ) );
			}
		};
	}

	/** True when WordPress (Requests) will make its HTTP requests with cURL, the only transport that can be pinned. */
	private static function curl_is_the_transport(): bool {
		if ( isset( self::$seams['curl_transport'] ) ) {
			return (bool) ( self::$seams['curl_transport'] )();
		}
		if ( ! function_exists( 'curl_init' ) ) {
			return false;
		}
		// Requests tries cURL first and uses it whenever its test passes.
		if ( class_exists( '\WpOrg\Requests\Transport\Curl' ) ) {
			return \WpOrg\Requests\Transport\Curl::test( array( \WpOrg\Requests\Capability::SSL => true ) );
		}
		return class_exists( 'WP_Http_Curl' ) && \WP_Http_Curl::test( array( 'ssl' => true ) );
	}

	/**
	 * Name, redirect URIs and grant types of a document that follows the rules, or null.
	 * `grant_types` absent means Client::DEFAULT_GRANTS (authorization_code + refresh_token): CIMD
	 * clients are public clients that typically refresh, and RFC 7591's authorization_code-only
	 * default would silently strip them of refresh tokens.
	 *
	 * @param array<string,mixed> $d
	 * @return array{name:string,redirect_uris:list<string>,grant_types:list<string>}|null
	 */
	private static function check_document( array $d, string $url ): ?array {
		if ( ( $d['client_id'] ?? null ) !== $url ) {
			return null;
		}
		if ( array_key_exists( 'token_endpoint_auth_method', $d ) && 'none' !== $d['token_endpoint_auth_method'] ) {
			return null;
		}
		if ( array_key_exists( 'client_secret', $d ) || array_key_exists( 'client_secret_expires_at', $d ) ) {
			return null;
		}
		// Clients may declare grant or response types this server does not support (Claude's
		// document lists the jwt-bearer grant): ignore those, but the document must at least allow
		// the authorization code flow. Only supported grants are stored (see the return below).
		foreach ( array( 'grant_types' => 'authorization_code', 'response_types' => 'code' ) as $field => $required ) {
			if ( ! array_key_exists( $field, $d ) ) {
				continue;
			}
			// A list with any non-string entry is a malformed document (DCR refuses it the same way).
			if ( ! is_array( $d[ $field ] ) || ! array_is_list( $d[ $field ] ) || array_filter( $d[ $field ], static fn( $v ) => ! is_string( $v ) ) || ! in_array( $required, $d[ $field ], true ) ) {
				return null;
			}
		}
		$uris = $d['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || array() === $uris || ! array_is_list( $uris ) || count( $uris ) > 10 || array_filter( $uris, static fn( $u ) => ! is_string( $u ) ) ) {
			return null;
		}
		if ( array_key_exists( 'client_name', $d ) && ! is_string( $d['client_name'] ) ) {
			return null;
		}
		$name = isset( $d['client_name'] ) ? mb_substr( sanitize_text_field( $d['client_name'] ), 0, 100 ) : '';
		return array(
			'name'          => $name,
			'redirect_uris' => array_values( $uris ),
			'grant_types'   => array_key_exists( 'grant_types', $d ) ? array_values( array_intersect( Client::DEFAULT_GRANTS, $d['grant_types'] ) ) : Client::DEFAULT_GRANTS,
		);
	}

	/**
	 * Creates or updates the stored client from a fetched document and records its cache entry.
	 *
	 * @param array{status:string,document?:array<string,mixed>,ttl?:int} $result
	 */
	private function store( string $url, array $result, ?Client $existing ): ?Client {
		$checked = self::check_document( $result['document'] ?? array(), $url );
		if ( null === $checked ) {
			return null;
		}
		$name = '' === $checked['name'] ? (string) self::parse_url( $url )['host'] : $checked['name'];
		$repo = new ClientRepository();

		if ( null === $existing ) {
			$client = $repo->create( $url, $name, $checked['redirect_uris'], 'cimd', $checked['grant_types'] );
			if ( is_wp_error( $client ) ) {
				// Someone else stored it between our read and write: serve what is there.
				$client = $repo->find_stored( $url );
				if ( null === $client || 'cimd' !== $client->source ) {
					return null;
				}
			}
		} else {
			$client = $repo->update( $url, $name, $checked['redirect_uris'], $checked['grant_types'] );
			if ( is_wp_error( $client ) ) {
				return null;
			}
		}

		$now   = time();
		$cache = self::cache();
		$cache[ self::cache_key( $url ) ] = array(
			'fetched_at'  => $now,
			'fresh_until' => $now + (int) ( $result['ttl'] ?? self::DEFAULT_TTL ),
			'hard_until'  => $now + self::MAX_TTL,
		);
		self::save_cache( $cache );
		return $client;
	}

	// -- Cache ------------------------------------------------------------------------------------

	/** Freshness lifetime from a Cache-Control header, clamped to [MIN_TTL, MAX_TTL]. */
	public static function ttl_from_cache_control( string $header ): int {
		$ttl = self::DEFAULT_TTL;
		foreach ( explode( ',', strtolower( $header ) ) as $directive ) {
			$directive = trim( $directive );
			if ( 'no-store' === $directive || 'no-cache' === $directive ) {
				return self::MIN_TTL;
			}
			if ( preg_match( '/^max-age\s*=\s*"?(\d{1,10})"?$/', $directive, $m ) ) {
				$ttl = (int) $m[1];
			}
		}
		return max( self::MIN_TTL, min( self::MAX_TTL, $ttl ) );
	}

	private static function cache_key( string $url ): string {
		return md5( $url );
	}

	/** @return array<string,array{fetched_at:int,fresh_until:int,hard_until:int}> */
	private static function cache(): array {
		$cache = get_option( self::CACHE_OPTION, array() );
		return is_array( $cache ) ? $cache : array();
	}

	/** @param array<string,mixed> $cache */
	private static function save_cache( array $cache ): void {
		if ( array() === $cache ) {
			delete_option( self::CACHE_OPTION );
			return;
		}
		update_option( self::CACHE_OPTION, $cache, false );
	}

	private static function forget( string $key ): void {
		$cache = self::cache();
		unset( $cache[ $key ] );
		self::save_cache( $cache );
	}

	// -- URL and address rules ---------------------------------------------------------------------

	/**
	 * Validates the client_id URL. Null when it is not an acceptable CIMD URL.
	 *
	 * @return array{host:string,port:int,path:string}|null
	 */
	public static function parse_url( string $url ): ?array {
		if ( strlen( $url ) > 190 || preg_match( '/[\x00-\x20\x7f#\\\\]/', $url ) || ! str_starts_with( $url, 'https://' ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		// `https://host@evil/` style tricks and empty authorities.
		$authority = explode( '/', substr( $url, 8 ), 2 )[0];
		if ( str_contains( $authority, '@' ) ) {
			return null;
		}
		$path = (string) ( $parts['path'] ?? '' );
		if ( '' === trim( $path, '/' ) ) {
			return null;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			$decoded = strtolower( str_replace( '%2e', '.', strtolower( $segment ) ) );
			if ( '.' === $decoded || '..' === $decoded ) {
				return null;
			}
		}
		// `host.` and `host` are the same name to a resolver but different strings to everything
		// else (rate-limit keys, the pin, the identity shown to the user): refuse the dotted form.
		if ( str_ends_with( (string) $parts['host'], '.' ) ) {
			return null;
		}
		return array(
			'host' => strtolower( (string) $parts['host'] ),
			'port' => (int) ( $parts['port'] ?? 443 ),
			'path' => $path,
		);
	}

	/** Host forms that are refused before any DNS: IP literals in private space, numeric tricks, local names. */
	private static function host_syntax_is_public( string $host ): bool {
		$bare = trim( $host, '[]' );
		if ( str_starts_with( $host, '[' ) || false !== filter_var( $bare, FILTER_VALIDATE_IP ) ) {
			return self::is_public_ip( $bare );
		}
		// 2130706433, 0x7f000001, 127.1, 0177.0.0.1: resolvers turn these into IPv4 addresses.
		$numeric = true;
		foreach ( explode( '.', $host ) as $label ) {
			$numeric = $numeric && (bool) preg_match( '/^(0x[0-9a-f]*|[0-9]+)$/', $label );
		}
		if ( $numeric ) {
			return false;
		}
		if ( ! str_contains( $host, '.' ) || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return false;
		}
		return true;
	}

	/** @return list<string> */
	public static function dns( string $host ): array {
		$ips     = array();
		$lookup  = self::$seams['dns_get_record'] ?? ( function_exists( 'dns_get_record' ) ? 'dns_get_record' : null );
		$records = null !== $lookup ? @$lookup( $host, DNS_A | DNS_AAAA ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( is_array( $records ) ? $records : array() as $record ) {
			if ( isset( $record['ip'] ) ) {
				$ips[] = (string) $record['ip'];
			} elseif ( isset( $record['ipv6'] ) ) {
				$ips[] = (string) $record['ipv6'];
			}
		}
		if ( array() === $ips ) {
			$byname = self::$seams['gethostbynamel'] ?? 'gethostbynamel';
			$v4     = @$byname( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$ips = is_array( $v4 ) ? $v4 : array();
		}
		return array_values( array_unique( $ips ) );
	}

	/** True only for a globally routable unicast address. Anything unparsable is not public. */
	public static function is_public_ip( string $ip ): bool {
		$bin = @inet_pton( trim( $ip, '[]' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bin ) {
			return false;
		}
		if ( 4 === strlen( $bin ) ) {
			return ! self::in_ranges( $bin, self::BLOCKED_V4 );
		}
		// IPv4-mapped: judge the embedded IPv4 address.
		if ( str_starts_with( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return ! self::in_ranges( substr( $bin, 12 ), self::BLOCKED_V4 );
		}
		return ! self::in_ranges( $bin, self::BLOCKED_V6 );
	}

	/** @param list<array{string,int}> $ranges */
	private static function in_ranges( string $bin, array $ranges ): bool {
		foreach ( $ranges as list( $network, $bits ) ) {
			$net   = inet_pton( $network );
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;
			if ( substr( $bin, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
				continue;
			}
			if ( 0 === $rest ) {
				return true;
			}
			$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
			if ( ( ord( $bin[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}
		return false;
	}
}
