<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\Cimd;
use NexoForge\OAuth\ClientRepository;
use NexoForge\OAuth\Schema;
use WP_UnitTestCase;

/**
 * CIMD: the client_id is an https URL that points to the client's metadata document. The network
 * is never touched: `pre_http_request` fakes the response and `nexoforge_oauth_cimd_resolve_host`
 * fakes DNS.
 */
final class CimdTest extends WP_UnitTestCase {

	use OAuthFlow;

	private const URL  = 'https://metadata.cimd-host.test/oauth/client.json';
	private const HOST = 'metadata.cimd-host.test';

	/** @var list<array{url:string,args:array<string,mixed>}> */
	private array $calls = array();

	/** @var array<string,mixed>|\WP_Error|null Response the fake server returns next. */
	private $response = null;

	/** @var array<string,list<string>> */
	private array $dns = array();

	public function set_up(): void {
		parent::set_up();
		rest_get_server();
		$this->set_up_oauth();
		$this->calls    = array();
		$this->response = null;
		$this->dns      = array( self::HOST => array( '93.184.216.34' ) );
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
		add_filter( 'nexoforge_oauth_cimd_resolve_host', array( $this, 'fake_dns' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		remove_filter( 'nexoforge_oauth_cimd_resolve_host', array( $this, 'fake_dns' ), 10 );
		remove_all_filters( 'nexoforge_oauth_cimd_allow_private' );
		$this->tear_down_oauth();
		parent::tear_down();
	}

	/** @param mixed $pre */
	public function fake_http( $pre, array $args, string $url ) {
		$this->calls[] = array( 'url' => $url, 'args' => $args );
		return $this->response ?? new \WP_Error( 'no_fake', 'no fake response set' );
	}

	/** @param mixed $ips @return mixed */
	public function fake_dns( $ips, string $host ) {
		return $this->dns[ $host ] ?? array();
	}

	/**
	 * @param array<string,mixed> $document
	 * @param array<string,string> $headers
	 * @return array<string,mixed>
	 */
	private function respond_with( array $document, array $headers = array(), int $code = 200 ): array {
		return $this->respond_raw( (string) wp_json_encode( $document, JSON_UNESCAPED_SLASHES ), $headers, $code );
	}

	/** @param array<string,string> $headers @return array<string,mixed> */
	private function respond_raw( string $body, array $headers = array(), int $code = 200 ): array {
		return $this->response = array(
			'headers'  => array_merge( array( 'content-type' => 'application/json' ), $headers ),
			'body'     => $body,
			'response' => array( 'code' => $code, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** @param array<string,mixed> $extra @return array<string,mixed> */
	private function document( array $extra = array(), string $url = self::URL ): array {
		return array_merge( array(
			'client_id'     => $url,
			'client_name'   => 'Metadata App',
			'redirect_uris' => array( 'https://app.example/callback' ),
		), $extra );
	}

	private function find( string $url = self::URL ): ?\NexoForge\OAuth\Client {
		return ( new ClientRepository() )->find( $url );
	}

	private function stored( string $url = self::URL ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::clients_table() . ' WHERE client_id = %s', $url ), ARRAY_A ); // phpcs:ignore
		return is_array( $row ) ? $row : null;
	}

	private function assertRefused( string $url, string $message = '' ): void {
		$this->assertNull( $this->find( $url ), $message );
		$this->assertNull( $this->stored( $url ), 'nothing stored. ' . $message );
	}

	// -- Happy path -----------------------------------------------------------------------------

	public function test_an_https_url_client_id_is_resolved_from_its_document_and_stored_as_cimd(): void {
		$this->respond_with( $this->document() );

		$client = $this->find();

		$this->assertNotNull( $client );
		$this->assertSame( self::URL, $client->client_id );
		$this->assertSame( 'Metadata App', $client->name );
		$this->assertSame( array( 'https://app.example/callback' ), $client->redirect_uris );
		$this->assertSame( 'cimd', $client->source );
		$this->assertSame( 'cimd', $this->stored()['source'] );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( self::URL, $this->calls[0]['url'] );
	}

	public function test_the_fetch_is_locked_down(): void {
		$this->respond_with( $this->document() );
		$this->find();

		$args = $this->calls[0]['args'];
		$this->assertSame( 0, $args['redirection'], 'redirects are never followed' );
		$this->assertLessThanOrEqual( 5, $args['timeout'] );
		$this->assertGreaterThan( 0, $args['timeout'] );
		$this->assertTrue( $args['reject_unsafe_urls'], 'wp_safe_remote_get semantics' );
		$this->assertGreaterThan( Cimd::MAX_BYTES, $args['limit_response_size'], 'one byte over the cap so oversize bodies are detectable' );
		$this->assertLessThanOrEqual( Cimd::MAX_BYTES + 1, $args['limit_response_size'] );
		$this->assertSame( 'GET', $args['method'] );
		$this->assertStringContainsString( 'application/json', $args['headers']['Accept'] );
	}

	public function test_a_missing_client_name_falls_back_to_the_host_and_names_are_sanitised(): void {
		$this->respond_with( array_diff_key( $this->document(), array( 'client_name' => 1 ) ) );
		$this->assertSame( self::HOST, $this->find()->name );

		$other = 'https://metadata.cimd-host.test/other.json';
		$this->respond_with( $this->document( array( 'client_name' => '<b>Evil</b><script>x</script> App' ), $other ) );
		$name = $this->find( $other )->name;
		$this->assertStringNotContainsString( '<', $name );
	}

	public function test_public_auth_method_none_and_declared_grants_are_accepted(): void {
		$this->respond_with( $this->document( array(
			'token_endpoint_auth_method' => 'none',
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
		) ) );
		$this->assertNotNull( $this->find() );
	}

	public function test_a_public_ipv6_host_is_accepted(): void {
		$this->dns[ self::HOST ] = array( '2606:4700:4700::1111' );
		$this->respond_with( $this->document() );
		$this->assertNotNull( $this->find() );
	}

	// -- Document rules ---------------------------------------------------------------------------

	public function test_a_document_whose_client_id_differs_is_refused(): void {
		$this->respond_with( $this->document( array( 'client_id' => 'https://metadata.cimd-host.test/oauth/other.json' ) ) );
		$this->assertRefused( self::URL );

		$this->respond_with( $this->document( array( 'client_id' => self::URL . '/' ) ) );
		$this->assertRefused( self::URL, 'exact match, not normalised' );

		$this->respond_with( array_diff_key( $this->document(), array( 'client_id' => 1 ) ) );
		$this->assertRefused( self::URL, 'missing client_id' );
	}

	/** @return array<string,array{0:string}> */
	public static function bad_urls(): array {
		return array(
			'http'                 => array( 'http://metadata.cimd-host.test/oauth/client.json' ),
			'no path'              => array( 'https://metadata.cimd-host.test' ),
			'root path only'       => array( 'https://metadata.cimd-host.test/' ),
			'fragment'             => array( 'https://metadata.cimd-host.test/oauth/client.json#frag' ),
			'empty fragment'       => array( 'https://metadata.cimd-host.test/oauth/client.json#' ),
			'userinfo'             => array( 'https://user@metadata.cimd-host.test/oauth/client.json' ),
			'userinfo password'    => array( 'https://user:pw@metadata.cimd-host.test/oauth/client.json' ),
			'dot segment'          => array( 'https://metadata.cimd-host.test/oauth/./client.json' ),
			'dot-dot segment'      => array( 'https://metadata.cimd-host.test/oauth/../client.json' ),
			'encoded dot-dot'      => array( 'https://metadata.cimd-host.test/oauth/%2e%2e/client.json' ),
			'encoded dot'          => array( 'https://metadata.cimd-host.test/oauth/%2E/client.json' ),
			'whitespace'           => array( 'https://metadata.cimd-host.test/oauth/cli ent.json' ),
			'backslash'            => array( 'https://metadata.cimd-host.test/oauth\\client.json' ),
			'ftp'                  => array( 'ftp://metadata.cimd-host.test/oauth/client.json' ),
			'too long'             => array( 'https://metadata.cimd-host.test/' . str_repeat( 'a', 200 ) ),
		);
	}

	/** @dataProvider bad_urls */
	public function test_malformed_client_id_urls_are_refused_without_any_network_use( string $url ): void {
		$this->respond_with( $this->document( array(), $url ) );
		$this->assertRefused( $url );
		$this->assertCount( 0, $this->calls );
	}

	/** @return array<string,array{0:array<string,mixed>}> */
	public static function bad_documents(): array {
		return array(
			'secret basic'        => array( array( 'token_endpoint_auth_method' => 'client_secret_basic' ) ),
			'secret post'         => array( array( 'token_endpoint_auth_method' => 'client_secret_post' ) ),
			'private key jwt'     => array( array( 'token_endpoint_auth_method' => 'private_key_jwt' ) ),
			'auth method not str' => array( array( 'token_endpoint_auth_method' => array( 'none' ) ) ),
			'client_secret'       => array( array( 'client_secret' => 's3cret' ) ),
			'bad grant'           => array( array( 'grant_types' => array( 'authorization_code', 'password' ) ) ),
			'bad response type'   => array( array( 'response_types' => array( 'token' ) ) ),
			'no redirect_uris'    => array( array( 'redirect_uris' => null ) ),
			'empty redirect_uris' => array( array( 'redirect_uris' => array() ) ),
			'redirect_uris str'   => array( array( 'redirect_uris' => 'https://app.example/callback' ) ),
			'javascript uri'      => array( array( 'redirect_uris' => array( 'javascript:alert(1)' ) ) ),
			'http remote uri'     => array( array( 'redirect_uris' => array( 'http://app.example/callback' ) ) ),
			'fragment uri'        => array( array( 'redirect_uris' => array( 'https://app.example/cb#x' ) ) ),
			'non-string uri'      => array( array( 'redirect_uris' => array( 5 ) ) ),
			'one bad of two'      => array( array( 'redirect_uris' => array( 'https://app.example/cb', 'http://evil.example/cb' ) ) ),
			'name not string'     => array( array( 'client_name' => array( 'x' ) ) ),
		);
	}

	/**
	 * @dataProvider bad_documents
	 * @param array<string,mixed> $patch
	 */
	public function test_documents_that_break_the_rules_are_refused( array $patch ): void {
		$document = array_filter( array_merge( $this->document(), $patch ), static fn( $v ) => null !== $v );
		$this->respond_with( $document );
		$this->assertRefused( self::URL );
		$this->assertCount( 1, $this->calls, 'fetched once, then refused' );
	}

	public function test_non_json_and_non_object_documents_are_refused(): void {
		$this->respond_raw( '<html>not json</html>', array( 'content-type' => 'text/html' ) );
		$this->assertRefused( self::URL, 'html' );

		$this->respond_raw( (string) wp_json_encode( $this->document() ), array( 'content-type' => 'text/plain' ) );
		$this->assertRefused( self::URL, 'valid JSON with the wrong content type' );

		$this->respond_raw( '{not json', array( 'content-type' => 'application/json' ) );
		$this->assertRefused( self::URL, 'broken JSON' );

		$this->respond_raw( '["a","b"]', array( 'content-type' => 'application/json' ) );
		$this->assertRefused( self::URL, 'JSON list' );

		$this->respond_raw( '"str"', array( 'content-type' => 'application/json' ) );
		$this->assertRefused( self::URL, 'JSON string' );

		$this->respond_raw( (string) wp_json_encode( $this->document() ), array( 'content-type' => 'application/json; charset=utf-8' ) );
		$this->assertNotNull( $this->find(), 'charset parameter is fine' );
	}

	public function test_an_oversized_body_is_refused(): void {
		$this->respond_with( $this->document( array( 'client_uri' => str_repeat( 'a', Cimd::MAX_BYTES ) ) ) );
		$this->assertRefused( self::URL );
	}

	public function test_redirects_and_other_non_200_responses_are_refused(): void {
		$this->respond_with( $this->document(), array( 'location' => 'https://elsewhere.example/c.json' ), 302 );
		$this->assertRefused( self::URL, '302 is not followed and not accepted' );

		$this->respond_with( $this->document(), array(), 404 );
		$this->assertRefused( self::URL, '404' );

		$this->response = new \WP_Error( 'http_request_failed', 'timeout' );
		$this->assertRefused( self::URL, 'transport error' );
		$this->assertSame( 0, array_sum( array_map( static fn( $c ) => $c['args']['redirection'], $this->calls ) ) );
	}

	// -- SSRF -------------------------------------------------------------------------------------

	/** @return array<string,array{0:list<string>}> */
	public static function unsafe_addresses(): array {
		return array(
			'RFC1918 10/8'          => array( array( '10.0.0.1' ) ),
			'RFC1918 172.16/12'     => array( array( '172.16.5.5' ) ),
			'RFC1918 192.168/16'    => array( array( '192.168.1.5' ) ),
			'loopback'              => array( array( '127.0.0.1' ) ),
			'loopback /8'           => array( array( '127.5.5.5' ) ),
			'this network'          => array( array( '0.0.0.0' ) ),
			'metadata service'      => array( array( '169.254.169.254' ) ),
			'link-local'            => array( array( '169.254.10.10' ) ),
			'CGNAT'                 => array( array( '100.64.0.1' ) ),
			'CGNAT top'             => array( array( '100.127.255.254' ) ),
			'multicast'             => array( array( '224.0.0.1' ) ),
			'reserved 240/4'        => array( array( '240.0.0.1' ) ),
			'broadcast'             => array( array( '255.255.255.255' ) ),
			'TEST-NET-1'            => array( array( '192.0.2.10' ) ),
			'benchmark'             => array( array( '198.18.0.1' ) ),
			'IPv6 loopback'         => array( array( '::1' ) ),
			'IPv6 unspecified'      => array( array( '::' ) ),
			'IPv6 ULA fc00'         => array( array( 'fc00::1' ) ),
			'IPv6 ULA fd'           => array( array( 'fd12:3456:789a::1' ) ),
			'IPv6 link-local'       => array( array( 'fe80::1' ) ),
			'IPv6 multicast'        => array( array( 'ff02::1' ) ),
			'IPv6 documentation'    => array( array( '2001:db8::1' ) ),
			'IPv4-mapped loopback'  => array( array( '::ffff:127.0.0.1' ) ),
			'IPv4-mapped metadata'  => array( array( '::ffff:169.254.169.254' ) ),
			'NAT64 loopback'        => array( array( '64:ff9b::7f00:1' ) ),
			'6to4 loopback'         => array( array( '2002:7f00:1::' ) ),
			'public + private'      => array( array( '93.184.216.34', '10.0.0.1' ) ),
			'public + IPv6 ULA'     => array( array( '93.184.216.34', 'fd00::1' ) ),
			'no addresses'          => array( array() ),
		);
	}

	/**
	 * @dataProvider unsafe_addresses
	 * @param list<string> $ips
	 */
	public function test_hosts_resolving_to_non_public_addresses_are_refused_without_fetching( array $ips ): void {
		$this->dns[ self::HOST ] = $ips;
		$this->respond_with( $this->document() );
		$this->assertRefused( self::URL );
		$this->assertCount( 0, $this->calls );
	}

	/** @return array<string,array{0:string}> */
	public static function unsafe_literal_hosts(): array {
		return array(
			'loopback'       => array( 'https://127.0.0.1/client.json' ),
			'metadata'       => array( 'https://169.254.169.254/latest/meta-data' ),
			'private'        => array( 'https://10.1.2.3/client.json' ),
			'IPv6 loopback'  => array( 'https://[::1]/client.json' ),
			'IPv6 ULA'       => array( 'https://[fd00::1]/client.json' ),
			'IPv6 mapped'    => array( 'https://[::ffff:7f00:1]/client.json' ),
			'decimal IP'     => array( 'https://2130706433/client.json' ),
			'hex IP'         => array( 'https://0x7f000001/client.json' ),
			'short IP'       => array( 'https://127.1/client.json' ),
			'localhost'      => array( 'https://localhost/client.json' ),
		);
	}

	/** @dataProvider unsafe_literal_hosts */
	public function test_ip_literal_and_odd_hosts_are_refused_without_fetching( string $url ): void {
		// Even a resolver that claims a public address must not rescue these.
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$this->dns[ $host ] = array( '93.184.216.34' );
		$this->dns['localhost'] = array( '127.0.0.1' );
		$this->respond_with( $this->document( array(), $url ) );
		$this->assertRefused( $url );
		$this->assertCount( 0, $this->calls );
	}

	public function test_private_hosts_need_the_explicit_dev_filter_and_then_work(): void {
		$this->dns[ self::HOST ] = array( '127.0.0.1' );
		$this->respond_with( $this->document() );
		$this->assertRefused( self::URL );

		add_filter( 'nexoforge_oauth_cimd_allow_private', '__return_true' );
		$client = $this->find();
		$this->assertNotNull( $client );
		$this->assertSame( 'cimd', $client->source );
		$this->assertFalse( $this->calls[0]['args']['reject_unsafe_urls'], 'WordPress would otherwise refuse the private host itself' );
	}

	public function test_the_dev_filter_does_not_relax_url_or_document_rules(): void {
		add_filter( 'nexoforge_oauth_cimd_allow_private', '__return_true' );
		$this->respond_with( $this->document( array(), 'http://metadata.cimd-host.test/c.json' ) );
		$this->assertRefused( 'http://metadata.cimd-host.test/c.json' );
		$this->respond_with( $this->document( array( 'token_endpoint_auth_method' => 'client_secret_post' ) ) );
		$this->assertRefused( self::URL );
	}

	public function test_non_url_client_ids_never_reach_the_network(): void {
		$this->respond_with( $this->document() );
		$this->assertNull( $this->find( 'plain-client-id' ) );
		$this->assertNull( $this->find( 'urn:example:thing' ) );
		$this->assertCount( 0, $this->calls );
	}

	// -- Caching ----------------------------------------------------------------------------------

	/** @return array<string,array{0:string,1:int}> */
	public static function cache_headers(): array {
		return array(
			'no header'           => array( '', 3600 ),
			'within bounds'       => array( 'public, max-age=7200', 7200 ),
			'too short'           => array( 'max-age=10', 300 ),
			'zero'                => array( 'max-age=0', 300 ),
			'no-store'            => array( 'no-store', 300 ),
			'no-cache'            => array( 'no-cache', 300 ),
			'too long'            => array( 'max-age=99999999', 86400 ),
			'garbage'             => array( 'max-age=abc', 3600 ),
			's-maxage ignored'    => array( 's-maxage=100000, max-age=600', 600 ),
		);
	}

	/** @dataProvider cache_headers */
	public function test_cache_control_max_age_is_clamped_between_five_minutes_and_a_day( string $header, int $expected ): void {
		$this->assertSame( $expected, Cimd::ttl_from_cache_control( $header ) );
	}

	public function test_a_resolved_client_is_cached_and_not_fetched_again(): void {
		$this->respond_with( $this->document() );
		$this->find();
		$this->find();
		$this->find();
		$this->assertCount( 1, $this->calls );
	}

	public function test_an_expired_entry_is_refetched_and_changes_are_picked_up(): void {
		$this->respond_with( $this->document() );
		$this->find();
		$this->expire_cache( false );

		$this->respond_with( $this->document( array( 'client_name' => 'Renamed', 'redirect_uris' => array( 'https://app.example/new' ) ) ) );
		$client = $this->find();

		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'Renamed', $client->name );
		$this->assertSame( array( 'https://app.example/new' ), $client->redirect_uris );
		$this->assertSame( array( 'https://app.example/new' ), $this->find()->redirect_uris );
		$this->assertCount( 2, $this->calls, 'fresh again after the refresh' );
		$this->assertSame( 'Renamed', $this->stored()['name'] );
	}

	/** Moves the cache entry's freshness (and optionally its hard bound) into the past. */
	private function expire_cache( bool $past_hard_bound ): void {
		$cache = (array) get_option( Cimd::CACHE_OPTION, array() );
		$this->assertNotEmpty( $cache, 'a cache entry exists' );
		foreach ( $cache as $key => $entry ) {
			$cache[ $key ]['fresh_until'] = time() - 10;
			if ( $past_hard_bound ) {
				$cache[ $key ]['hard_until'] = time() - 5;
			}
		}
		update_option( Cimd::CACHE_OPTION, $cache );
	}

	public function test_when_the_refresh_fails_a_cached_copy_is_used_within_its_hard_bound_only(): void {
		$this->respond_with( $this->document() );
		$this->find();
		$this->expire_cache( false );

		$this->response = new \WP_Error( 'http_request_failed', 'timeout' );
		$this->assertNotNull( $this->find(), 'transport failure, still inside the bound' );

		$this->respond_with( $this->document(), array(), 503 );
		$this->assertNotNull( $this->find(), '5xx, still inside the bound' );
		$this->assertCount( 3, $this->calls );

		$this->expire_cache( true );
		$this->response = new \WP_Error( 'http_request_failed', 'timeout' );
		$this->assertNull( $this->find(), 'beyond the bound the copy is not trusted' );
		$this->assertNull( $this->stored() );
	}

	public function test_a_refresh_that_returns_an_invalid_document_removes_the_client(): void {
		$this->respond_with( $this->document() );
		$this->find();
		$this->expire_cache( false );

		$this->respond_with( $this->document( array( 'token_endpoint_auth_method' => 'client_secret_basic' ) ) );
		$this->assertNull( $this->find() );
		$this->assertNull( $this->stored() );

		$this->respond_with( $this->document() );
		$this->assertNotNull( $this->find(), 'a later valid document registers it again' );
		$this->expire_cache( false );
		$this->respond_with( $this->document(), array(), 404 );
		$this->assertNull( $this->find(), 'a document that is gone (404) is not stale-served' );
	}

	public function test_non_cimd_clients_are_never_refetched(): void {
		( new ClientRepository() )->create( 'https://plain.example/id', 'Plain', array( 'https://plain.example/cb' ), 'dcr' );
		$this->assertNotNull( $this->find( 'https://plain.example/id' ) );
		$this->assertCount( 0, $this->calls );
	}

	public function test_the_purge_removes_cimd_clients_beyond_their_hard_bound(): void {
		$this->respond_with( $this->document() );
		$this->find();
		$this->expire_cache( true );
		Schema::purge();
		$this->assertNull( $this->stored() );
		$this->assertSame( array(), (array) get_option( Cimd::CACHE_OPTION, array() ) );
	}

	// -- Rate limit ---------------------------------------------------------------------------------

	public function test_fetches_are_rate_limited_per_host(): void {
		for ( $i = 1; $i <= Cimd::HOST_LIMIT; $i++ ) {
			$url = 'https://metadata.cimd-host.test/c' . $i . '.json';
			$this->respond_with( $this->document( array(), $url ) );
			$this->assertNotNull( $this->find( $url ), 'fetch ' . $i );
		}
		$this->assertCount( Cimd::HOST_LIMIT, $this->calls );

		$blocked = 'https://metadata.cimd-host.test/one-too-many.json';
		$this->respond_with( $this->document( array(), $blocked ) );
		$this->assertRefused( $blocked );
		$this->assertCount( Cimd::HOST_LIMIT, $this->calls, 'no network use once limited' );

		$this->dns['other.cimd-host.test'] = array( '93.184.216.35' );
		$ok = 'https://other.cimd-host.test/c.json';
		$this->respond_with( $this->document( array(), $ok ) );
		$this->assertNotNull( $this->find( $ok ), 'other hosts are unaffected' );

		$this->assertNotNull( $this->find( 'https://metadata.cimd-host.test/c1.json' ), 'cached clients still resolve while limited' );
	}

	public function test_failed_fetches_count_against_the_limit(): void {
		$this->response = new \WP_Error( 'http_request_failed', 'down' );
		for ( $i = 1; $i <= Cimd::HOST_LIMIT + 3; $i++ ) {
			$this->find( 'https://metadata.cimd-host.test/f' . $i . '.json' );
		}
		$this->assertCount( Cimd::HOST_LIMIT, $this->calls );
	}

	// -- Consent page ---------------------------------------------------------------------------------

	public function test_the_consent_page_says_the_identity_comes_from_the_client_id_domain(): void {
		$this->respond_with( $this->document() );
		$pkce    = $this->pkce();
		$consent = $this->authorize( $this->auth_params( $pkce['challenge'], array(
			'client_id'    => self::URL,
			'redirect_uri' => 'https://app.example/callback',
		) ) );

		$this->assertSame( 'page', $consent['kind'], $consent['location'] );
		$this->assertSame( 200, $consent['status'] );
		$this->assertStringContainsString( 'Metadata App', $consent['html'] );
		$this->assertStringContainsString( 'The name and identity of this app come from ' . self::HOST, $consent['html'] );
	}

	public function test_the_consent_page_for_other_clients_has_no_such_line(): void {
		$pkce    = $this->pkce();
		$consent = $this->authorize( $this->auth_params( $pkce['challenge'] ) );
		$this->assertSame( 200, $consent['status'] );
		$this->assertStringNotContainsString( 'The name and identity of this app come from', $consent['html'] );
	}

	public function test_a_cimd_client_completes_the_authorization_code_flow(): void {
		$this->respond_with( $this->document() );
		$pkce = $this->pkce();
		$over = array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' );
		$code = $this->get_code( $pkce['challenge'], $over );
		$data = $this->exchange( $code, $pkce['verifier'], $over );
		$this->assertArrayHasKey( 'access_token', $data, (string) wp_json_encode( $data ) );
		$this->assertNotNull( $this->stored()['last_used'] );
	}

	public function test_an_unreachable_document_gives_the_unknown_app_page(): void {
		$this->response = new \WP_Error( 'http_request_failed', 'down' );
		$pkce    = $this->pkce();
		$consent = $this->authorize( $this->auth_params( $pkce['challenge'], array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' ) ) );
		$this->assertSame( 'page', $consent['kind'] );
		$this->assertSame( 400, $consent['status'] );
	}
}
