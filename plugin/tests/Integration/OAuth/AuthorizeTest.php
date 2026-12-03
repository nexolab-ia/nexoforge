<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\Access\AiUser;
use NexoForge\OAuth\Authorize;
use NexoForge\OAuth\ClientRepository;
use NexoForge\OAuth\Endpoints;
use WP_UnitTestCase;

final class AuthorizeTest extends WP_UnitTestCase {

	use OAuthFlow;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_oauth();
	}

	public function tear_down(): void {
		$this->tear_down_oauth();
		parent::tear_down();
	}

	private function challenge(): string {
		return $this->pkce()['challenge'];
	}

	public function test_handler_is_hooked_on_template_redirect_and_ignores_other_requests(): void {
		global $wp_filter;
		$hooked = false;
		foreach ( $wp_filter['template_redirect']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				$hooked = $hooked || ( is_array( $fn ) && $fn[0] instanceof Authorize && 'maybe_handle' === $fn[1] );
			}
		}
		$this->assertTrue( $hooked );
		$_GET = array();
		( new Authorize() )->maybe_handle(); // no query var: returns without output or redirect.
		$this->assertSame( array(), $this->rows() );
	}

	public function test_unknown_client_shows_an_error_page_and_never_redirects(): void {
		$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'client_id' => 'https://nobody.example/c.json' ) ) );
		$this->assertSame( 'page', $result['kind'] );
		$this->assertSame( 400, $result['status'] );
		$this->assertStringNotContainsString( 'name="decision"', $result['html'] );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_missing_client_or_redirect_uri_shows_an_error_page(): void {
		foreach ( array( 'client_id', 'redirect_uri' ) as $drop ) {
			$result = $this->authorize( $this->auth_params( $this->challenge(), array( $drop => null ) ) );
			$this->assertSame( 'page', $result['kind'], $drop );
			$this->assertSame( 400, $result['status'], $drop );
		}
	}

	public function test_redirect_uri_must_match_exactly(): void {
		foreach ( array(
			self::CALLBACK . '/',
			self::CALLBACK . '?x=1',
			'http://app.example/callback',
			'https://app.example:8443/callback',
			'https://evil.example/callback',
			'https://app.example/Callback',
			'https://app.example/callback#frag',
			'',
		) as $uri ) {
			$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'redirect_uri' => $uri ) ) );
			$this->assertSame( 'page', $result['kind'], 'uri ' . $uri );
			$this->assertSame( 400, $result['status'], 'uri ' . $uri );
		}
		$ok = $this->authorize( $this->auth_params( $this->challenge() ) );
		$this->assertSame( 'page', $ok['kind'] );
		$this->assertSame( 200, $ok['status'] );
		$this->assertStringContainsString( 'name="decision"', $ok['html'] );
	}

	public function test_loopback_redirect_uris_match_ignoring_the_port_only(): void {
		$repo = new ClientRepository();
		foreach ( array( 'http://localhost/callback', 'http://127.0.0.1/callback', 'http://[::1]/callback' ) as $i => $registered ) {
			$id = 'https://loop' . $i . '.example/c.json';
			$repo->create( $id, 'Loop', array( $registered ), 'test' );
			$host = wp_parse_url( $registered, PHP_URL_HOST );
			$host = str_contains( $host, ':' ) ? '[' . trim( $host, '[]' ) . ']' : $host;

			foreach ( array( 'http://' . $host . ':54321/callback', 'http://' . $host . '/callback', 'http://' . $host . ':1/callback' ) as $uri ) {
				$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'client_id' => $id, 'redirect_uri' => $uri ) ) );
				$this->assertSame( 'page', $result['kind'], $uri );
				$this->assertSame( 200, $result['status'], $uri );
			}
			foreach ( array( 'http://' . $host . ':54321/other', 'https://' . $host . ':54321/callback', 'http://evil.example:54321/callback', 'http://' . $host . ':54321/callback?x=1' ) as $uri ) {
				$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'client_id' => $id, 'redirect_uri' => $uri ) ) );
				$this->assertSame( 400, $result['status'], $uri );
			}
		}
	}

	public function test_port_is_not_ignored_for_non_loopback_hosts(): void {
		( new ClientRepository() )->create( 'https://lan.example/c.json', 'Lan', array( 'http://192.168.0.5/callback', 'http://localhost.evil.example/callback' ), 'test' );
		foreach ( array( 'http://192.168.0.5:3000/callback', 'http://localhost.evil.example:3000/callback' ) as $uri ) {
			$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'client_id' => 'https://lan.example/c.json', 'redirect_uri' => $uri ) ) );
			$this->assertSame( 400, $result['status'], $uri );
		}
	}

	/** @return array<string,array{0:array<string,?string>,1:string}> */
	public static function redirect_errors(): array {
		return array(
			'wrong response_type'  => array( array( 'response_type' => 'token' ), 'unsupported_response_type' ),
			'no response_type'     => array( array( 'response_type' => null ), 'invalid_request' ),
			'no challenge'         => array( array( 'code_challenge' => null ), 'invalid_request' ),
			'malformed challenge'  => array( array( 'code_challenge' => 'short' ), 'invalid_request' ),
			'plain method'         => array( array( 'code_challenge_method' => 'plain' ), 'invalid_request' ),
			'no method'            => array( array( 'code_challenge_method' => null ), 'invalid_request' ),
			'lowercase method'     => array( array( 'code_challenge_method' => 's256' ), 'invalid_request' ),
			'unknown scope'        => array( array( 'scope' => 'nexoforge admin' ), 'invalid_scope' ),
			'resource mismatch'    => array( array( 'resource' => 'https://other.example/mcp' ), 'invalid_target' ),
			'resource prefix'      => array( array( 'resource' => 'REST_URL_PLACEHOLDER/' ), 'invalid_target' ),
		);
	}

	/**
	 * @dataProvider redirect_errors
	 * @param array<string,?string> $overrides
	 */
	public function test_other_errors_redirect_with_rfc6749_params(array $overrides, string $error): void {
		if ( ( $overrides['resource'] ?? '' ) === 'REST_URL_PLACEHOLDER/' ) {
			$overrides['resource'] = Endpoints::resource() . '/';
		}
		$result = $this->authorize( $this->auth_params( $this->challenge(), $overrides ) );
		$this->assertSame( 'redirect', $result['kind'] );
		$this->assertStringStartsWith( self::CALLBACK . '?', $result['location'] );
		$query = $this->query_of( $result['location'] );
		$this->assertSame( $error, $query['error'] );
		$this->assertNotSame( '', $query['error_description'] );
		$this->assertSame( 'st4te-xyz', $query['state'] );
		$this->assertSame( Endpoints::issuer(), $query['iss'] );
		$this->assertArrayNotHasKey( 'code', $query );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_error_redirects_keep_an_existing_query_string_on_the_callback(): void {
		( new ClientRepository() )->create( 'https://q.example/c.json', 'Q', array( 'https://q.example/cb?tenant=1' ), 'test' );
		$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'client_id' => 'https://q.example/c.json', 'redirect_uri' => 'https://q.example/cb?tenant=1', 'response_type' => 'token' ) ) );
		$query  = $this->query_of( $result['location'] );
		$this->assertSame( '1', $query['tenant'] );
		$this->assertSame( 'unsupported_response_type', $query['error'] );
	}

	public function test_valid_scope_variants_and_resource_are_accepted(): void {
		foreach ( array( null, 'nexoforge', 'nexoforge offline_access', 'offline_access nexoforge' ) as $scope ) {
			$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'scope' => $scope, 'resource' => Endpoints::resource() ) ) );
			$this->assertSame( 'page', $result['kind'], (string) $scope );
			$this->assertSame( 200, $result['status'] );
		}
	}

	public function test_not_logged_in_goes_through_wp_login_and_back(): void {
		wp_set_current_user( 0 );
		$_SERVER['REQUEST_URI'] = '/?nexoforge_oauth=authorize&client_id=abc';
		$result = $this->authorize( $this->auth_params( $this->challenge() ) );
		$this->assertSame( 'redirect', $result['kind'] );
		$this->assertStringStartsWith( wp_login_url(), $result['location'] );
		$query = $this->query_of( $result['location'] );
		$this->assertStringContainsString( 'nexoforge_oauth=authorize', $query['redirect_to'] );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_logged_in_user_without_manage_options_gets_an_access_denied_page(): void {
		foreach ( array( 'editor', 'subscriber' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$result = $this->authorize( $this->auth_params( $this->challenge() ) );
			$this->assertSame( 'page', $result['kind'], $role );
			$this->assertSame( 403, $result['status'], $role );
			$this->assertStringNotContainsString( 'name="decision"', $result['html'] );
		}
		$this->assertSame( array(), $this->rows() );
	}

	public function test_consent_page_content_and_security_headers(): void {
		$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'scope' => 'nexoforge offline_access', 'resource' => Endpoints::resource() ) ) );
		$html   = $result['html'];

		$this->assertSame( 200, $result['status'] );
		$this->assertStringContainsString( 'Acme &amp; &quot;Co&quot; ≤ 3', $html, 'app name escaped' );
		$this->assertStringContainsString( 'app.example', $html, 'redirect host' );
		$this->assertStringContainsString( 'limited', $html );
		$this->assertStringContainsString( '<form method="post"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertSame( 1, preg_match( '#<button[^>]*name="decision"[^>]*value="approve"#', $html ) );
		$this->assertSame( 1, preg_match( '#<button[^>]*name="decision"[^>]*value="deny"#', $html ) );

		$fields = $this->form_fields( $html );
		$this->assertSame( self::CLIENT, $fields['client_id'] );
		$this->assertSame( self::CALLBACK, $fields['redirect_uri'] );
		$this->assertSame( 'st4te-xyz', $fields['state'] );
		$this->assertSame( 'nexoforge offline_access', $fields['scope'] );

		$headers = $result['headers'];
		$this->assertSame( 'DENY', $headers['X-Frame-Options'] );
		$this->assertSame( "frame-ancestors 'none'", $headers['Content-Security-Policy'] );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertSame( 'no-cache', $headers['Pragma'] );
	}

	public function test_consent_page_states_what_the_current_write_mode_allows(): void {
		$notes = array(
			'direct'    => 'Publish content, unless you restrict it',
			'drafts'    => 'Save drafts only',
			'proposals' => 'Propose changes only',
		);
		foreach ( $notes as $mode => $note ) {
			( new \NexoForge\Access\WriteMode() )->set( $mode );
			$html = $this->authorize( $this->auth_params( $this->challenge(), array( 'resource' => Endpoints::resource() ) ) )['html'];
			$this->assertStringContainsString( $note, $html, $mode );
			foreach ( array_diff_key( $notes, array( $mode => true ) ) as $other ) {
				$this->assertStringNotContainsString( $other, $html, $mode );
			}
		}
	}

	public function test_error_pages_also_send_framing_and_cache_headers(): void {
		$result = $this->authorize( $this->auth_params( $this->challenge(), array( 'client_id' => 'https://nobody.example/c.json' ) ) );
		$this->assertSame( 'DENY', $result['headers']['X-Frame-Options'] );
		$this->assertStringContainsString( 'no-store', $result['headers']['Cache-Control'] );
	}

	public function test_consent_is_translated_to_spanish(): void {
		switch_to_locale( 'es_ES' );
		try {
			$result = $this->authorize( $this->auth_params( $this->challenge() ) );
		} finally {
			restore_previous_locale();
		}
		$this->assertStringContainsString( 'Aprobar', $result['html'] );
		$this->assertStringContainsString( 'Denegar', $result['html'] );
		$this->assertStringNotContainsString( '>Approve<', $result['html'] );
	}

	public function test_no_ai_user_or_access_off_explains_and_issues_nothing(): void {
		update_option( AiUser::ACCESS_OPTION, '0' );
		foreach ( array( 'GET', 'POST' ) as $method ) {
			$params = $this->auth_params( $this->challenge() );
			if ( 'POST' === $method ) {
				update_option( AiUser::ACCESS_OPTION, '1' );
				$consent = $this->authorize( $params );
				$params  = $this->form_fields( $consent['html'] ) + array( 'decision' => 'approve' );
				update_option( AiUser::ACCESS_OPTION, '0' );
			}
			$result = $this->authorize( $params, $method );
			$this->assertSame( 'page', $result['kind'], $method );
			$this->assertStringNotContainsString( 'name="decision"', $result['html'] );
			$this->assertStringContainsString( 'AI access is switched off', $result['html'] );
		}
		$this->assertSame( array(), $this->rows() );

		update_option( AiUser::ACCESS_OPTION, '1' );
		( new AiUser() )->delete_ai_user( $this->admin_id );
		$result = $this->authorize( $this->auth_params( $this->challenge() ) );
		$this->assertSame( 'page', $result['kind'] );
		$this->assertStringContainsString( 'no AI user', $result['html'] );
		$this->assertStringNotContainsString( 'name="decision"', $result['html'] );

		// Fails closed on any value other than exactly '1'.
		( new AiUser() )->create_ai_user();
		update_option( AiUser::ACCESS_OPTION, 'yes' );
		$this->assertStringNotContainsString( 'name="decision"', $this->authorize( $this->auth_params( $this->challenge() ) )['html'] );
	}

	public function test_approve_issues_a_one_time_code_bound_to_the_request(): void {
		$pkce     = $this->pkce();
		$location = $this->approve( $pkce['challenge'], array( 'scope' => 'nexoforge offline_access', 'resource' => Endpoints::resource() ) );

		$this->assertStringStartsWith( self::CALLBACK . '?', $location );
		$query = $this->query_of( $location );
		$this->assertSame( 'st4te-xyz', $query['state'] );
		$this->assertSame( Endpoints::issuer(), $query['iss'] );
		$this->assertGreaterThanOrEqual( 43, strlen( $query['code'] ), '>= 256 bits of entropy in base64url' );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $query['code'] );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		$this->assertSame( 'code', $row['type'] );
		$this->assertSame( hash( 'sha256', $query['code'] ), $row['token_hash'] );
		$this->assertSame( self::CLIENT, $row['client_id'] );
		$this->assertSame( self::CALLBACK, $row['redirect_uri'] );
		$this->assertSame( $pkce['challenge'], $row['code_challenge'] );
		$this->assertSame( Endpoints::resource(), $row['resource'] );
		$this->assertSame( 'nexoforge offline_access', $row['scope'] );
		$this->assertSame( (string) $this->admin_id, $row['user_id'] );
		$this->assertSame( '0', $row['revoked'] );
		$this->assertSame( '0', $row['used'] );
		$this->assertEqualsWithDelta( time() + 60, (int) $row['expires_at'], 5 );
		$this->assertNotSame( '', $row['family_id'] );
	}

	public function test_default_scope_is_nexoforge_and_codes_are_unique(): void {
		$a = $this->query_of( $this->approve( $this->challenge() ) )['code'];
		$b = $this->query_of( $this->approve( $this->challenge() ) )['code'];
		$this->assertNotSame( $a, $b );
		foreach ( $this->rows() as $row ) {
			$this->assertSame( 'nexoforge', $row['scope'] );
			$this->assertSame( Endpoints::resource(), $row['resource'], 'resource defaults to the MCP endpoint' );
		}
	}

	public function test_deny_redirects_with_access_denied_and_issues_nothing(): void {
		$consent            = $this->authorize( $this->auth_params( $this->challenge() ) );
		$fields             = $this->form_fields( $consent['html'] );
		$fields['decision'] = 'deny';
		$result             = $this->authorize( $fields, 'POST' );

		$this->assertSame( 'redirect', $result['kind'] );
		$query = $this->query_of( $result['location'] );
		$this->assertSame( 'access_denied', $query['error'] );
		$this->assertSame( 'st4te-xyz', $query['state'] );
		$this->assertSame( Endpoints::issuer(), $query['iss'] );
		$this->assertArrayNotHasKey( 'code', $query );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_post_without_a_valid_nonce_or_decision_issues_nothing(): void {
		$consent = $this->authorize( $this->auth_params( $this->challenge() ) );
		$fields  = $this->form_fields( $consent['html'] );

		foreach ( array( 'bad', '' ) as $nonce ) {
			$result = $this->authorize( array_merge( $fields, array( '_wpnonce' => $nonce, 'decision' => 'approve' ) ), 'POST' );
			$this->assertSame( 'page', $result['kind'], 'nonce "' . $nonce . '"' );
			$this->assertSame( 403, $result['status'] );
		}
		$no_nonce = $fields;
		unset( $no_nonce['_wpnonce'] );
		$this->assertSame( 'page', $this->authorize( array_merge( $no_nonce, array( 'decision' => 'approve' ) ), 'POST' )['kind'] );

		foreach ( array( '', 'maybe', 'APPROVE' ) as $decision ) {
			$result = $this->authorize( array_merge( $fields, array( 'decision' => $decision ) ), 'POST' );
			$this->assertNotSame( 'none', $result['kind'] );
			$this->assertStringNotContainsString( 'code=', $result['location'] );
		}
		$this->assertSame( array(), $this->rows() );
	}

	public function test_nonce_is_bound_to_the_request_it_was_shown_for(): void {
		$consent = $this->authorize( $this->auth_params( $this->challenge() ) );
		$fields  = $this->form_fields( $consent['html'] );
		$fields['code_challenge'] = $this->challenge(); // attacker swaps the challenge.
		$result = $this->authorize( array_merge( $fields, array( 'decision' => 'approve' ) ), 'POST' );
		$this->assertSame( 'page', $result['kind'] );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_non_admin_cannot_approve_even_with_a_valid_nonce(): void {
		$consent = $this->authorize( $this->auth_params( $this->challenge() ) );
		$fields  = $this->form_fields( $consent['html'] );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$fields['_wpnonce'] = wp_create_nonce( 'nexoforge_oauth_authorize_' . substr( hash( 'sha256', self::CLIENT . '|' . self::CALLBACK . '|' . $fields['code_challenge'] ), 0, 16 ) );
		$result = $this->authorize( array_merge( $fields, array( 'decision' => 'approve' ) ), 'POST' );

		$this->assertSame( 'page', $result['kind'] );
		$this->assertSame( 403, $result['status'] );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_post_revalidates_the_request(): void {
		$consent = $this->authorize( $this->auth_params( $this->challenge() ) );
		$fields  = $this->form_fields( $consent['html'] );
		$fields['redirect_uri'] = 'https://evil.example/callback';
		$result = $this->authorize( array_merge( $fields, array( 'decision' => 'approve' ) ), 'POST' );
		$this->assertSame( 'page', $result['kind'] );
		$this->assertSame( 400, $result['status'] );
		$this->assertSame( array(), $this->rows() );
	}

	/** @return array<string,array{0:string}> */
	public static function terminating_helpers(): array {
		return array( array( 'redirect_to_client' ), array( 'error_page' ), array( 'page' ), array( 'consent_page' ) );
	}

	/** @dataProvider terminating_helpers */
	public function test_terminating_helpers_declare_that_they_never_return( string $method ): void {
		$type = ( new \ReflectionMethod( Authorize::class, $method ) )->getReturnType();
		$this->assertSame( 'never', (string) $type, $method );
	}
}
