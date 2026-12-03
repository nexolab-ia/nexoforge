<?php

namespace NexoForge\OAuth;

use NexoForge\Mcp\Server;

/**
 * Dynamic Client Registration (RFC 7591) at POST `nexoforge/oauth/register`.
 *
 * The MCP authorization spec deprecates DCR as of 2026-07-28 in favour of Client ID Metadata
 * Documents (see Cimd); it stays for clients that do not support CIMD yet.
 *
 * Public clients only: `token_endpoint_auth_method` is "none" (the default), grant types are a
 * subset of authorization_code / refresh_token and response types a subset of code. Both fields must
 * be lists of strings (a non-string entry is invalid_client_metadata; Cimd refuses such a document too). The endpoint
 * is unauthenticated by design, so it is rate limited per IPv4 address / IPv6 /64 prefix and the number of registered clients
 * that never got a token is capped (the oldest are evicted to make room, but never one younger than
 * ClientRepository::EVICTION_MIN_AGE or with an outstanding authorization code: when none can be evicted the
 * answer is 503 temporarily_unavailable + Retry-After); those are purged after 24 hours
 * (ClientRepository::purge_unused_dcr). Each attempt (accepted or not) counts against that limit.
 * The address is ClientIp::resolve(): REMOTE_ADDR, or CF-Connecting-IP behind Cloudflare; behind any
 * other reverse proxy that does not restore the client address, all callers share one budget unless
 * the `nexoforge_oauth_client_ip` filter supplies it.
 */
final class Registration {

	public const ROUTE        = '/nexoforge/oauth/register';
	public const IP_LIMIT     = 10;
	public const IP_WINDOW    = HOUR_IN_SECONDS;
	public const UNUSED_CAP   = 200;
	public const NAME_MAX     = 100;
	public const RETRY_AFTER  = 60;
	public const MAX_REDIRECT_URIS = 10;

	private const GRANT_TYPES    = array( 'authorization_code', 'refresh_token' );
	private const RESPONSE_TYPES = array( 'code' );

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'reject_unparsable_body' ), 10, 3 );
	}

	public function register_routes(): void {
		register_rest_route( Server::NAMESPACE, '/oauth/register', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'register_client' ),
			// Public by design (RFC 7591 open registration); abuse is bounded by the limits above.
			'permission_callback' => '__return_true',
		) );
	}

	/**
	 * WordPress answers a malformed JSON body with its own `rest_invalid_json` error before our
	 * callback runs; this endpoint must speak RFC 7591 (and count the attempt), so that case is
	 * handed to the callback, which rejects it.
	 *
	 * @param mixed $result
	 * @return mixed
	 */
	public function reject_unparsable_body( $result, $server = null, $request = null ) {
		if ( null !== $result || ! $request instanceof \WP_REST_Request || self::ROUTE !== $request->get_route() || 'POST' !== $request->get_method() ) {
			return $result;
		}
		json_decode( $request->get_body() );
		return JSON_ERROR_NONE === json_last_error() ? $result : $this->register_client( $request );
	}

	public function register_client( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			$retry = RateLimiter::hit( 'dcr_ip_' . self::bucket( ClientIp::resolve() ), self::IP_LIMIT, self::IP_WINDOW );
			if ( $retry > 0 ) {
				$response = $this->error( 'temporarily_unavailable', 'Too many registrations from this address. Try again later.', 429 );
				$response->header( 'Retry-After', (string) $retry );
				return $response;
			}

			$body = self::body( $request );
			if ( null === $body ) {
				return $this->error( 'invalid_client_metadata', 'The request body must be a JSON object.' );
			}

			$uris = $body['redirect_uris'] ?? null;
			if ( ! is_array( $uris ) || ! array_is_list( $uris ) || array() === $uris ) {
				return $this->error( 'invalid_redirect_uri', 'redirect_uris must be a non-empty array of URIs.' );
			}
			if ( count( $uris ) > self::MAX_REDIRECT_URIS ) {
				return $this->error( 'invalid_redirect_uri', 'At most ' . self::MAX_REDIRECT_URIS . ' redirect URIs are allowed.' );
			}
			foreach ( $uris as $uri ) {
				if ( ! is_string( $uri ) || ! ClientRepository::is_valid_redirect_uri( $uri ) ) {
					return $this->error( 'invalid_redirect_uri', 'Every redirect URI must be https, http on loopback, or a reverse-DNS private-use scheme such as com.example.app:/cb, without a fragment.' );
				}
			}
			$uris = array_values( array_unique( $uris ) );

			if ( array_key_exists( 'token_endpoint_auth_method', $body ) && 'none' !== $body['token_endpoint_auth_method'] ) {
				return $this->error( 'invalid_client_metadata', 'Only public clients are supported: token_endpoint_auth_method must be "none".' );
			}
			$grants = $this->supported( $body, 'grant_types', self::GRANT_TYPES, 'authorization_code' );
			if ( null === $grants ) {
				return $this->error( 'invalid_client_metadata', 'grant_types must be a list of strings that includes authorization_code.' );
			}
			$responses = $this->supported( $body, 'response_types', self::RESPONSE_TYPES, 'code' );
			if ( null === $responses ) {
				return $this->error( 'invalid_client_metadata', 'response_types must be a list of strings that includes code.' );
			}
			if ( array_key_exists( 'client_name', $body ) && ! is_string( $body['client_name'] ) ) {
				return $this->error( 'invalid_client_metadata', 'client_name must be a string.' );
			}
			$name = mb_substr( sanitize_text_field( (string) ( $body['client_name'] ?? '' ) ), 0, self::NAME_MAX );
			if ( '' === $name ) {
				$name = __( 'Unnamed app', 'nexoforge' );
			}

			// At the cap the stalest never-used registration makes room: refusing instead would let one
			// patient attacker keep every real client from registering. Not atomic (two requests can both
			// pass the count): the cap is a bound, and an overshoot is evicted by the next registration.
			$repo   = new ClientRepository();
			$unused = $repo->count_unused( 'dcr' );
			if ( $unused >= self::UNUSED_CAP ) {
				$evicted = $repo->evict_oldest_unused_dcr( $unused - self::UNUSED_CAP + 1 );
				if ( $unused - $evicted >= self::UNUSED_CAP ) {
					// Everything left is young or mid sign-in: refuse rather than break somebody's flow.
					$response = $this->error( 'temporarily_unavailable', 'Too many registrations are in progress. Try again later.', 503 );
					$response->header( 'Retry-After', (string) self::RETRY_AFTER );
					return $response;
				}
			}

			$client = $repo->create( self::new_client_id(), $name, $uris, 'dcr', $grants );
			if ( is_wp_error( $client ) ) {
				if ( 'nexoforge_oauth_redirect_uris' === $client->get_error_code() ) {
					return $this->error( 'invalid_redirect_uri', 'A redirect URI is not acceptable.' );
				}
				throw new \RuntimeException( $client->get_error_message() );
			}

			return $this->respond( array(
				'client_id'                  => $client->client_id,
				'client_id_issued_at'        => $client->created_at,
				'client_name'                => $client->name,
				'redirect_uris'              => $client->redirect_uris,
				'grant_types'                => $grants,
				'response_types'             => $responses,
				'token_endpoint_auth_method' => 'none',
			), 201 );
		} catch ( \Throwable $e ) {
			error_log( 'NexoForge: OAuth registration failed internally: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return $this->error( 'server_error', 'The client could not be registered.', 500 );
		}
	}

	/**
	 * The rate-limit key of an address: an IPv4 address itself, or the /64 prefix of an IPv6 one (a
	 * single subscriber is routinely handed a whole /64, so per-address keys would be free to rotate).
	 * IPv4-mapped IPv6 addresses count as the IPv4 address.
	 */
	public static function bucket( string $ip ): string {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bin || 16 !== strlen( $bin ) ) {
			return $ip;
		}
		if ( str_starts_with( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $bin, 12 ) );
		}
		return (string) inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/** JSON object of the request body, or null when it is not one. @return array<string,mixed>|null */
	private static function body( \WP_REST_Request $request ): ?array {
		$body = json_decode( trim( $request->get_body() ), true );
		return is_array( $body ) && ( array() === $body || ! array_is_list( $body ) ) ? $body : null;
	}

	/**
	 * The supported values a client asked for. Unsupported extras (Claude declares the jwt-bearer
	 * grant, for example) are dropped rather than refused, as RFC 7591 allows; the response then
	 * lists only what was accepted. `$required` must be present.
	 *
	 * @param array<string,mixed> $body
	 * @param list<string> $allowed
	 * @return list<string>|null Null when present but not a list of strings containing `$required`.
	 */
	private function supported( array $body, string $field, array $allowed, string $required ): ?array {
		if ( ! array_key_exists( $field, $body ) ) {
			return array( $required );
		}
		$value = $body[ $field ];
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array_filter( $value, static fn( $v ) => ! is_string( $v ) ) || ! in_array( $required, $value, true ) ) {
			return null;
		}
		return array_values( array_intersect( $allowed, $value ) );
	}

	/** 192 bits of randomness, URL-safe. */
	private static function new_client_id(): string {
		return 'nxf_' . rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' );
	}

	/** @param array<string,mixed> $data */
	private function respond( array $data, int $status ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	private function error( string $error, string $description, int $status = 400 ): \WP_REST_Response {
		return $this->respond( array( 'error' => $error, 'error_description' => $description ), $status );
	}
}
