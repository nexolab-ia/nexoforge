<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\ClientIp;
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
			'grant refresh only'        => array( $ok + array( 'grant_types' => array( 'refresh_token' ) ), 'invalid_client_metadata' ),
			'grant not a string'        => array( $ok + array( 'grant_types' => array( array( 'authorization_code' ) ) ), 'invalid_client_metadata' ),
			'grant mixed with non-string' => array( $ok + array( 'grant_types' => array( 'authorization_code', array( 'x' ) ) ), 'invalid_client_metadata' ),
			'grant only non-strings'    => array( $ok + array( 'grant_types' => array( 5, array( 'x' ) ) ), 'invalid_client_metadata' ),
			'grant empty'               => array( $ok + array( 'grant_types' => array() ), 'invalid_client_metadata' ),
			'grant string'              => array( $ok + array( 'grant_types' => 'authorization_code' ), 'invalid_client_metadata' ),
			'response token'            => array( $ok + array( 'response_types' => array( 'token' ) ), 'invalid_client_metadata' ),
			'response mixed with non-string' => array( $ok + array( 'response_types' => array( 'code', array( 'x' ) ) ), 'invalid_client_metadata' ),
			'response only non-strings' => array( $ok + array( 'response_types' => array( 5 ) ), 'invalid_client_metadata' ),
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

	public function test_addresses_inside_one_ipv6_slash_64_share_one_budget(): void {
		for ( $i = 1; $i <= Registration::IP_LIMIT; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '2001:db8:1234:5678:' . dechex( 0x1000 + $i ) . '::' . dechex( $i );
			$this->assertSame( 201, $this->register( $this->metadata() )->get_status(), 'registration ' . $i );
		}
		$_SERVER['REMOTE_ADDR'] = '2001:db8:1234:5678:ffff:ffff:ffff:ffff';
		$this->assertSame( 429, $this->register( $this->metadata() )->get_status(), 'a new address in the same /64 is out of budget' );
		$this->assertSame( Registration::IP_LIMIT, $this->count_clients() );

		$_SERVER['REMOTE_ADDR'] = '2001:db8:1234:5679::1';
		$this->assertSame( 201, $this->register( $this->metadata() )->get_status(), 'the next /64 is unaffected' );
	}

	public function test_ipv4_addresses_are_still_limited_one_by_one(): void {
		for ( $i = 1; $i <= Registration::IP_LIMIT; $i++ ) {
			$this->assertSame( 201, $this->register( $this->metadata() )->get_status() );
		}
		$this->assertSame( 429, $this->register( $this->metadata() )->get_status() );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
		$this->assertSame( 201, $this->register( $this->metadata() )->get_status(), 'a neighbouring IPv4 address has its own budget' );
	}

	/** S16.2 (B7): an IPv4-mapped IPv6 peer is the same client as its IPv4 address. */
	public function test_ipv4_mapped_ipv6_addresses_share_the_ipv4_budget(): void {
		$this->assertSame( Registration::bucket( '203.0.113.7' ), Registration::bucket( '::ffff:203.0.113.7' ) );
		$this->assertSame( Registration::bucket( '203.0.113.7' ), Registration::bucket( '::FFFF:cb00:7107' ), 'hex notation' );
		$this->assertNotSame( Registration::bucket( '203.0.113.7' ), Registration::bucket( '::ffff:203.0.113.8' ) );

		for ( $i = 1; $i <= Registration::IP_LIMIT; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = 0 === $i % 2 ? '203.0.113.7' : '::ffff:203.0.113.7';
			$this->assertSame( 201, $this->register( $this->metadata() )->get_status(), 'registration ' . $i );
		}
		$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.7';
		$this->assertSame( 429, $this->register( $this->metadata() )->get_status(), 'mapped form is out of the shared budget' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$this->assertSame( 429, $this->register( $this->metadata() )->get_status(), 'plain IPv4 form too' );
		$this->assertSame( Registration::IP_LIMIT, $this->count_clients() );

		$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.8';
		$this->assertSame( 201, $this->register( $this->metadata() )->get_status(), 'a different mapped address has its own budget' );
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

	public function test_at_the_unused_cap_the_oldest_never_used_dcr_clients_are_evicted_instead_of_refusing(): void {
		global $wpdb;
		$repo = new ClientRepository();
		$base = time() - 5000;
		for ( $i = 0; $i < Registration::UNUSED_CAP; $i++ ) {
			$repo->create( 'dcr-' . $i, 'App ' . $i, array( 'https://app.example/cb' ), 'dcr' );
			$wpdb->update( Schema::clients_table(), array( 'created_at' => $base + $i ), array( 'client_id' => 'dcr-' . $i ) );
		}
		$repo->touch( 'dcr-0' ); // Used: never evicted, and no longer counts.
		$repo->create( 'cimd-x', 'C', array( 'https://app.example/cb' ), 'cimd' );
		$repo->create( 'dcr-extra', 'Extra', array( 'https://app.example/cb' ), 'dcr' ); // Back at the cap.
		$wpdb->update( Schema::clients_table(), array( 'created_at' => $base + 1000 ), array( 'client_id' => 'dcr-extra' ) );

		$response = $this->register( $this->metadata() );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( Registration::UNUSED_CAP, $repo->count_unused( 'dcr' ), 'the cap holds' );
		$this->assertNull( $repo->find_stored( 'dcr-1' ), 'the oldest never-used client went' );
		$this->assertNotNull( $repo->find_stored( 'dcr-0' ), 'a used client is never evicted' );
		$this->assertNotNull( $repo->find_stored( 'cimd-x' ), 'other sources are never evicted' );
		$this->assertNotNull( $repo->find_stored( 'dcr-extra' ) );
		$this->assertNotNull( $repo->find_stored( ( (array) $response->get_data() )['client_id'] ) );
	}

	public function test_an_unused_cap_overshoot_is_evicted_down_to_the_cap(): void {
		$repo = new ClientRepository();
		for ( $i = 0; $i < Registration::UNUSED_CAP + 3; $i++ ) {
			$repo->create( 'dcr-' . $i, 'App ' . $i, array( 'https://app.example/cb' ), 'dcr' );
		}
		$this->age_clients( HOUR_IN_SECONDS );
		$this->assertSame( 201, $this->register( $this->metadata() )->get_status() );
		$this->assertSame( Registration::UNUSED_CAP, $repo->count_unused( 'dcr' ) );
	}

	public function test_the_unused_index_exists_so_the_cap_count_and_eviction_do_not_scan_the_table(): void {
		global $wpdb;
		$columns = $wpdb->get_col( 'SHOW INDEX FROM ' . Schema::clients_table() . " WHERE Key_name = 'unused'", 4 ); // phpcs:ignore
		$this->assertSame( array( 'source', 'last_used', 'created_at' ), $columns );
	}

	public function test_the_daily_purge_removes_only_dcr_clients_never_used_for_24_hours(): void {
		global $wpdb;
		$repo = new ClientRepository();
		foreach ( array( 'old-unused', 'old-used', 'new-unused', 'old-cimd', 'old-test' ) as $id ) {
			$repo->create( $id, $id, array( 'https://app.example/cb' ), 'old-cimd' === $id ? 'cimd-x' : ( 'old-test' === $id ? 'test' : 'dcr' ) );
		}
		$repo->touch( 'old-used' );
		$old = time() - 25 * HOUR_IN_SECONDS;
		foreach ( array( 'old-unused', 'old-used', 'old-test' ) as $id ) {
			$wpdb->update( Schema::clients_table(), array( 'created_at' => $old ), array( 'client_id' => $id ) );
		}
		$wpdb->update( Schema::clients_table(), array( 'created_at' => time() - 23 * HOUR_IN_SECONDS ), array( 'client_id' => 'new-unused' ) );

		Schema::purge();

		$this->assertNull( $repo->find( 'old-unused' ) );
		$this->assertNotNull( $repo->find( 'old-used' ) );
		$this->assertNotNull( $repo->find( 'new-unused' ) );
		$this->assertNotNull( $repo->find( 'old-test' ) );
		$this->assertNotNull( $repo->find_stored( 'old-cimd' ), 'only DCR clients are purged by this rule' );
	}

	// -- Grant types are stored (R3-002) -----------------------------------------------------------

	public function test_the_requested_grant_types_are_stored_and_default_to_authorization_code(): void {
		$repo = new ClientRepository();
		$both = (array) $this->register( $this->metadata( array( 'grant_types' => array( 'authorization_code', 'refresh_token' ) ) ) )->get_data();
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $repo->find_stored( $both['client_id'] )->grant_types );

		$only = (array) $this->register( $this->metadata( array( 'grant_types' => array( 'authorization_code' ) ) ) )->get_data();
		$this->assertSame( array( 'authorization_code' ), $repo->find_stored( $only['client_id'] )->grant_types );

		$none = (array) $this->register( $this->metadata() )->get_data();
		$this->assertSame( array( 'authorization_code' ), $none['grant_types'], 'RFC 7591 default' );
		$this->assertSame( array( 'authorization_code' ), $repo->find_stored( $none['client_id'] )->grant_types );
	}

	public function test_unsupported_extra_grant_and_response_types_are_dropped_not_refused(): void {
		$response = $this->register( $this->metadata( array(
			'grant_types'    => array( 'authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:jwt-bearer' ),
			'response_types' => array( 'code', 'token' ),
		) ) );

		$this->assertSame( 201, $response->get_status() );
		$data = (array) $response->get_data();
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $data['grant_types'], 'response lists only what was accepted' );
		$this->assertSame( array( 'code' ), $data['response_types'] );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), ( new ClientRepository() )->find_stored( $data['client_id'] )->grant_types );
	}

	// -- Client address (R3-004) ---------------------------------------------------------------------

	public function test_the_client_ip_is_remote_addr_and_forwarding_headers_are_ignored(): void {
		$_SERVER['HTTP_X_FORWARDED_FOR']  = '198.51.100.9';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.9';
		$_SERVER['HTTP_X_REAL_IP']        = '198.51.100.9';
		try {
			$this->assertSame( '203.0.113.7', ClientIp::resolve() );
			for ( $i = 1; $i <= Registration::IP_LIMIT; $i++ ) {
				$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.' . $i; // Spoofing must not buy a new budget.
				$this->assertSame( 201, $this->register( $this->metadata() )->get_status() );
			}
			$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99';
			$this->assertSame( 429, $this->register( $this->metadata() )->get_status() );
		} finally {
			unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_REAL_IP'] );
		}
	}

	/** @return array<string,array{0:string,1:string,2:string}> remote, header, expected */
	public static function cloudflare_cases(): array {
		return array(
			'cloudflare IPv4 uses the header'           => array( '173.245.48.5', '198.51.100.20', '198.51.100.20' ),
			'cloudflare 104.16/13 edge'                  => array( '104.23.255.254', '198.51.100.20', '198.51.100.20' ),
			'cloudflare IPv6 uses the header'            => array( '2606:4700::1111', '2001:db8::5', '2001:db8::5' ),
			'cloudflare with an IPv6 visitor'            => array( '162.158.1.1', '2a02:1234::1', '2a02:1234::1' ),
			'just outside 104.24/14 ignores the header'  => array( '104.28.0.0', '198.51.100.20', '104.28.0.0' ),
			'not cloudflare ignores the header'          => array( '203.0.113.7', '198.51.100.20', '203.0.113.7' ),
			'cloudflare without the header'              => array( '173.245.48.5', '', '173.245.48.5' ),
			'cloudflare with a garbage header'           => array( '173.245.48.5', 'not-an-ip', '173.245.48.5' ),
			'cloudflare with a list in the header'       => array( '173.245.48.5', '198.51.100.20, 10.0.0.1', '173.245.48.5' ),
			'IPv6 outside the cloudflare ranges'         => array( '2a00:1450::1', '198.51.100.20', '2a00:1450::1' ),
		);
	}

	/** @dataProvider cloudflare_cases */
	public function test_cf_connecting_ip_is_trusted_only_from_cloudflare_addresses( string $remote, string $header, string $expected ): void {
		$_SERVER['REMOTE_ADDR'] = $remote;
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		if ( '' !== $header ) {
			$_SERVER['HTTP_CF_CONNECTING_IP'] = $header;
		}
		try {
			$this->assertSame( $expected, ClientIp::resolve() );
		} finally {
			unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		}
	}

	public function test_visitors_behind_cloudflare_get_separate_registration_budgets(): void {
		$_SERVER['REMOTE_ADDR'] = '173.245.48.5';
		try {
			$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.1';
			for ( $i = 1; $i <= Registration::IP_LIMIT; $i++ ) {
				$this->assertSame( 201, $this->register( $this->metadata() )->get_status() );
			}
			$this->assertSame( 429, $this->register( $this->metadata() )->get_status() );
			$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.2';
			$this->assertSame( 201, $this->register( $this->metadata() )->get_status(), 'another visitor, same Cloudflare edge' );
		} finally {
			unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		}
	}

	public function test_the_trusted_proxy_ranges_are_filterable(): void {
		$_SERVER['REMOTE_ADDR']           = '192.0.2.50';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.20';
		try {
			$this->assertSame( '192.0.2.50', ClientIp::resolve() );
			add_filter( 'nexoforge_trusted_proxy_ranges', static fn( $ranges ) => array_merge( $ranges, array( '192.0.2.0/24' ) ) );
			$this->assertSame( '198.51.100.20', ClientIp::resolve() );
			add_filter( 'nexoforge_trusted_proxy_ranges', '__return_empty_array', 20 );
			$this->assertSame( '192.0.2.50', ClientIp::resolve(), 'an empty list trusts nobody' );
		} finally {
			remove_all_filters( 'nexoforge_trusted_proxy_ranges' );
			unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		}
	}

	public function test_the_client_ip_filter_has_the_last_word_and_bad_values_fall_back(): void {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.20';
		$_SERVER['REMOTE_ADDR']           = '173.245.48.5';
		try {
			add_filter( 'nexoforge_oauth_client_ip', static fn( $ip, $remote ) => '173.245.48.5' === $remote && '198.51.100.20' === $ip ? '198.51.100.77' : $ip, 10, 2 );
			$this->assertSame( '198.51.100.77', ClientIp::resolve() );
			remove_all_filters( 'nexoforge_oauth_client_ip' );
			add_filter( 'nexoforge_oauth_client_ip', static fn() => 'not an ip' );
			$this->assertSame( '198.51.100.20', ClientIp::resolve(), 'an invalid filter result is ignored' );
		} finally {
			remove_all_filters( 'nexoforge_oauth_client_ip' );
			unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		}
	}

	public function test_a_missing_remote_addr_is_unknown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( 'unknown', ClientIp::resolve() );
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

	// -- Eviction never touches a sign-in in flight --------------------------------------------------

	private function age_clients( int $seconds ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::clients_table() . ' SET created_at = created_at - %d', $seconds ) ); // phpcs:ignore
	}

	private function fill_cap(): void {
		$repo = new ClientRepository();
		for ( $i = 0; $i < Registration::UNUSED_CAP; $i++ ) {
			$repo->create( 'dcr-' . $i, 'App ' . $i, array( 'https://app.example/cb' ), 'dcr' );
		}
	}

	public function test_a_client_younger_than_15_minutes_is_never_evicted_and_a_full_cap_answers_503(): void {
		$this->fill_cap();
		$this->age_clients( 14 * MINUTE_IN_SECONDS );

		$response = $this->register( $this->metadata() );

		$this->assertRejected( $response, 'temporarily_unavailable', 503 );
		$this->assertGreaterThan( 0, (int) ( $response->get_headers()['Retry-After'] ?? 0 ) );
		$this->assertSame( Registration::UNUSED_CAP, $this->count_clients(), 'nothing was evicted or added' );
	}

	public function test_a_client_with_an_outstanding_code_survives_a_registration_flood(): void {
		global $wpdb;
		$repo = new ClientRepository();
		$this->fill_cap();
		$this->age_clients( HOUR_IN_SECONDS );
		// dcr-0 and dcr-1 are the stalest; dcr-0 is mid sign-in (consent approved, code not exchanged yet).
		$wpdb->update( Schema::clients_table(), array( 'created_at' => time() - 3 * HOUR_IN_SECONDS ), array( 'client_id' => 'dcr-0' ) );
		$wpdb->update( Schema::clients_table(), array( 'created_at' => time() - 2 * HOUR_IN_SECONDS ), array( 'client_id' => 'dcr-1' ) );
		( new \NexoForge\OAuth\TokenStore() )->issue( 'code', array(
			'client_id' => 'dcr-0', 'family_id' => 'fam-0', 'resource' => Endpoints::resource(), 'scope' => 'nexoforge', 'user_id' => $this->admin_id,
			'redirect_uri' => 'https://app.example/cb', 'code_challenge' => 'x',
		), \NexoForge\OAuth\TokenStore::CODE_TTL );

		$statuses = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . ( 10 + $i );
			$statuses[]             = $this->register( $this->metadata() )->get_status();
		}

		$this->assertNotNull( $repo->find_stored( 'dcr-0' ), 'the mid-flow client survives' );
		$this->assertNull( $repo->find_stored( 'dcr-1' ), 'the stalest client without a code is the one evicted' );
		$this->assertSame( 201, $statuses[0] );
		$this->assertSame( array(), $this->rows( "client_id = 'dcr-0' AND revoked = 1" ), 'its code stays valid' );
		$this->assertLessThanOrEqual( Registration::UNUSED_CAP, $repo->count_unused( 'dcr' ) );
	}

	public function test_a_full_cap_of_protected_clients_answers_503_instead_of_evicting(): void {
		global $wpdb;
		$this->fill_cap();
		$this->age_clients( HOUR_IN_SECONDS );
		$store = new \NexoForge\OAuth\TokenStore();
		for ( $i = 0; $i < Registration::UNUSED_CAP; $i++ ) {
			$store->issue( 'code', array( 'client_id' => 'dcr-' . $i, 'family_id' => 'f' . $i, 'resource' => Endpoints::resource(), 'scope' => 'nexoforge', 'user_id' => $this->admin_id ), 60 );
		}
		$response = $this->register( $this->metadata() );
		$this->assertRejected( $response, 'temporarily_unavailable', 503 );
		$this->assertArrayHasKey( 'Retry-After', $response->get_headers() );
		$this->assertSame( Registration::UNUSED_CAP, $this->count_clients() );
	}

	public function test_an_expired_code_does_not_protect_a_client(): void {
		global $wpdb;
		$this->fill_cap();
		$this->age_clients( HOUR_IN_SECONDS );
		( new \NexoForge\OAuth\TokenStore() )->issue( 'code', array( 'client_id' => 'dcr-0', 'family_id' => 'f0', 'resource' => Endpoints::resource(), 'scope' => 'nexoforge', 'user_id' => $this->admin_id ), -5 );
		$wpdb->update( Schema::clients_table(), array( 'created_at' => time() - 3 * HOUR_IN_SECONDS ), array( 'client_id' => 'dcr-0' ) );
		$this->assertSame( 201, $this->register( $this->metadata() )->get_status() );
		$this->assertNull( ( new ClientRepository() )->find_stored( 'dcr-0' ) );
	}

	public function test_evicting_or_purging_a_dcr_client_revokes_its_tokens(): void {
		global $wpdb;
		$store = new \NexoForge\OAuth\TokenStore();
		$repo  = new ClientRepository();
		foreach ( array( 'evict-me', 'purge-me' ) as $id ) {
			$repo->create( $id, $id, array( 'https://app.example/cb' ), 'dcr' );
			$store->issue( 'code', array( 'client_id' => $id, 'family_id' => 'fam-' . $id, 'resource' => Endpoints::resource(), 'scope' => 'nexoforge', 'user_id' => $this->admin_id ), 60 );
			$wpdb->update( Schema::clients_table(), array( 'created_at' => time() - 3 * DAY_IN_SECONDS ), array( 'client_id' => $id ) );
		}
		$wpdb->update( Schema::tokens_table(), array( 'expires_at' => time() - 10 ), array( 'client_id' => 'purge-me' ) );

		$this->assertSame( 1, $repo->evict_oldest_unused_dcr( 1 ) );
		$repo->purge_unused_dcr();

		$this->assertNull( $repo->find_stored( 'evict-me' ) );
		$this->assertNull( $repo->find_stored( 'purge-me' ) );
		$this->assertSame( array(), $this->rows( "client_id IN ('evict-me','purge-me') AND revoked = 0" ) );
	}

	private function count_unused_after_use(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::clients_table() . " WHERE source = 'dcr' AND last_used IS NULL" ); // phpcs:ignore
	}
}
