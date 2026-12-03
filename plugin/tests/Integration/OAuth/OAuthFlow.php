<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\Access\AiUser;
use NexoForge\OAuth\Authorize;
use NexoForge\OAuth\ClientRepository;
use NexoForge\OAuth\Endpoints;
use NexoForge\OAuth\Schema;
use WP_REST_Request;

/**
 * Helpers that drive the OAuth flow through its public interfaces: the authorize page handler
 * (superglobals in, redirect/HTML out) and the REST endpoints.
 */
trait OAuthFlow {

	protected const CLIENT   = 'https://app.example/client.json';
	protected const CALLBACK = 'https://app.example/callback';

	protected int $admin_id = 0;

	protected function set_up_oauth(): void {
		delete_option( AiUser::ACCESS_OPTION );
		delete_option( AiUser::DRAFT_OPTION );
		delete_option( \NexoForge\Access\WriteMode::OPTION );
		( new AiUser() )->create_ai_user();
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		( new ClientRepository() )->create( self::CLIENT, 'Acme & "Co" ≤ 3', array( self::CALLBACK ), 'test' );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$_SERVER['HTTP_HOST']   = wp_parse_url( home_url(), PHP_URL_HOST );
		$_SERVER['REQUEST_URI'] = '/?nexoforge_oauth=authorize';
	}

	protected function tear_down_oauth(): void {
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$_POST = $_REQUEST = $_GET = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		wp_set_current_user( 0 );
	}

	public function catch_redirect( string $location ): string {
		throw new \RuntimeException( 'redirect:' . $location );
	}

	/** @return array{verifier:string,challenge:string} */
	protected function pkce( ?string $verifier = null ): array {
		$verifier = $verifier ?? rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		return array( 'verifier' => $verifier, 'challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ) );
	}

	/**
	 * @param array<string,string> $overrides Use null to drop a parameter.
	 * @return array<string,string>
	 */
	protected function auth_params( string $challenge, array $overrides = array() ): array {
		$params = array_merge(
			array(
				'response_type'         => 'code',
				'client_id'             => self::CLIENT,
				'redirect_uri'          => self::CALLBACK,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'state'                 => 'st4te-xyz',
			),
			$overrides
		);
		return array_filter( $params, static fn( $v ) => null !== $v );
	}

	/**
	 * Runs the authorize handler. Returns kind 'redirect' (location), 'page' (html + status).
	 *
	 * @param array<string,string> $params
	 * @return array{kind:string,location:string,html:string,status:int,headers:array<string,string>}
	 */
	protected function authorize( array $params, string $method = 'GET' ): array {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET                      = array( Endpoints::QUERY_VAR => 'authorize' );
		if ( 'GET' === $method ) {
			$_GET = array_merge( $_GET, $params );
			$_POST = array();
		} else {
			$_POST = $params;
		}
		$_REQUEST = array_merge( $_GET, $_POST );

		$handler = new Authorize();
		$out     = array( 'kind' => '', 'location' => '', 'html' => '', 'status' => 0, 'headers' => array() );
		try {
			$handler->handle();
			$out['kind'] = 'none';
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'redirect:', $e->getMessage() );
			$out['kind']     = 'redirect';
			$out['location'] = substr( $e->getMessage(), 9 );
		} catch ( \WPDieException $e ) {
			$out['kind'] = 'page';
			$out['html'] = $e->getMessage();
		}
		$out['status']  = $handler->status();
		$out['headers'] = $handler->headers();
		return $out;
	}

	/** @return array<string,string> */
	protected function query_of( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	/** @return array<string,string> hidden inputs of the consent form. */
	protected function form_fields( string $html ): array {
		preg_match_all( '#<input type="hidden" name="([^"]+)" value="([^"]*)"#', $html, $m, PREG_SET_ORDER );
		$fields = array();
		foreach ( $m as $row ) {
			$fields[ $row[1] ] = html_entity_decode( $row[2], ENT_QUOTES );
		}
		return $fields;
	}

	/**
	 * Consent GET then Approve POST. Returns the redirect location.
	 *
	 * @param array<string,string> $overrides
	 */
	protected function approve( string $challenge, array $overrides = array() ): string {
		$params  = $this->auth_params( $challenge, $overrides );
		$consent = $this->authorize( $params );
		$this->assertSame( 'page', $consent['kind'], $consent['location'] );
		$this->assertSame( 200, $consent['status'] );
		$fields             = $this->form_fields( $consent['html'] );
		$fields['decision'] = 'approve';
		$result             = $this->authorize( $fields, 'POST' );
		$this->assertSame( 'redirect', $result['kind'], $result['html'] );
		return $result['location'];
	}

	/** Full authorization, returns the code. */
	protected function get_code( string $challenge, array $overrides = array() ): string {
		$query = $this->query_of( $this->approve( $challenge, $overrides ) );
		$this->assertArrayHasKey( 'code', $query );
		return $query['code'];
	}

	/**
	 * @param array<string,mixed> $params
	 */
	protected function token_request( array $params, bool $json = false, string $route = '/nexoforge/oauth/token' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		if ( $json ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		} else {
			$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
			$request->set_body_params( $params );
		}
		return rest_get_server()->dispatch( $request );
	}

	/** @return array<string,mixed> */
	protected function exchange( string $code, string $verifier, array $extra = array() ): array {
		$response = $this->token_request( array_merge( array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'client_id'     => self::CLIENT,
			'redirect_uri'  => self::CALLBACK,
			'code_verifier' => $verifier,
		), $extra ) );
		return (array) $response->get_data();
	}

	/**
	 * Complete flow; returns the token response (access_token, refresh_token?, ...).
	 *
	 * @return array<string,mixed>
	 */
	protected function issue_tokens( string $scope = 'nexoforge offline_access' ): array {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'scope' => $scope ) );
		$data = $this->exchange( $code, $pkce['verifier'] );
		$this->assertArrayHasKey( 'access_token', $data, (string) wp_json_encode( $data ) );
		return $data;
	}

	/** @return array<string,mixed> */
	protected function refresh( string $refresh_token, array $extra = array() ): array {
		return (array) $this->token_request( array_merge( array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh_token,
			'client_id'     => self::CLIENT,
		), $extra ) )->get_data();
	}

	/** @return list<array<string,mixed>> */
	protected function rows( string $where = '1=1' ): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . Schema::tokens_table() . ' WHERE ' . $where, ARRAY_A ); // phpcs:ignore
	}
}
