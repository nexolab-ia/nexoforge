<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\Access\AiUser;
use NexoForge\OAuth\ClientRepository;
use NexoForge\OAuth\Endpoints;
use NexoForge\OAuth\Schema;
use NexoForge\OAuth\TokenEndpoint;
use WP_UnitTestCase;

final class TokenTest extends WP_UnitTestCase {

	use OAuthFlow;

	public function set_up(): void {
		parent::set_up();
		// Server routes are registered once per request; make sure ours exist.
		rest_get_server();
		$this->set_up_oauth();
	}

	public function tear_down(): void {
		$this->tear_down_oauth();
		parent::tear_down();
	}

	private function assertOAuthError( \WP_REST_Response $response, int $status, string $error ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = (array) $response->get_data();
		$this->assertSame( $error, $data['error'] ?? null );
		$this->assertArrayHasKey( 'error_description', $data );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? '' );
	}

	/** Pretends the used refresh tokens were rotated `$seconds` ago. */
	private function age_rotation( int $seconds ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::tokens_table() . ' SET used_at = %d WHERE used = 1 AND type = %s', time() - $seconds, 'refresh' ) ); // phpcs:ignore
	}

	private function refresh_request( string $token ): \WP_REST_Response {
		return $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => self::CLIENT ) );
	}

	private function code_request( string $code, string $verifier, array $extra = array() ): \WP_REST_Response {
		return $this->token_request( array_merge( array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'client_id'     => self::CLIENT,
			'redirect_uri'  => self::CALLBACK,
			'code_verifier' => $verifier,
		), $extra ) );
	}

	public function test_code_exchange_issues_access_and_refresh_tokens(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'scope' => 'nexoforge offline_access', 'resource' => Endpoints::resource() ) );

		$response = $this->code_request( $code, $pkce['verifier'] );
		$data     = (array) $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'no-cache', $response->get_headers()['Pragma'] );
		$this->assertSame( 'Bearer', $data['token_type'] );
		$this->assertSame( 3600, $data['expires_in'] );
		$this->assertSame( 'nexoforge offline_access', $data['scope'] );
		$this->assertNotSame( '', $data['access_token'] );
		$this->assertNotSame( '', $data['refresh_token'] );
		$this->assertNotSame( $data['access_token'], $data['refresh_token'] );

		$access  = $this->rows( "type='access'" )[0];
		$refresh = $this->rows( "type='refresh'" )[0];
		$this->assertEqualsWithDelta( time() + 3600, (int) $access['expires_at'], 5 );
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, (int) $refresh['expires_at'], 5, '30-day lifetime' );
		$this->assertSame( (string) $this->admin_id, $access['user_id'], 'approving admin kept for audit' );
		$this->assertSame( Endpoints::resource(), $access['resource'] );
		$this->assertSame( self::CLIENT, $access['client_id'] );
		$code_row = $this->rows( "type='code'" )[0];
		$this->assertSame( '1', $code_row['used'] );
		$this->assertSame( $code_row['family_id'], $access['family_id'] );
		$this->assertSame( $code_row['family_id'], $refresh['family_id'] );
	}

	public function test_no_refresh_token_without_offline_access(): void {
		$data = $this->issue_tokens( 'nexoforge' );
		$this->assertArrayNotHasKey( 'refresh_token', $data );
		$this->assertSame( 'nexoforge', $data['scope'] );
		$this->assertSame( array(), $this->rows( "type='refresh'" ) );
	}

	public function test_json_bodies_are_accepted(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );
		$response = $this->token_request( array(
			'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLIENT,
			'redirect_uri' => self::CALLBACK, 'code_verifier' => $pkce['verifier'],
		), true );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'access_token', (array) $response->get_data() );
	}

	public function test_parameters_in_the_query_string_are_ignored(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );
		$request = new \WP_REST_Request( 'POST', '/nexoforge/oauth/token' );
		$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
		$request->set_query_params( array( 'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLIENT, 'redirect_uri' => self::CALLBACK, 'code_verifier' => $pkce['verifier'] ) );
		$this->assertOAuthError( rest_get_server()->dispatch( $request ), 400, 'invalid_request' );
	}

	public function test_get_is_not_allowed(): void {
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/nexoforge/oauth/token' ) );
		// The route only registers POST, so WordPress answers 404 rest_no_route for other verbs.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_no_route', $response->as_error()->get_error_code() );
	}

	public function test_request_errors(): void {
		$base = array( 'grant_type' => 'authorization_code', 'client_id' => self::CLIENT, 'redirect_uri' => self::CALLBACK );

		$this->assertOAuthError( $this->token_request( array() ), 400, 'invalid_request' );
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'password', 'client_id' => self::CLIENT ) ), 400, 'unsupported_grant_type' );
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'client_credentials', 'client_id' => self::CLIENT ) ), 400, 'unsupported_grant_type' );
		$this->assertOAuthError( $this->token_request( $base ), 400, 'invalid_request' ); // no code / verifier.
		$this->assertOAuthError( $this->token_request( array_merge( $base, array( 'code' => 'x' ) ) ), 400, 'invalid_request' ); // no verifier.
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'authorization_code', 'code' => 'x', 'code_verifier' => str_repeat( 'a', 43 ) ) ), 400, 'invalid_request' ); // no client / redirect.
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'client_id' => self::CLIENT ) ), 400, 'invalid_request' );
		$this->assertOAuthError( $this->token_request( array_merge( $base, array( 'code' => array( 'a' ), 'code_verifier' => str_repeat( 'a', 43 ) ) ) ), 400, 'invalid_request' );
		$this->assertOAuthError( $this->token_request( array_merge( $base, array( 'client_id' => 'https://unknown.example/c.json', 'code' => 'x', 'code_verifier' => str_repeat( 'a', 43 ) ) ) ), 401, 'invalid_client' );
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => 'https://unknown.example/c.json' ) ), 401, 'invalid_client' );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_unknown_or_garbage_code_is_invalid_grant(): void {
		$this->assertOAuthError( $this->code_request( 'nope', str_repeat( 'a', 43 ) ), 400, 'invalid_grant' );
		$this->assertOAuthError( $this->code_request( str_repeat( 'x', 500 ), str_repeat( 'a', 43 ) ), 400, 'invalid_grant' );
	}

	public function test_verifier_must_be_43_to_128_unreserved_characters(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );
		foreach ( array( str_repeat( 'a', 42 ), str_repeat( 'a', 129 ), str_repeat( 'a', 42 ) . '!', str_repeat( 'a', 42 ) . ' ' ) as $bad ) {
			$this->assertOAuthError( $this->code_request( $code, $bad ), 400, 'invalid_request' );
		}
		$this->assertSame( array(), $this->rows( "type<>'code'" ) );
		// Length boundaries accepted when the challenge matches.
		foreach ( array( 43, 128 ) as $length ) {
			$verifier = str_repeat( 'Ab1-._~', 20 );
			$verifier = substr( $verifier, 0, $length );
			$pair = $this->pkce( $verifier );
			$c    = $this->get_code( $pair['challenge'] );
			$this->assertSame( 200, $this->code_request( $c, $verifier )->get_status(), 'length ' . $length );
		}
	}

	public function test_wrong_verifier_is_rejected_and_the_code_survives(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );
		$this->assertOAuthError( $this->code_request( $code, $this->pkce()['verifier'] ), 400, 'invalid_grant' );
		$this->assertSame( array(), $this->rows( "type<>'code'" ) );
		$this->assertSame( 200, $this->code_request( $code, $pkce['verifier'] )->get_status() );
	}

	public function test_plain_method_is_never_accepted_at_the_token_endpoint(): void {
		// A plain "challenge" equal to the verifier cannot be stored: authorize rejects it...
		$verifier = str_repeat( 'a', 43 );
		$result = $this->authorize( $this->auth_params( $verifier, array( 'code_challenge_method' => 'plain' ) ) );
		$this->assertSame( 'redirect', $result['kind'] );
		$this->assertSame( 'invalid_request', $this->query_of( $result['location'] )['error'] );
		// ...and presenting the challenge itself as the verifier does not work either.
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );
		$this->assertOAuthError( $this->code_request( $code, $pkce['challenge'] ), 400, 'invalid_grant' );
	}

	public function test_redirect_uri_and_client_must_equal_the_authorization_request(): void {
		( new ClientRepository() )->create( 'https://other.example/c.json', 'Other', array( 'https://other.example/cb' ), 'test' );
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );

		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'], array( 'redirect_uri' => self::CALLBACK . '/' ) ), 400, 'invalid_grant' );
		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'], array( 'redirect_uri' => 'https://other.example/cb' ) ), 400, 'invalid_grant' );
		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'], array( 'client_id' => 'https://other.example/c.json', 'redirect_uri' => 'https://other.example/cb' ) ), 400, 'invalid_grant' );
		$this->assertSame( array(), $this->rows( "type<>'code'" ) );
		$this->assertSame( 200, $this->code_request( $code, $pkce['verifier'] )->get_status() );
	}

	public function test_loopback_code_exchange_requires_the_same_port_as_authorization(): void {
		( new ClientRepository() )->create( 'https://cli.example/c.json', 'CLI', array( 'http://127.0.0.1/callback' ), 'test' );
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'client_id' => 'https://cli.example/c.json', 'redirect_uri' => 'http://127.0.0.1:51234/callback' ) );
		$extra = array( 'client_id' => 'https://cli.example/c.json' );
		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'], $extra + array( 'redirect_uri' => 'http://127.0.0.1:51235/callback' ) ), 400, 'invalid_grant' );
		$this->assertSame( 200, $this->code_request( $code, $pkce['verifier'], $extra + array( 'redirect_uri' => 'http://127.0.0.1:51234/callback' ) )->get_status() );
	}

	public function test_resource_must_match_the_mcp_endpoint(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'resource' => Endpoints::resource() ) );
		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'], array( 'resource' => 'https://other.example/mcp' ) ), 400, 'invalid_target' );
		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'], array( 'resource' => Endpoints::resource() . '/' ) ), 400, 'invalid_target' );
		$this->assertSame( array(), $this->rows( "type<>'code'" ) );
		$this->assertSame( 200, $this->code_request( $code, $pkce['verifier'], array( 'resource' => Endpoints::resource() ) )->get_status() );
	}

	public function test_code_reuse_is_rejected_and_revokes_every_token_from_it(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'scope' => 'nexoforge offline_access' ) );
		$first = (array) $this->code_request( $code, $pkce['verifier'] )->get_data();
		$this->assertArrayHasKey( 'access_token', $first );

		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'] ), 400, 'invalid_grant' );

		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'], $row['type'] . ' revoked' );
		}
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => self::CLIENT ) ), 400, 'invalid_grant' );
	}

	public function test_code_reuse_does_not_touch_other_authorizations(): void {
		$other = $this->issue_tokens();
		$pkce  = $this->pkce();
		$code  = $this->get_code( $pkce['challenge'] );
		$this->code_request( $code, $pkce['verifier'] );
		$this->code_request( $code, $pkce['verifier'] );
		$this->assertSame( 200, $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $other['refresh_token'], 'client_id' => self::CLIENT ) )->get_status() );
	}

	public function test_expired_code_is_rejected(): void {
		global $wpdb;
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );
		$wpdb->update( Schema::tokens_table(), array( 'expires_at' => time() - 1 ), array( 'type' => 'code' ) );
		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'] ), 400, 'invalid_grant' );
		$this->assertSame( array(), $this->rows( "type<>'code'" ) );
	}

	public function test_refresh_rotates_and_the_old_token_dies_immediately(): void {
		$first  = $this->issue_tokens();
		$second = $this->refresh( $first['refresh_token'] );

		$this->assertArrayHasKey( 'access_token', $second, (string) wp_json_encode( $second ) );
		$this->assertNotSame( $first['refresh_token'], $second['refresh_token'] );
		$this->assertNotSame( $first['access_token'], $second['access_token'] );
		$this->assertSame( 3600, $second['expires_in'] );
		$this->assertSame( 'nexoforge offline_access', $second['scope'] );

		// Past the 30-second retry window the rotated token is dead (see the grace tests).
		$this->age_rotation( 31 );
		$old = $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => self::CLIENT ) );
		$this->assertOAuthError( $old, 400, 'invalid_grant' );

		$families = array_unique( wp_list_pluck( $this->rows(), 'family_id' ) );
		$this->assertCount( 1, $families, 'one family across rotations' );
	}

	public function test_reuse_of_a_rotated_refresh_token_revokes_the_whole_family(): void {
		$first  = $this->issue_tokens();
		$second = $this->refresh( $first['refresh_token'] );
		$third  = $this->refresh( $second['refresh_token'] );
		$this->assertArrayHasKey( 'refresh_token', $third );

		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => self::CLIENT ) ), 400, 'invalid_grant' );

		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'], $row['type'] );
		}
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $third['refresh_token'], 'client_id' => self::CLIENT ) ), 400, 'invalid_grant' );
	}

	public function test_rotation_slides_the_30_day_idle_window(): void {
		global $wpdb;
		$first = $this->issue_tokens();
		$wpdb->update( Schema::tokens_table(), array( 'expires_at' => time() + DAY_IN_SECONDS ), array( 'type' => 'refresh' ) );
		$this->refresh( $first['refresh_token'] );
		$new = $this->rows( "type='refresh' AND used=0" )[0];
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, (int) $new['expires_at'], 5 );
	}

	public function test_expired_refresh_token_is_rejected(): void {
		global $wpdb;
		$first = $this->issue_tokens();
		$wpdb->update( Schema::tokens_table(), array( 'expires_at' => time() - 1 ), array( 'type' => 'refresh' ) );
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => self::CLIENT ) ), 400, 'invalid_grant' );
	}

	public function test_refresh_is_bound_to_its_client_and_to_the_refresh_type(): void {
		( new ClientRepository() )->create( 'https://other.example/c.json', 'Other', array( 'https://other.example/cb' ), 'test' );
		$first = $this->issue_tokens();

		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => 'https://other.example/c.json' ) ), 400, 'invalid_grant' );
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $first['access_token'], 'client_id' => self::CLIENT ) ), 400, 'invalid_grant' );
		// Neither attempt burned the real refresh token.
		$this->assertSame( 200, $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => self::CLIENT ) )->get_status() );
	}

	public function test_refresh_scope_can_narrow_but_not_widen(): void {
		$first = $this->issue_tokens( 'nexoforge' );
		$this->assertArrayNotHasKey( 'refresh_token', $first );

		$tokens = $this->issue_tokens( 'nexoforge offline_access' );
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLIENT, 'scope' => 'nexoforge admin' ) ), 400, 'invalid_scope' );
		$narrow = $this->refresh( $tokens['refresh_token'], array( 'scope' => 'nexoforge' ) );
		$this->assertSame( 'nexoforge', $narrow['scope'] );
		$this->assertArrayNotHasKey( 'refresh_token', $narrow );
	}

	public function test_refresh_resource_must_match(): void {
		$tokens = $this->issue_tokens();
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLIENT, 'resource' => 'https://other.example/mcp' ) ), 400, 'invalid_target' );
		$this->assertSame( 200, $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLIENT, 'resource' => Endpoints::resource() ) )->get_status() );
	}

	public function test_refresh_fails_closed_when_the_approving_user_is_no_longer_an_admin(): void {
		$tokens = $this->issue_tokens();
		( new \WP_User( $this->admin_id ) )->set_role( 'subscriber' );
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLIENT ) ), 400, 'invalid_grant' );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'] );
		}
	}

	public function test_tokens_are_stored_only_as_sha256_hashes(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'scope' => 'nexoforge offline_access' ) );
		$data = $this->exchange( $code, $pkce['verifier'] );
		$data = $this->refresh( $data['refresh_token'] ) + $data;

		$dump = (string) wp_json_encode( $this->rows() );
		foreach ( array( $code, $data['access_token'], $data['refresh_token'], $pkce['verifier'] ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $dump );
		}
		$hashes = wp_list_pluck( $this->rows(), 'token_hash' );
		$this->assertContains( hash( 'sha256', $code ), $hashes );
		$this->assertContains( hash( 'sha256', $data['access_token'] ), $hashes );
		$this->assertContains( hash( 'sha256', $data['refresh_token'] ), $hashes );
		foreach ( $hashes as $hash ) {
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $hash );
		}
		$this->assertGreaterThanOrEqual( 43, strlen( $data['access_token'] ) );
		$this->assertGreaterThanOrEqual( 43, strlen( $data['refresh_token'] ) );
	}

	public function test_successful_exchange_marks_the_client_as_used(): void {
		global $wpdb;
		$this->assertNull( ( new ClientRepository() )->find( self::CLIENT )->last_used );
		$this->issue_tokens();
		$this->assertNotNull( ( new ClientRepository() )->find( self::CLIENT )->last_used );
	}

	// -- Revocation -------------------------------------------------------------------------

	private function revoke( array $params, bool $json = false ): \WP_REST_Response {
		return $this->token_request( $params, $json, '/nexoforge/oauth/revoke' );
	}

	public function test_revoking_an_access_token_kills_only_that_token(): void {
		$tokens = $this->issue_tokens();
		$response = $this->revoke( array( 'token' => $tokens['access_token'], 'token_type_hint' => 'access_token' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( '1', $this->rows( "token_hash='" . hash( 'sha256', $tokens['access_token'] ) . "'" )[0]['revoked'] );
		$this->assertSame( '0', $this->rows( "token_hash='" . hash( 'sha256', $tokens['refresh_token'] ) . "'" )[0]['revoked'] );
	}

	public function test_revoking_a_refresh_token_revokes_its_family(): void {
		$tokens = $this->issue_tokens();
		$second = $this->refresh( $tokens['refresh_token'] );
		$this->assertSame( 200, $this->revoke( array( 'token' => $second['refresh_token'] ) )->get_status() );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'], $row['type'] );
		}
	}

	public function test_revocation_always_answers_200_for_unknown_or_repeated_tokens_and_json(): void {
		$tokens = $this->issue_tokens();
		foreach ( array( 'garbage', str_repeat( 'z', 1000 ), $tokens['access_token'], $tokens['access_token'] ) as $token ) {
			$this->assertSame( 200, $this->revoke( array( 'token' => $token ) )->get_status() );
		}
		$this->assertSame( 200, $this->revoke( array( 'token' => $tokens['refresh_token'], 'token_type_hint' => 'access_token' ), true )->get_status(), 'wrong hint + JSON' );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'] );
		}
	}

	public function test_revocation_with_another_clients_id_does_nothing(): void {
		( new ClientRepository() )->create( 'https://other.example/c.json', 'Other', array( 'https://other.example/cb' ), 'test' );
		$tokens = $this->issue_tokens();
		$this->assertSame( 200, $this->revoke( array( 'token' => $tokens['refresh_token'], 'client_id' => 'https://other.example/c.json' ) )->get_status() );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '0', $row['revoked'] );
		}
		$this->assertSame( 200, $this->revoke( array( 'token' => $tokens['refresh_token'], 'client_id' => self::CLIENT ) )->get_status() );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'] );
		}
	}

	public function test_revocation_without_a_token_is_invalid_request(): void {
		$this->assertOAuthError( $this->revoke( array() ), 400, 'invalid_request' );
		$this->assertOAuthError( $this->revoke( array( 'token' => array( 'x' ) ) ), 400, 'invalid_request' );
	}

	public function test_cors_is_open_for_token_and_revoke_only(): void {
		$endpoint = new \NexoForge\OAuth\TokenEndpoint();
		foreach ( array( '/nexoforge/oauth/token', '/nexoforge/oauth/revoke' ) as $route ) {
			$headers = $endpoint->cors_headers( $route );
			$this->assertSame( '*', $headers['Access-Control-Allow-Origin'] );
			$this->assertStringContainsString( 'POST', $headers['Access-Control-Allow-Methods'] );
			$this->assertStringContainsString( 'Content-Type', $headers['Access-Control-Allow-Headers'] );
		}
		$this->assertSame( array(), $endpoint->cors_headers( '/nexoforge/mcp' ) );
		$this->assertSame( array(), $endpoint->cors_headers( '/wp/v2/posts' ) );
	}

	// -- R4-001: retry grace window -------------------------------------------------------------

	public function test_retrying_a_just_rotated_refresh_token_issues_a_fresh_pair_and_revokes_the_unused_successors(): void {
		$first  = $this->issue_tokens();
		$second = $this->refresh( $first['refresh_token'] );

		// The client never saw $second (lost response) and retries with the same token.
		$retry = $this->refresh_request( $first['refresh_token'] );
		$this->assertSame( 200, $retry->get_status(), (string) wp_json_encode( $retry->get_data() ) );
		$third = (array) $retry->get_data();
		$this->assertNotSame( $second['refresh_token'], $third['refresh_token'] );
		$this->assertNotSame( $second['access_token'], $third['access_token'] );

		// The unused successors are dead, the fresh pair is live and keeps rotating.
		$this->assertSame( array( '1' ), array_unique( wp_list_pluck( $this->rows( 'token_hash IN (' . "'" . hash( 'sha256', $second['access_token'] ) . "','" . hash( 'sha256', $second['refresh_token'] ) . "')" ), 'revoked' ) ) );
		$this->assertSame( array( '0' ), array_unique( wp_list_pluck( $this->rows( 'token_hash IN (' . "'" . hash( 'sha256', $third['access_token'] ) . "','" . hash( 'sha256', $third['refresh_token'] ) . "')" ), 'revoked' ) ) );
		$this->assertSame( 200, $this->refresh_request( $third['refresh_token'] )->get_status() );
		$this->assertCount( 1, array_unique( wp_list_pluck( $this->rows(), 'family_id' ) ) );
	}

	// -- R1-001: one grace replacement per rotated token ----------------------------------------

	private function assertFamilyDead(): void {
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'], $row['type'] );
		}
	}

	public function test_a_second_retry_of_the_same_rotated_token_inside_the_window_revokes_the_family(): void {
		$first = $this->issue_tokens();
		$this->refresh( $first['refresh_token'] );
		$third = $this->refresh_request( $first['refresh_token'] ); // The one allowed retry.
		$this->assertSame( 200, $third->get_status() );

		$this->assertOAuthError( $this->refresh_request( $first['refresh_token'] ), 400, 'invalid_grant' );
		$this->assertFamilyDead();
		$this->assertOAuthError( $this->refresh_request( ( (array) $third->get_data() )['refresh_token'] ), 400, 'invalid_grant' );
	}

	// -- R3-001: a successor revoked by a grace replacement is a reuse signal -------------------

	public function test_presenting_a_successor_that_a_grace_replacement_revoked_revokes_the_family(): void {
		$first  = $this->issue_tokens();
		$second = $this->refresh( $first['refresh_token'] );
		$third  = (array) $this->refresh_request( $first['refresh_token'] )->get_data(); // Replaces $second.
		$this->assertArrayHasKey( 'refresh_token', $third );

		// $second was never delivered to the app, so whoever presents it holds a copy that should not exist.
		$this->assertOAuthError( $this->refresh_request( $second['refresh_token'] ), 400, 'invalid_grant' );
		$this->assertFamilyDead();
		$this->assertOAuthError( $this->refresh_request( $third['refresh_token'] ), 400, 'invalid_grant' );
	}

	public function test_a_refresh_token_revoked_by_the_user_is_still_just_invalid_grant_without_touching_the_family(): void {
		$first  = $this->issue_tokens();
		$second = $this->refresh( $first['refresh_token'] );
		$this->token_request( array( 'token' => $first['access_token'], 'client_id' => self::CLIENT ), false, '/nexoforge/oauth/revoke' );
		$this->assertSame( 200, $this->refresh_request( $second['refresh_token'] )->get_status() );
	}

	// -- R3-007: the loser of a concurrent double submit -----------------------------------------

	/**
	 * Runs `$winner` just before the first SQL statement that matches `$needle`, once: the point where
	 * a concurrent request gets in first.
	 */
	private function race_before( string $needle, callable $winner ): void {
		$done = false;
		add_filter( 'query', static function ( $sql ) use ( $needle, $winner, &$done ) {
			if ( ! $done && str_contains( (string) $sql, $needle ) ) {
				$done = true;
				$winner();
			}
			return $sql;
		}, 98, 1 );
	}

	public function test_the_loser_of_a_concurrent_double_submit_is_a_one_time_grace_retry_and_does_not_kill_the_family(): void {
		$first = $this->issue_tokens();
		$id    = (int) $this->rows( "type='refresh'" )[0]['id'];
		$won   = array();
		$this->race_before( 'SET used = 1, used_at', function () use ( $id, &$won ): void {
			// The winner consumes the token and stores its fresh pair before our UPDATE runs.
			$store = new \NexoForge\OAuth\TokenStore();
			$this->assertTrue( $store->consume( $id ) );
			$base = array( 'client_id' => self::CLIENT, 'family_id' => $this->rows()[0]['family_id'], 'resource' => Endpoints::resource(), 'scope' => 'nexoforge offline_access', 'user_id' => $this->admin_id );
			$won  = array(
				'access'  => $store->issue( \NexoForge\OAuth\TokenStore::ACCESS, $base, 3600 ),
				'refresh' => $store->issue( \NexoForge\OAuth\TokenStore::REFRESH, $base, 3600 ),
			);
		} );

		$loser = $this->refresh_request( $first['refresh_token'] );
		remove_all_filters( 'query', 98 );

		$this->assertSame( 200, $loser->get_status(), (string) wp_json_encode( $loser->get_data() ) );
		$data = (array) $loser->get_data();
		$this->assertArrayHasKey( 'refresh_token', $data );
		$this->assertNotSame( $won['refresh'], $data['refresh_token'] );
		$this->assertSame( 200, $this->refresh_request( $data['refresh_token'] )->get_status(), 'the family lives on through the loser\'s pair' );

		// One-time: the same token again is reuse.
		$this->assertOAuthError( $this->refresh_request( $first['refresh_token'] ), 400, 'invalid_grant' );
		$this->assertFamilyDead();
	}

	public function test_the_loser_of_a_double_submit_outside_the_grace_window_revokes_the_family(): void {
		$first = $this->issue_tokens();
		$id    = (int) $this->rows( "type='refresh'" )[0]['id'];
		$this->race_before( 'SET used = 1, used_at', function () use ( $id ): void {
			global $wpdb;
			// Somebody consumed it a long time ago (its used_at is old), then we show up.
			$wpdb->update( Schema::tokens_table(), array( 'used' => 1, 'used_at' => time() - 3600 ), array( 'id' => $id ) );
		} );
		$this->assertOAuthError( $this->refresh_request( $first['refresh_token'] ), 400, 'invalid_grant' );
		remove_all_filters( 'query', 98 );
		$this->assertFamilyDead();
	}

	public function test_two_concurrent_grace_retries_only_one_gets_a_pair(): void {
		$first = $this->issue_tokens();
		$id    = (int) $this->rows( "type='refresh'" )[0]['id'];
		$this->refresh( $first['refresh_token'] );
		$this->race_before( 'SET grace_used = 1', function () use ( $id ): void {
			$this->assertTrue( ( new \NexoForge\OAuth\TokenStore() )->claim_grace( $id ), 'the other retry claimed the grace first' );
		} );
		$this->assertOAuthError( $this->refresh_request( $first['refresh_token'] ), 400, 'invalid_grant' );
		remove_all_filters( 'query', 98 );
		$this->assertFamilyDead();
	}

	public function test_retry_after_the_grace_window_revokes_the_family(): void {
		$first  = $this->issue_tokens();
		$second = $this->refresh( $first['refresh_token'] );
		$this->age_rotation( 31 );

		$this->assertOAuthError( $this->refresh_request( $first['refresh_token'] ), 400, 'invalid_grant' );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'], $row['type'] );
		}
		$this->assertOAuthError( $this->refresh_request( $second['refresh_token'] ), 400, 'invalid_grant' );
	}

	public function test_retry_inside_the_window_but_after_the_successor_was_used_revokes_the_family(): void {
		$first  = $this->issue_tokens();
		$second = $this->refresh( $first['refresh_token'] );
		$third  = $this->refresh( $second['refresh_token'] ); // The successor was used.

		$this->assertOAuthError( $this->refresh_request( $first['refresh_token'] ), 400, 'invalid_grant' );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'], $row['type'] );
		}
		$this->assertOAuthError( $this->refresh_request( $third['refresh_token'] ), 400, 'invalid_grant' );
	}

	public function test_grace_retry_by_another_client_is_refused(): void {
		( new ClientRepository() )->create( 'https://other.example/c.json', 'Other', array( 'https://other.example/cb' ), 'test' );
		$first  = $this->issue_tokens();
		$second = $this->refresh( $first['refresh_token'] );
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => 'https://other.example/c.json' ) ), 400, 'invalid_grant' );
		// The legitimate successor was not touched.
		$this->assertSame( 200, $this->refresh_request( $second['refresh_token'] )->get_status() );
	}

	public function test_authorization_codes_have_no_grace(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'scope' => 'nexoforge offline_access' ) );
		$this->assertArrayHasKey( 'access_token', $this->exchange( $code, $pkce['verifier'] ) );
		$this->assertOAuthError( $this->code_request( $code, $pkce['verifier'] ), 400, 'invalid_grant' );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'] );
		}
	}

	// -- R3-002: grant types are enforced --------------------------------------------------------

	public function test_a_client_without_the_refresh_token_grant_gets_no_refresh_token_and_cannot_use_the_grant(): void {
		$id   = 'https://norefresh.example/client.json';
		$over = array( 'client_id' => $id, 'redirect_uri' => 'https://norefresh.example/cb' );
		( new ClientRepository() )->create( $id, 'No refresh', array( 'https://norefresh.example/cb' ), 'dcr', array( 'authorization_code' ) );

		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], $over + array( 'scope' => 'nexoforge offline_access' ) );
		$data = $this->exchange( $code, $pkce['verifier'], $over );
		$this->assertArrayHasKey( 'access_token', $data, (string) wp_json_encode( $data ) );
		$this->assertArrayNotHasKey( 'refresh_token', $data );
		$this->assertSame( 'nexoforge', $data['scope'], 'the response does not promise offline access' );

		// Even a refresh token that exists (here another client\'s) cannot be used by it.
		$other = $this->issue_tokens();
		$this->assertOAuthError( $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $other['refresh_token'], 'client_id' => $id ) ), 400, 'unauthorized_client' );
		$this->assertSame( 200, $this->refresh_request( $other['refresh_token'] )->get_status(), 'the other client is untouched' );
	}

	public function test_clients_that_registered_both_grants_or_none_stated_keep_working(): void {
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), ( new ClientRepository() )->find_stored( self::CLIENT )->grant_types );
		$this->assertArrayHasKey( 'refresh_token', $this->issue_tokens() );
	}

	// -- R3-001: consume + issue is atomic ------------------------------------------------------

	/** Makes the n-th insert into the tokens table fail at the database. */
	private function fail_token_insert( int $nth ): void {
		$count = 0;
		add_filter( 'query', static function ( $sql ) use ( &$count, $nth ) {
			if ( 0 === strpos( ltrim( (string) $sql ), 'INSERT INTO `' . Schema::tokens_table() . '`' ) && ++$count === $nth ) {
				return 'INSERT INTO `nexoforge_no_such_table` ( x ) VALUES ( 1 )';
			}
			return $sql;
		}, 99, 1 );
	}

	public function test_a_failed_issue_rolls_the_code_consumption_back_so_the_client_can_retry(): void {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'scope' => 'nexoforge offline_access' ) );
		$this->fail_token_insert( 2 ); // access token stored, refresh token fails.
		$response = $this->code_request( $code, $pkce['verifier'] );
		$this->assertOAuthError( $response, 500, 'server_error' );
		remove_all_filters( 'query', 99 );
		$wpdb->suppress_errors( false );

		$this->assertSame( array(), $this->rows( "type<>'code'" ), 'no orphan tokens' );
		$this->assertSame( '0', $this->rows( "type='code'" )[0]['used'], 'code not burned' );
		$this->assertSame( '0', $this->rows( "type='code'" )[0]['revoked'] );
		$this->assertSame( 200, $this->code_request( $code, $pkce['verifier'] )->get_status(), 'retry works' );
	}

	public function test_a_failed_issue_rolls_the_refresh_rotation_back(): void {
		global $wpdb;
		$first = $this->issue_tokens();
		$wpdb->suppress_errors( true );
		$this->fail_token_insert( 2 );
		$this->assertOAuthError( $this->refresh_request( $first['refresh_token'] ), 500, 'server_error' );
		remove_all_filters( 'query', 99 );
		$wpdb->suppress_errors( false );

		$this->assertCount( 1, $this->rows( "type='refresh'" ) );
		$this->assertSame( '0', $this->rows( "type='refresh'" )[0]['used'] );
		$this->assertSame( 200, $this->refresh_request( $first['refresh_token'] )->get_status(), 'retry works' );
	}

	// -- R3-004: CORS headers -------------------------------------------------------------------

	public function test_cors_headers_on_token_and_revoke_are_a_credential_less_wildcard(): void {
		foreach ( array( '/nexoforge/oauth/token', '/nexoforge/oauth/revoke' ) as $route ) {
			$emitted = array();
			$endpoint = new TokenEndpoint( static function ( string $name, ?string $value ) use ( &$emitted ): void {
				$emitted[] = array( $name, $value );
			} );
			$this->assertTrue( $endpoint->send_cors( false, null, new \WP_REST_Request( 'POST', $route ) ) === false );

			$this->assertContains( array( 'Access-Control-Allow-Credentials', null ), $emitted, $route . ' removes the credentials header' );
			$this->assertContains( array( 'Access-Control-Allow-Origin', '*' ), $emitted, $route );
			$this->assertContains( array( 'Access-Control-Allow-Methods', 'POST, OPTIONS' ), $emitted, $route );
			$this->assertContains( array( 'Access-Control-Allow-Headers', 'Content-Type' ), $emitted, $route );
			foreach ( $emitted as $line ) {
				$this->assertFalse( 'Access-Control-Allow-Credentials' === $line[0] && null !== $line[1], 'never allows credentials' );
			}
		}
	}

	public function test_cors_is_not_added_to_other_routes(): void {
		$emitted  = array();
		$endpoint = new TokenEndpoint( static function ( string $name, ?string $value ) use ( &$emitted ): void {
			$emitted[] = $name;
		} );
		$endpoint->send_cors( false, null, new \WP_REST_Request( 'POST', '/nexoforge/mcp' ) );
		$this->assertSame( array(), $emitted );
	}
}
