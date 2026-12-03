<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\ClientRepository;
use NexoForge\OAuth\Endpoints;
use NexoForge\OAuth\Metadata;
use NexoForge\OAuth\Registration;
use NexoForge\OAuth\Schema;
use NexoForge\OAuth\TokenEndpoint;
use WP_UnitTestCase;

/** Dynamic Client Registration (RFC 7591), public clients only. */
final class RegistrationTest extends WP_UnitTestCase {

	use OAuthFlow;

	private const ROUTE = '/nexoforge/oauth/register';

	public function set_up(): void {
		parent::set_up();
		rest_get_server();
		$this->set_up_oauth();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
	}

	public function tear_down(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->tear_down_oauth();
		parent::tear_down();
	}

	/** @param mixed $body */
	private function register( $body, bool $raw = false ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $raw ? (string) $body : (string) wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	/** @return array<string,mixed> */
	private function metadata( array $extra = array() ): array {
		return array_merge( array(
			'client_name'   => 'My Desktop App',
			'redirect_uris' => array( 'http://127.0.0.1:8123/callback', 'https://app.example/callback' ),
		), $extra );
	}

	private function count_clients( string $source = 'dcr' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::clients_table() . ' WHERE source = %s', $source ) ); // phpcs:ignore
	}

	private function assertRejected( \WP_REST_Response $response, string $error, int $status = 400, string $message = '' ): void {
		$data = (array) $response->get_data();
		$this->assertSame( $status, $response->get_status(), $message . ' ' . wp_json_encode( $data ) );
		$this->assertSame( $error, $data['error'] ?? null, $message );
		$this->assertArrayHasKey( 'error_description', $data, $message );
		$this->assertNotSame( '', (string) $data['error_description'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? '', $message );
	}

	// -- Success ----------------------------------------------------------------------------------

	public function test_registration_returns_201_with_the_rfc7591_fields(): void {
		$before   = time();
		$response = $this->register( $this->metadata( array(
			'token_endpoint_auth_method' => 'none',
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
		) ) );
		$data = (array) $response->get_data();

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'no-cache', $response->get_headers()['Pragma'] );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{30,64}$/', $data['client_id'] );
		$this->assertGreaterThanOrEqual( $before, $data['client_id_issued_at'] );
		$this->assertLessThanOrEqual( time(), $data['client_id_issued_at'] );
		$this->assertSame( 'My Desktop App', $data['client_name'] );
		$this->assertSame( array( 'http://127.0.0.1:8123/callback', 'https://app.example/callback' ), $data['redirect_uris'] );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $data['grant_types'] );
		$this->assertSame( array( 'code' ), $data['response_types'] );
		$this->assertSame( 'none', $data['token_endpoint_auth_method'] );
		$this->assertArrayNotHasKey( 'client_secret', $data );

		$stored = ( new ClientRepository() )->find( $data['client_id'] );
		$this->assertNotNull( $stored );
		$this->assertSame( 'dcr', $stored->source );
		$this->assertSame( 'My Desktop App', $stored->name );
		$this->assertSame( $data['redirect_uris'], $stored->redirect_uris );
		$this->assertNull( $stored->last_used );
	}

	public function test_defaults_when_only_redirect_uris_are_sent(): void {
		$response = $this->register( array( 'redirect_uris' => array( 'https://app.example/callback' ) ) );
		$data     = (array) $response->get_data();

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'none', $data['token_endpoint_auth_method'] );
		$this->assertSame( array( 'authorization_code' ), $data['grant_types'] );
		$this->assertSame( array( 'code' ), $data['response_types'] );
		$this->assertNotSame( '', $data['client_name'], 'unnamed apps get a placeholder name' );
	}

	public function test_every_registration_gets_a_different_unguessable_client_id(): void {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = ( (array) $this->register( $this->metadata() )->get_data() )['client_id'];
		}
		$this->assertCount( 5, array_unique( $ids ) );
		foreach ( $ids as $id ) {
			$this->assertGreaterThanOrEqual( 30, strlen( $id ) );
		}
	}

	public function test_client_name_is_sanitised_and_capped(): void {
		$data = (array) $this->register( $this->metadata( array( 'client_name' => "<script>alert(1)</script><b>Bold</b>\n  App " . str_repeat( 'x', 300 ) ) ) )->get_data();
		$this->assertStringNotContainsString( '<', $data['client_name'] );
		$this->assertStringNotContainsString( "\n", $data['client_name'] );
		$this->assertLessThanOrEqual( 100, mb_strlen( $data['client_name'] ) );
		$this->assertStringContainsString( 'Bold', $data['client_name'] );
		$this->assertSame( $data['client_name'], ( new ClientRepository() )->find( $data['client_id'] )->name );
	}

	public function test_unknown_metadata_fields_are_ignored_and_never_stored_or_echoed(): void {
		$data = (array) $this->register( $this->metadata( array( 'logo_uri' => 'https://x.example/l.png', 'scope' => 'admin', 'client_secret' => 'x' ) ) )->get_data();
		$this->assertArrayNotHasKey( 'scope', $data );
		$this->assertArrayNotHasKey( 'logo_uri', $data );
		$this->assertArrayNotHasKey( 'client_secret', $data );
	}

	// -- Rejections -------------------------------------------------------------------------------

	/** @return array<string,array{0:mixed,1:string}> */
	public static function bad_metadata(): array {
		$ok = array( 'redirect_uris' => array( 'https://app.example/cb' ) );
		return array(
			'no redirect_uris'          => array( array(), 'invalid_redirect_uri' ),
			'empty redirect_uris'       => array( array( 'redirect_uris' => array() ), 'invalid_redirect_uri' ),
			'redirect_uris string'      => array( array( 'redirect_uris' => 'https://app.example/cb' ), 'invalid_redirect_uri' ),
			'redirect_uris non-string'  => array( array( 'redirect_uris' => array( 5 ) ), 'invalid_redirect_uri' ),
			'http remote redirect'      => array( array( 'redirect_uris' => array( 'http://app.example/cb' ) ), 'invalid_redirect_uri' ),
			'javascript redirect'       => array( array( 'redirect_uris' => array( 'javascript:alert(1)' ) ), 'invalid_redirect_uri' ),
			'fragment redirect'         => array( array( 'redirect_uris' => array( 'https://app.example/cb#x' ) ), 'invalid_redirect_uri' ),
			'relative redirect'         => array( array( 'redirect_uris' => array( '/cb' ) ), 'invalid_redirect_uri' ),
			'one bad among good'        => array( array( 'redirect_uris' => array( 'https://app.example/cb', 'http://evil.example/cb' ) ), 'invalid_redirect_uri' ),
			'too many redirects'        => array( array( 'redirect_uris' => array_map( static fn( $i ) => 'https://app.example/cb' . $i, range( 1, 11 ) ) ), 'invalid_redirect_uri' ),
			'secret basic'              => array( $ok + array( 'token_endpoint_auth_method' => 'client_secret_basic' ), 'invalid_client_metadata' ),
			'secret post'               => array( $ok + array( 'token_endpoint_auth_method' => 'client_secret_post' ), 'invalid_client_metadata' ),
			'private key jwt'           => array( $ok + array( 'token_endpoint_auth_method' => 'private_key_jwt' ), 'invalid_client_metadata' ),
			'auth method not string'    => array( $ok + array( 'token_endpoint_auth_method' => array( 'none' ) ), 'invalid_client_metadata' ),
			'grant password'            => array( $ok + array( 'grant_types' => array( 'password' ) ), 'invalid_client_metadata' ),
			'grant implicit'            => array( $ok + array( 'grant_types' => array( 'implicit' ) ), 'invalid_client_metadata' ),
			'grant client_credentials'  => array( $ok + array( 'grant_types' => array( 'client_credentials' ) ), 'invalid_client_metadata' ),
			'grant mixed bad'           => array( $ok + array( 'grant_types' => array( 'authorization_code', 'password' ) ), 'invalid_client_metadata' ),
			'grant empty'               => array( $ok + array( 'grant_types' => array() ), 'invalid_client_metadata' ),
			'grant string'              => array( $ok + array( 'grant_types' => 'authorization_code' ), 'invalid_client_metadata' ),
			'response token'            => array( $ok + array( 'response_types' => array( 'token' ) ), 'invalid_client_metadata' ),
			'response mixed bad'        => array( $ok + array( 'response_types' => array( 'code', 'token' ) ), 'invalid_client_metadata' ),
			'response empty'            => array( $ok + array( 'response_types' => array() ), 'invalid_client_metadata' ),
			'name not string'           => array( $ok + array( 'client_name' => array( 'x' ) ), 'invalid_client_metadata' ),
		);
	}

	/**
	 * @dataProvider bad_metadata
	 * @param array<string,mixed> $body
	 */
	public function test_invalid_metadata_is_rejected_with_400_and_nothing_is_stored( array $body, string $error ): void {
		$before = $this->count_clients();
		$this->assertRejected( $this->register( $body ), $error );
		$this->assertSame( $before, $this->count_clients() );
	}

	public function test_a_body_that_is_not_a_json_object_is_rejected(): void {
		foreach ( array( '', 'not json', '[1,2]', '"x"', '5' ) as $raw ) {
			$this->assertRejected( $this->register( $raw, true ), 'invalid_client_metadata', 400, $raw );
		}
		$this->assertSame( 0, $this->count_clients() );
	}

	// -- Abuse limits -----------------------------------------------------------------------------

	public function test_each_ip_may_register_ten_clients_per_hour(): void {
		for ( $i = 1; $i <= Registration::IP_LIMIT; $i++ ) {
			$this->assertSame( 201, $this->register( $this->metadata() )->get_status(), 'registration ' . $i );
		}
		$blocked = $this->register( $this->metadata() );
		$this->assertRejected( $blocked, 'temporarily_unavailable', 429 );
		$this->assertGreaterThan( 0, (int) ( $blocked->get_headers()['Retry-After'] ?? 0 ) );
		$this->assertSame( Registration::IP_LIMIT, $this->count_clients() );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
		$this->assertSame( 201, $this->register( $this->metadata() )->get_status(), 'another address is unaffected' );
	}

	public function test_rejected_attempts_count_towards_the_ip_limit(): void {
		for ( $i = 1; $i <= Registration::IP_LIMIT; $i++ ) {
			$this->assertSame( 400, $this->register( array() )->get_status() );
		}
		$this->assertSame( 429, $this->register( $this->metadata() )->get_status() );
	}

	public function test_the_limit_key_is_a_hash_not_the_raw_ip(): void {
		$this->register( $this->metadata() );
		global $wpdb;
		$rows = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%transient%nexoforge%' OR option_value LIKE '%203.0.113.7%'" ); // phpcs:ignore
		foreach ( $rows as $name ) {
			$this->assertStringNotContainsString( '203.0.113.7', $name );
		}
		$this->assertSame( array(), $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%203.0.113.7%'" ) ); // phpcs:ignore
	}

	public function test_unused_dcr_clients_are_capped_globally(): void {
		$repo = new ClientRepository();
		for ( $i = 0; $i < Registration::UNUSED_CAP; $i++ ) {
			$repo->create( 'dcr-' . $i, 'App ' . $i, array( 'https://app.example/cb' ), 'dcr' );
		}
		$this->assertRejected( $this->register( $this->metadata() ), 'temporarily_unavailable', 503 );
		$this->assertSame( Registration::UNUSED_CAP, $this->count_clients() );

		// A client that has been used no longer counts as unused; clients of other sources never do.
		$repo->touch( 'dcr-0' );
		$repo->create( 'cimd-x', 'C', array( 'https://app.example/cb' ), 'cimd' );
		$this->assertSame( 201, $this->register( $this->metadata() )->get_status() );
		$this->assertSame( 503, $this->register( $this->metadata() )->get_status() );
	}

	public function test_the_daily_purge_removes_only_dcr_clients_never_used_for_30_days(): void {
		global $wpdb;
		$repo = new ClientRepository();
		foreach ( array( 'old-unused', 'old-used', 'new-unused', 'old-cimd', 'old-test' ) as $id ) {
			$repo->create( $id, $id, array( 'https://app.example/cb' ), 'old-cimd' === $id ? 'cimd-x' : ( 'old-test' === $id ? 'test' : 'dcr' ) );
		}
		$repo->touch( 'old-used' );
		$old = time() - 31 * DAY_IN_SECONDS;
		foreach ( array( 'old-unused', 'old-used', 'old-test' ) as $id ) {
			$wpdb->update( Schema::clients_table(), array( 'created_at' => $old ), array( 'client_id' => $id ) );
		}
		$wpdb->update( Schema::clients_table(), array( 'created_at' => time() - 29 * DAY_IN_SECONDS ), array( 'client_id' => 'new-unused' ) );

		Schema::purge();

		$this->assertNull( $repo->find( 'old-unused' ) );
		$this->assertNotNull( $repo->find( 'old-used' ) );
		$this->assertNotNull( $repo->find( 'new-unused' ) );
		$this->assertNotNull( $repo->find( 'old-test' ) );
		$this->assertNotNull( $repo->find_stored( 'old-cimd' ), 'only DCR clients are purged by this rule' );
	}

	// -- CORS, routing, metadata --------------------------------------------------------------------

	public function test_cors_for_register_matches_the_token_endpoint(): void {
		$endpoint = new TokenEndpoint();
		$this->assertSame( $endpoint->cors_headers( '/nexoforge/oauth/token' ), $endpoint->cors_headers( self::ROUTE ) );

		$emitted  = array();
		$endpoint = new TokenEndpoint( static function ( string $name, ?string $value ) use ( &$emitted ): void {
			$emitted[] = array( $name, $value );
		} );
		$endpoint->send_cors( false, null, new \WP_REST_Request( 'POST', self::ROUTE ) );
		$this->assertContains( array( 'Access-Control-Allow-Credentials', null ), $emitted );
		$this->assertContains( array( 'Access-Control-Allow-Origin', '*' ), $emitted );
	}

	public function test_the_advertised_registration_endpoint_is_the_registered_route(): void {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( self::ROUTE, $routes );
		$this->assertSame( rest_url( 'nexoforge' . '/oauth/register' ), Endpoints::registration_endpoint() );
		$document = ( new Metadata() )->authorization_server();
		$this->assertSame( Endpoints::registration_endpoint(), $document['registration_endpoint'] );
		$this->assertTrue( $document['client_id_metadata_document_supported'] );
		$this->assertSame( array( 'none' ), $document['token_endpoint_auth_methods_supported'] );

		$methods = array_keys( $routes[ self::ROUTE ][0]['methods'] );
		$this->assertSame( array( 'POST' ), $methods );
	}

	// -- End to end -----------------------------------------------------------------------------------

	public function test_a_registered_client_completes_authorize_then_token_then_refresh(): void {
		$client = (array) $this->register( $this->metadata( array( 'grant_types' => array( 'authorization_code', 'refresh_token' ) ) ) )->get_data();
		$over   = array( 'client_id' => $client['client_id'], 'redirect_uri' => 'https://app.example/callback' );

		$pkce = $this->pkce();
		$consent = $this->authorize( $this->auth_params( $pkce['challenge'], $over + array( 'scope' => 'nexoforge offline_access' ) ) );
		$this->assertSame( 'page', $consent['kind'] );
		$this->assertStringContainsString( 'My Desktop App', $consent['html'] );
		$this->assertStringNotContainsString( 'The name and identity of this app come from', $consent['html'], 'DCR names are self-asserted but there is no domain to show' );

		$code = $this->get_code( $pkce['challenge'], $over + array( 'scope' => 'nexoforge offline_access' ) );
		$data = $this->exchange( $code, $pkce['verifier'], $over );
		$this->assertArrayHasKey( 'access_token', $data, (string) wp_json_encode( $data ) );
		$this->assertArrayHasKey( 'refresh_token', $data );

		$refreshed = (array) $this->token_request( array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $data['refresh_token'],
			'client_id'     => $client['client_id'],
		) )->get_data();
		$this->assertArrayHasKey( 'access_token', $refreshed );

		$this->assertNotNull( ( new ClientRepository() )->find( $client['client_id'] )->last_used );
		$this->assertSame( 0, $this->count_unused_after_use() );
	}

	private function count_unused_after_use(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::clients_table() . " WHERE source = 'dcr' AND last_used IS NULL" ); // phpcs:ignore
	}
}
