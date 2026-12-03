<?php

namespace NexoForge\OAuth;

use NexoForge\Mcp\Server;

/**
 * REST token and revocation endpoints (public clients, `token_endpoint_auth_method` none).
 *
 * Parameters are read from the request body only (form-encoded or JSON), never the query string.
 * Every response is `Cache-Control: no-store` and errors are RFC 6749 §5.2 JSON.
 */
final class TokenEndpoint {

	private const ROUTES = array( '/nexoforge/oauth/token', '/nexoforge/oauth/revoke', '/nexoforge/oauth/register' );

	/** Seconds a client should wait before retrying a refresh whose CIMD document is unavailable. */
	private const RETRY_AFTER = 60;

	private const VERIFIER_PATTERN = '/^[A-Za-z0-9._~-]{43,128}$/';

	private TokenStore $store;

	/** @var callable(string,?string):void Sends (value) or removes (null) one response header. */
	private $header;

	/** @param callable(string,?string):void|null $header Test seam; defaults to PHP's header()/header_remove(). */
	public function __construct( ?callable $header = null ) {
		$this->store  = new TokenStore();
		$this->header = $header ?? static function ( string $name, ?string $value ): void {
			if ( headers_sent() ) {
				return;
			}
			null === $value ? header_remove( $name ) : header( $name . ': ' . $value );
		};
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'send_cors' ), 20, 3 );
	}

	public function register_routes(): void {
		foreach ( array( 'token' => 'token', 'revoke' => 'revoke' ) as $path => $method ) {
			register_rest_route( Server::NAMESPACE, '/oauth/' . $path, array(
				'methods'             => 'POST',
				'callback'            => array( $this, $method ),
				// Public by design: clients are public (PKCE), the grants authenticate themselves.
				'permission_callback' => '__return_true',
			) );
		}
	}

	/** @return array<string,string> */
	public function cors_headers( string $route ): array {
		if ( ! in_array( $route, self::ROUTES, true ) ) {
			return array();
		}
		return array(
			'Access-Control-Allow-Origin'  => '*',
			'Access-Control-Allow-Methods' => 'POST, OPTIONS',
			'Access-Control-Allow-Headers' => 'Content-Type',
		);
	}

	/**
	 * WordPress echoes the Origin with credentials allowed; for these public endpoints we want a
	 * plain wildcard (no credentials), so replace those headers.
	 *
	 * @param mixed $served
	 * @return mixed
	 */
	public function send_cors( $served, $result = null, $request = null ) {
		if ( ! $request instanceof \WP_REST_Request ) {
			return $served;
		}
		$headers = $this->cors_headers( $request->get_route() );
		if ( array() === $headers ) {
			return $served;
		}
		( $this->header )( 'Access-Control-Allow-Credentials', null );
		foreach ( $headers as $name => $value ) {
			( $this->header )( $name, $value );
		}
		return $served;
	}

	// -- Token ------------------------------------------------------------------------------

	public function token( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			$params = $this->params( $request );
			$type   = $params['grant_type'] ?? null;
			if ( ! is_string( $type ) || '' === $type ) {
				return $this->error( 'invalid_request', 'grant_type is required.' );
			}
			if ( 'authorization_code' === $type ) {
				return $this->authorization_code( $params );
			}
			if ( 'refresh_token' === $type ) {
				return $this->refresh_token( $params );
			}
			return $this->error( 'unsupported_grant_type', 'Supported grant types: authorization_code, refresh_token.' );
		} catch ( \Throwable $e ) {
			error_log( 'NexoForge: OAuth token endpoint failed internally: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return $this->error( 'server_error', 'The token could not be issued.', 500 );
		}
	}

	/** @param array<string,mixed> $p */
	private function authorization_code( array $p ): \WP_REST_Response {
		$client_id    = $this->str( $p, 'client_id' );
		$code         = $this->str( $p, 'code' );
		$verifier     = $this->str( $p, 'code_verifier' );
		$redirect_uri = $this->str( $p, 'redirect_uri' );
		if ( null === $client_id || null === $code || null === $verifier || null === $redirect_uri ) {
			return $this->error( 'invalid_request', 'client_id, code, redirect_uri and code_verifier are required.' );
		}
		if ( ! preg_match( self::VERIFIER_PATTERN, $verifier ) ) {
			return $this->error( 'invalid_request', 'code_verifier must be 43-128 characters from [A-Za-z0-9-._~].' );
		}
		// Stored clients only: this endpoint is unauthenticated and must never make the server fetch a URL.
		$client = $this->stored_client( $client_id, $code, TokenStore::CODE, $failure );
		if ( null === $client ) {
			return $failure;
		}

		$row = $this->store->find( $code, TokenStore::CODE );
		if ( null === $row ) {
			return $this->error( 'invalid_grant', 'The authorization code is invalid.' );
		}
		if ( (int) $row['used'] || (int) $row['revoked'] ) {
			// A code is single-use: seeing it again means it leaked. Kill everything it produced.
			$this->store->revoke_family( (string) $row['family_id'] );
			return $this->error( 'invalid_grant', 'The authorization code was already used.' );
		}
		if ( (int) $row['expires_at'] < time() ) {
			return $this->error( 'invalid_grant', 'The authorization code has expired.' );
		}
		if ( ! hash_equals( (string) $row['client_id'], $client_id ) || ! hash_equals( (string) $row['redirect_uri'], $redirect_uri ) ) {
			return $this->error( 'invalid_grant', 'The code was not issued to this client and redirect_uri.' );
		}
		if ( null !== ( $bad = $this->check_resource( $p, (string) $row['resource'] ) ) ) {
			return $bad;
		}
		$expected = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		if ( ! hash_equals( (string) $row['code_challenge'], $expected ) ) {
			return $this->error( 'invalid_grant', 'PKCE verification failed.' );
		}
		if ( ! user_can( (int) $row['user_id'], 'manage_options' ) ) {
			return $this->error( 'invalid_grant', 'The approving user is no longer allowed to connect apps.' );
		}
		// Consume + issue are one unit: if issuing fails the code is not burned and the client can retry.
		// A code has no retry grace: a second use is always treated as a leak.
		return $this->store->transaction( function () use ( $row, $client ): \WP_REST_Response {
			if ( ! $this->store->consume( (int) $row['id'] ) ) {
				$this->store->revoke_family( (string) $row['family_id'] );
				return $this->error( 'invalid_grant', 'The authorization code was already used.' );
			}
			// A client that did not register the refresh_token grant gets no refresh token, and the scope says so.
			$scope = $client->allows_grant( 'refresh_token' )
				? (string) $row['scope']
				: implode( ' ', array_diff( explode( ' ', (string) $row['scope'] ), array( Endpoints::SCOPE_OFFLINE ) ) );
			return $this->issue( $row, $scope );
		} );
	}

	/** @param array<string,mixed> $p */
	private function refresh_token( array $p ): \WP_REST_Response {
		$client_id = $this->str( $p, 'client_id' );
		$token     = $this->str( $p, 'refresh_token' );
		if ( null === $client_id || null === $token ) {
			return $this->error( 'invalid_request', 'client_id and refresh_token are required.' );
		}
		$client = $this->stored_client( $client_id, $token, TokenStore::REFRESH, $failure, true );
		if ( null === $client ) {
			return $failure;
		}
		if ( ! $client->allows_grant( 'refresh_token' ) ) {
			return $this->error( 'unauthorized_client', 'This client did not register the refresh_token grant type.' );
		}

		$row = $this->store->find( $token, TokenStore::REFRESH );
		if ( null === $row || ! hash_equals( (string) $row['client_id'], $client_id ) ) {
			return $this->error( 'invalid_grant', 'The refresh token is invalid.' );
		}
		if ( (int) $row['revoked'] ) {
			if ( TokenStore::GRACE_SUPERSEDED === (int) $row['grace_used'] ) {
				// Revoked by a grace replacement: the app never received this token, so a copy is out there.
				$this->store->revoke_family( (string) $row['family_id'] );
			}
			return $this->error( 'invalid_grant', 'The refresh token is invalid.' );
		}
		$grace = (bool) (int) $row['used'];
		if ( $grace && null === $this->store->refresh_grace_successors( $row ) ) {
			// An already-rotated token came back and it is not a first, prompt retry (lost response)
			// of a token nothing was built on: the app or a thief holds a stale token.
			$this->store->revoke_family( (string) $row['family_id'] );
			return $this->error( 'invalid_grant', 'The refresh token was already used.' );
		}
		if ( (int) $row['expires_at'] < time() ) {
			return $this->error( 'invalid_grant', 'The refresh token has expired.' );
		}
		if ( ! user_can( (int) $row['user_id'], 'manage_options' ) ) {
			$this->store->revoke_family( (string) $row['family_id'] );
			return $this->error( 'invalid_grant', 'The approving user is no longer allowed to connect apps.' );
		}
		if ( null !== ( $bad = $this->check_resource( $p, (string) $row['resource'] ) ) ) {
			return $bad;
		}

		// The caller now holds a live refresh token of this client, which is what authenticates it: a
		// CIMD client past its hard bound may be re-fetched so the app keeps refreshing (1 h + 30 days)
		// without a daily re-consent. The code exchange never fetches (the authorize page just did).
		if ( Cimd::is_past_hard_bound( $client ) ) {
			$status = ( new Cimd() )->refresh_for_token( $client );
			if ( 'invalid' === $status ) {
				$this->store->revoke_family( (string) $row['family_id'] );
				return $this->error( 'invalid_client', 'The metadata document of this client is no longer valid.', 401 );
			}
			if ( 'ok' !== $status ) {
				// Unavailable (network, 5xx, rate limit): the family stays valid and the client retries later (RFC 6749 has no better code; 503 + Retry-After is the transient failure).
				$response = $this->error( 'temporarily_unavailable', 'The metadata document of this client could not be fetched right now. Try again later.', 503 );
				$response->header( 'Retry-After', (string) self::RETRY_AFTER );
				return $response;
			}
			// The document just stored is the client now: every per-client rule is checked again on it
			// within this request. For a refresh only the grant types matter (the grant carries no
			// redirect_uri, and the name is display-only). A client that dropped refresh_token can no
			// longer refresh, so its family is revoked instead of rotated one more time.
			$refreshed = ( new ClientRepository() )->find_stored( $client_id );
			if ( null === $refreshed || ! $refreshed->allows_grant( 'refresh_token' ) ) {
				$this->store->revoke_family( (string) $row['family_id'] );
				return $this->error( 'unauthorized_client', 'This client did not register the refresh_token grant type.' );
			}
		}

		$scope = (string) $row['scope'];
		if ( array_key_exists( 'scope', $p ) ) {
			$requested = is_string( $p['scope'] ) ? preg_split( '/ +/', trim( $p['scope'] ), -1, PREG_SPLIT_NO_EMPTY ) : array( '' );
			$granted   = explode( ' ', $scope );
			if ( array() === $requested || array_diff( $requested, $granted ) ) {
				return $this->error( 'invalid_scope', 'The requested scope exceeds the granted scope.' );
			}
			$scope = implode( ' ', array_values( array_intersect( $granted, $requested ) ) );
		}

		return $this->store->transaction( function () use ( $row, $scope, $grace ): \WP_REST_Response {
			// Losing the consume race to a concurrent request with the same unused token is the same
			// situation as a lost response: one retry, within the window.
			if ( ! $grace && ! $this->store->consume( (int) $row['id'] ) ) {
				$grace = true;
			}
			if ( $grace ) {
				$fresh = $this->store->find_by_id( (int) $row['id'] );
				$stale = null === $fresh ? null : $this->store->refresh_grace_successors( $fresh );
				// The claim is the atomic part: of two simultaneous retries only one can win it.
				if ( null === $stale || ! $this->store->claim_grace( (int) $row['id'] ) ) {
					$this->store->revoke_family( (string) $row['family_id'] );
					return $this->error( 'invalid_grant', 'The refresh token was already used.' );
				}
				$this->store->supersede_rows( $stale );
			}
			return $this->issue( $row, $scope );
		} );
	}

	/**
	 * The stored client a grant is for, or null with `$failure` set:
	 *  - no client row, but the presented code/refresh token was issued to this id (orphan): its whole
	 *    family is revoked and the grant is invalid_grant;
	 *  - no client row and nothing issued to it: invalid_client;
	 *  - a CIMD client past its 24 h hard bound: invalid_client (never fetched here; for a refresh grant
	 *    `$allow_past_hard_bound` defers that to refresh_token(), which may re-fetch it).
	 *
	 * @param-out \WP_REST_Response|null $failure
	 */
	private function stored_client( string $client_id, string $credential, string $type, ?\WP_REST_Response &$failure, bool $allow_past_hard_bound = false ): ?Client {
		$client = ( new ClientRepository() )->find_stored( $client_id );
		if ( null === $client ) {
			$row = $this->store->find( $credential, $type );
			if ( null !== $row && hash_equals( (string) $row['client_id'], $client_id ) ) {
				$this->store->revoke_family( (string) $row['family_id'] );
				$failure = $this->error( 'invalid_grant', 'The client of this grant no longer exists.' );
				return null;
			}
			$failure = $this->error( 'invalid_client', 'Unknown client.', 401 );
			return null;
		}
		// A refresh grant may carry a client past its bound: whether it may be refreshed is decided in
		// refresh_token() once the presented token has proved to be live and the client's own.
		if ( ! $allow_past_hard_bound && Cimd::is_past_hard_bound( $client ) ) {
			$failure = $this->error( 'invalid_client', 'The metadata of this client is out of date and cannot be refreshed here.', 401 );
			return null;
		}
		return $client;
	}

	/**
	 * @param array<string,mixed> $row Code or refresh row the new tokens descend from.
	 */
	private function issue( array $row, string $scope ): \WP_REST_Response {
		$base = array(
			'client_id' => (string) $row['client_id'],
			'family_id' => (string) $row['family_id'],
			'resource'  => (string) $row['resource'],
			'scope'     => $scope,
			'user_id'   => (int) $row['user_id'],
		);
		$data = array(
			'access_token' => $this->store->issue( TokenStore::ACCESS, $base, TokenStore::ACCESS_TTL ),
			'token_type'   => 'Bearer',
			'expires_in'   => TokenStore::ACCESS_TTL,
			'scope'        => $scope,
		);
		// 30-day idle lifetime, renewed by every rotation. Only with offline_access.
		if ( in_array( Endpoints::SCOPE_OFFLINE, explode( ' ', $scope ), true ) ) {
			$data['refresh_token'] = $this->store->issue( TokenStore::REFRESH, $base, TokenStore::REFRESH_TTL );
		}
		( new ClientRepository() )->touch( (string) $row['client_id'] );
		return $this->respond( $data, 200 );
	}

	/** @param array<string,mixed> $p */
	private function check_resource( array $p, string $bound ): ?\WP_REST_Response {
		if ( ! array_key_exists( 'resource', $p ) ) {
			return null;
		}
		if ( ! is_string( $p['resource'] ) || ! hash_equals( $bound, $p['resource'] ) || ! hash_equals( Endpoints::resource(), $p['resource'] ) ) {
			return $this->error( 'invalid_target', 'resource must be ' . Endpoints::resource() );
		}
		return null;
	}

	// -- Revocation (RFC 7009) --------------------------------------------------------------

	public function revoke( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			$params = $this->params( $request );
			$token  = $this->str( $params, 'token' );
			if ( null === $token ) {
				return $this->error( 'invalid_request', 'token is required.' );
			}
			// token_type_hint is only a hint: look the token up whatever it says.
			$row = $this->store->find( $token );
			if ( null !== $row && TokenStore::CODE !== $row['type'] ) {
				$client_id = $this->str( $params, 'client_id' );
				if ( null === $client_id || hash_equals( (string) $row['client_id'], $client_id ) ) {
					if ( TokenStore::REFRESH === $row['type'] ) {
						$this->store->revoke_family( (string) $row['family_id'] );
					} else {
						$this->store->revoke_row( (int) $row['id'] );
					}
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'NexoForge: OAuth revocation failed internally: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return $this->respond( array(), 200 );
	}

	// -- Helpers ----------------------------------------------------------------------------

	/** @return array<string,mixed> */
	private function params( \WP_REST_Request $request ): array {
		$json = $request->get_json_params();
		$body = is_array( $json ) ? $json : $request->get_body_params();
		return is_array( $body ) ? $body : array();
	}

	/** @param array<string,mixed> $p */
	private function str( array $p, string $key ): ?string {
		return isset( $p[ $key ] ) && is_string( $p[ $key ] ) && '' !== $p[ $key ] ? $p[ $key ] : null;
	}

	/** @param array<string,mixed> $data */
	private function respond( array $data, int $status ): \WP_REST_Response {
		$response = new \WP_REST_Response( array() === $data ? new \stdClass() : $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	private function error( string $error, string $description, int $status = 400 ): \WP_REST_Response {
		return $this->respond( array( 'error' => $error, 'error_description' => $description ), $status );
	}
}
