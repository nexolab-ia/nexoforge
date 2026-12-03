<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\Cimd;
use NexoForge\OAuth\ClientRepository;
use NexoForge\OAuth\RateLimiter;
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

	/** @var callable|null Runs inside the faked HTTP call (it is where WordPress would fire `http_api_curl`). */
	private $during_request = null;

	public function set_up(): void {
		parent::set_up();
		rest_get_server();
		$this->set_up_oauth();
		$this->calls    = array();
		$this->response = null;
		$this->dns      = array( self::HOST => array( '93.184.216.34' ) );
		$this->during_request = null;
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
		add_filter( 'nexoforge_oauth_cimd_resolve_host', array( $this, 'fake_dns' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		remove_filter( 'nexoforge_oauth_cimd_resolve_host', array( $this, 'fake_dns' ), 10 );
		remove_all_filters( 'nexoforge_oauth_cimd_allow_private' );
		remove_all_filters( 'http_api_curl' );
		Cimd::reset_seams();
		$this->tear_down_oauth();
		parent::tear_down();
	}

	/** @param mixed $pre */
	public function fake_http( $pre, array $args, string $url ) {
		$this->calls[] = array( 'url' => $url, 'args' => $args );
		if ( null !== $this->during_request ) {
			( $this->during_request )( $url );
		}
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
			'trailing dot host'    => array( 'https://metadata.cimd-host.test./oauth/client.json' ),
			'trailing dot + port'  => array( 'https://metadata.cimd-host.test.:443/oauth/client.json' ),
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
			'no code grant'       => array( array( 'grant_types' => array( 'refresh_token', 'password' ) ) ),
			'grants not list'     => array( array( 'grant_types' => 'authorization_code' ) ),
			'grants mixed non-str' => array( array( 'grant_types' => array( 'authorization_code', array( 'x' ) ) ) ),
			'grants only non-str' => array( array( 'grant_types' => array( 5, array( 'x' ) ) ) ),
			'responses mixed non-str' => array( array( 'response_types' => array( 'code', array( 'x' ) ) ) ),
			'responses only non-str' => array( array( 'response_types' => array( 5 ) ) ),
			'empty grants'        => array( array( 'grant_types' => array() ) ),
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

	// -- R1-003 / R3-003: who may make the server fetch ----------------------------------------------

	public function test_an_unknown_client_is_only_fetched_for_a_logged_in_administrator(): void {
		$this->respond_with( $this->document() );

		wp_set_current_user( 0 );
		$this->assertNull( $this->find(), 'anonymous' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertNull( $this->find(), 'logged in, but cannot manage options' );
		$this->assertCount( 0, $this->calls );
		$this->assertNull( $this->stored() );

		wp_set_current_user( $this->admin_id );
		$this->assertNotNull( $this->find() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_the_token_endpoint_never_fetches_an_unknown_client(): void {
		$this->respond_with( $this->document() );
		wp_set_current_user( 0 );

		$code = $this->token_request( array( 'grant_type' => 'authorization_code', 'code' => 'x', 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback', 'code_verifier' => str_repeat( 'a', 43 ) ) );
		$this->assertSame( 401, $code->get_status() );
		$this->assertSame( 'invalid_client', $code->get_data()['error'] );
		$refresh = $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => self::URL ) );
		$this->assertSame( 401, $refresh->get_status() );
		$this->assertCount( 0, $this->calls );
		$this->assertNull( $this->stored() );
	}

	public function test_the_token_endpoint_uses_the_stored_copy_of_a_stale_cimd_client_without_fetching(): void {
		$this->respond_with( $this->document() );
		$pkce = $this->pkce();
		$over = array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' );
		$code = $this->get_code( $pkce['challenge'], $over + array( 'scope' => 'nexoforge offline_access' ) );
		$this->assertCount( 1, $this->calls );

		$this->expire_cache( false ); // Past freshness (a fetch would be needed) but inside the hard bound.
		wp_set_current_user( 0 );
		$data = $this->exchange( $code, $pkce['verifier'], $over );
		$this->assertArrayHasKey( 'refresh_token', $data, (string) wp_json_encode( $data ) );
		$refreshed = $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $data['refresh_token'], 'client_id' => self::URL ) );
		$this->assertSame( 200, $refreshed->get_status() );
		$this->assertCount( 1, $this->calls, 'no fetch from the token endpoint' );
	}

	public function test_the_authorize_page_does_not_fetch_before_login_and_sends_the_user_to_wp_login(): void {
		$this->respond_with( $this->document() );
		wp_set_current_user( 0 );
		$pkce   = $this->pkce();
		$result = $this->authorize( $this->auth_params( $pkce['challenge'], array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' ) ) );

		$this->assertSame( 'redirect', $result['kind'] );
		$this->assertStringContainsString( 'wp-login.php', $result['location'] );
		$this->assertCount( 0, $this->calls );
		$this->assertNull( $this->stored() );
	}

	public function test_the_authorize_page_does_not_fetch_for_a_user_who_cannot_manage_options(): void {
		$this->respond_with( $this->document() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$pkce   = $this->pkce();
		$result = $this->authorize( $this->auth_params( $pkce['challenge'], array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' ) ) );

		$this->assertSame( 'page', $result['kind'] );
		$this->assertSame( 403, $result['status'] );
		$this->assertCount( 0, $this->calls );
	}

	public function test_a_stale_stored_client_is_not_refreshed_before_login_but_is_after_it(): void {
		$this->respond_with( $this->document() );
		$this->find();
		$this->expire_cache( false );
		$pkce   = $this->pkce();
		$params = $this->auth_params( $pkce['challenge'], array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' ) );

		wp_set_current_user( 0 );
		$this->assertSame( 'redirect', $this->authorize( $params )['kind'] );
		$this->assertCount( 1, $this->calls, 'logged out: stored copy only' );

		// The app changed its redirect URI; after login the refreshed document is what counts.
		wp_set_current_user( $this->admin_id );
		$this->respond_with( $this->document( array( 'redirect_uris' => array( 'https://app.example/moved' ) ) ) );
		$result = $this->authorize( $params );
		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'page', $result['kind'] );
		$this->assertSame( 400, $result['status'], 'the old redirect URI is no longer registered' );
	}

	public function test_resolving_is_bounded_by_the_global_bucket_but_refreshing_a_stored_client_is_not(): void {
		$this->respond_with( $this->document() );
		$this->find();
		$this->expire_cache( false );
		for ( $i = 0; $i < Cimd::GLOBAL_LIMIT; $i++ ) {
			RateLimiter::hit( 'cimd_all', Cimd::GLOBAL_LIMIT, Cimd::GLOBAL_WINDOW );
		}
		$this->assertGreaterThan( 0, RateLimiter::hit( 'cimd_all', Cimd::GLOBAL_LIMIT, Cimd::GLOBAL_WINDOW ), 'bucket is full' );
		$calls = count( $this->calls );

		$other = 'https://other.cimd-host.test/new.json';
		$this->dns['other.cimd-host.test'] = array( '93.184.216.35' );
		$this->respond_with( $this->document( array(), $other ) );
		$this->assertRefused( $other );
		$this->assertCount( $calls, $this->calls, 'a new client waits for the bucket' );

		$this->respond_with( $this->document( array( 'client_name' => 'Renamed' ) ) );
		$this->assertSame( 'Renamed', $this->find()->name, 'a stored client still refreshes' );
		$this->assertCount( $calls + 1, $this->calls );
	}

	public function test_refreshing_a_stored_client_still_respects_the_per_host_bucket(): void {
		$this->respond_with( $this->document() );
		$this->find();
		$this->expire_cache( false );
		for ( $i = 0; $i < Cimd::HOST_LIMIT; $i++ ) {
			RateLimiter::hit( 'cimd_host_' . self::HOST, Cimd::HOST_LIMIT, Cimd::HOST_WINDOW );
		}
		$calls = count( $this->calls );
		$this->respond_with( $this->document( array( 'client_name' => 'Renamed' ) ) );
		$this->assertSame( 'Metadata App', $this->find()->name, 'served from the stored copy while the host is limited' );
		$this->assertCount( $calls, $this->calls );
	}

	// -- R1-004 / R3-006 / R4-002: the real resolution path and the pin -----------------------------------

	public function test_the_token_endpoint_refuses_a_stored_cimd_client_past_its_hard_bound_without_fetching(): void {
		$this->respond_with( $this->document() );
		$pkce = $this->pkce();
		$over = array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' );
		$code = $this->get_code( $pkce['challenge'], $over + array( 'scope' => 'nexoforge offline_access' ) );
		$data = $this->exchange( $code, $pkce['verifier'], $over );
		$this->assertArrayHasKey( 'refresh_token', $data );
		$pkce2 = $this->pkce();
		$code2 = $this->get_code( $pkce2['challenge'], $over + array( 'scope' => 'nexoforge offline_access' ) );
		$this->assertCount( 1, $this->calls );

		$this->expire_cache( true );
		wp_set_current_user( 0 );
		$exchange = $this->token_request( array(
			'grant_type' => 'authorization_code', 'code' => $code2, 'client_id' => self::URL,
			'redirect_uri' => 'https://app.example/callback', 'code_verifier' => $pkce2['verifier'],
		) );
		$this->assertSame( 401, $exchange->get_status() );
		$this->assertSame( 'invalid_client', $exchange->get_data()['error'] );
		// A refresh token nobody issued is not an authenticated caller: it never makes the server fetch.
		$forged = $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => 'forged', 'client_id' => self::URL ) );
		$this->assertSame( 'invalid_grant', $forged->get_data()['error'] );
		$this->assertCount( 1, $this->calls, 'no fetch from the token endpoint' );
	}

	/** @return string A CIMD client's refresh token, with the client now past its 24 h hard bound and nobody logged in. */
	private function cimd_refresh_token_past_hard_bound(): string {
		$this->respond_with( $this->document() );
		$pkce = $this->pkce();
		$over = array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' );
		$code = $this->get_code( $pkce['challenge'], $over + array( 'scope' => 'nexoforge offline_access' ) );
		$data = $this->exchange( $code, $pkce['verifier'], $over );
		$this->assertArrayHasKey( 'refresh_token', $data );
		$this->assertCount( 1, $this->calls );
		$this->expire_cache( true );
		wp_set_current_user( 0 );
		return $data['refresh_token'];
	}

	private function refresh_cimd( string $token ): \WP_REST_Response {
		return $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => self::URL ) );
	}

	public function test_a_valid_refresh_token_keeps_a_cimd_app_refreshing_across_the_hard_bound(): void {
		$token = $this->cimd_refresh_token_past_hard_bound();
		// The global bucket is for new clients only: a full one must not stop a known client's refresh.
		for ( $i = 0; $i < Cimd::GLOBAL_LIMIT + 1; $i++ ) {
			RateLimiter::hit( 'cimd_all', Cimd::GLOBAL_LIMIT, Cimd::GLOBAL_WINDOW );
		}
		$this->respond_with( $this->document( array( 'client_name' => 'Renamed' ) ) );

		$response = $this->refresh_cimd( $token );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'refresh_token', $data );
		$this->assertNotSame( $token, $data['refresh_token'] );
		$this->assertCount( 2, $this->calls, 'one fetch for the refresh' );
		$this->assertSame( self::URL, $this->calls[1]['url'] );
		$this->assertSame( 'Renamed', $this->stored()['name'] );
		$this->assertFalse( Cimd::is_past_hard_bound( ( new ClientRepository() )->find_stored( self::URL ) ) );

		// The bound moved: the next rotation needs no fetch.
		$this->assertSame( 200, $this->refresh_cimd( $data['refresh_token'] )->get_status() );
		$this->assertCount( 2, $this->calls );
	}

	/** S16.1 (B6): the document re-fetched by this very request decides, not the copy read before it. */
	public function test_a_cimd_document_that_dropped_refresh_token_is_refused_on_the_refetching_request_and_the_family_revoked(): void {
		$token = $this->cimd_refresh_token_past_hard_bound();
		$this->respond_with( $this->document( array( 'grant_types' => array( 'authorization_code' ) ) ) );
		$before = count( $this->rows( "client_id = '" . self::URL . "'" ) );

		$response = $this->refresh_cimd( $token );
		$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'unauthorized_client', $response->get_data()['error'] );
		$this->assertArrayNotHasKey( 'access_token', $response->get_data() );
		$this->assertArrayNotHasKey( 'refresh_token', $response->get_data() );
		$this->assertCount( 2, $this->calls, 'the document was re-fetched once' );
		$this->assertSame( array( 'authorization_code' ), $this->find()->grant_types, 'the refreshed document is stored' );
		$this->assertCount( $before, $this->rows( "client_id = '" . self::URL . "'" ), 'no new token was issued' );
		$this->assertSame( array(), $this->rows( "client_id = '" . self::URL . "' AND revoked = 0 AND type IN ('refresh','access')" ), 'the family is revoked: the client can no longer refresh' );

		// Presenting the token again is refused by the stored grants, and nothing is fetched for it.
		$this->assertSame( 'unauthorized_client', $this->refresh_cimd( $token )->get_data()['error'], 'client still lacks the grant' );
		$this->assertCount( 2, $this->calls );
	}

	/** @dataProvider invalid_documents */
	public function test_a_cimd_refresh_with_an_invalid_or_missing_document_revokes_the_family_and_removes_the_client( int $status, string $client_id ): void {
		$token = $this->cimd_refresh_token_past_hard_bound();
		$this->respond_with( $this->document( array( 'client_id' => $client_id ) ), array(), $status );
		$response = $this->refresh_cimd( $token );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'invalid_client', $response->get_data()['error'] );
		$this->assertNull( $this->stored(), 'client removed' );
		$this->assertSame( array(), $this->rows( "client_id = '" . self::URL . "' AND revoked = 0" ), 'family revoked' );
	}

	/** @return array<string,array{int,string}> */
	public static function invalid_documents(): array {
		return array(
			'404'                  => array( 404, self::URL ),
			'client_id mismatch'   => array( 200, 'https://elsewhere.test/x.json' ),
		);
	}

	/** S13.2: 503 temporarily_unavailable, retry hint, never cached; CORS comes from the route (see TokenTest). */
	private function assertUnavailable( \WP_REST_Response $response ): void {
		$this->assertSame( 503, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'temporarily_unavailable', $data['error'] );
		$this->assertNotSame( '', (string) ( $data['error_description'] ?? '' ) );
		$headers = $response->get_headers();
		$this->assertSame( '60', (string) ( $headers['Retry-After'] ?? '' ) );
		$this->assertSame( 'no-store', $headers['Cache-Control'] ?? '' );
		$this->assertSame( 'no-cache', $headers['Pragma'] ?? '' );
		$this->assertArrayHasKey( 'Access-Control-Allow-Origin', ( new \NexoForge\OAuth\TokenEndpoint() )->cors_headers( '/nexoforge/oauth/token' ) );
	}

	public function test_a_cimd_refresh_past_the_hard_bound_with_the_document_unavailable_is_refused_but_keeps_the_family(): void {
		$token = $this->cimd_refresh_token_past_hard_bound();
		$this->respond_raw( 'oops', array(), 503 );
		$response = $this->refresh_cimd( $token );
		$this->assertUnavailable( $response );
		$this->assertNotNull( $this->stored(), 'the client stays' );
		$this->assertNotEmpty( $this->rows( "client_id = '" . self::URL . "' AND type = 'refresh' AND revoked = 0 AND used = 0" ), 'the refresh token is still usable' );
		$this->assertCount( 2, $this->calls );

		// A transport failure is the same.
		$this->response = new \WP_Error( 'http_request_failed', 'down' );
		$this->assertUnavailable( $this->refresh_cimd( $token ) );
		$this->assertNotNull( $this->stored() );

		// The client can retry once the document is back.
		$this->respond_with( $this->document() );
		$this->assertSame( 200, $this->refresh_cimd( $token )->get_status() );
	}

	public function test_a_cimd_refresh_past_the_hard_bound_respects_the_per_host_bucket_without_revoking(): void {
		$token = $this->cimd_refresh_token_past_hard_bound();
		for ( $i = 0; $i < Cimd::HOST_LIMIT; $i++ ) {
			RateLimiter::hit( 'cimd_host_' . self::HOST, Cimd::HOST_LIMIT, Cimd::HOST_WINDOW );
		}
		$this->respond_with( $this->document() );
		$this->assertUnavailable( $this->refresh_cimd( $token ) );
		$this->assertCount( 1, $this->calls, 'no fetch while the host is limited' );
		$this->assertNotEmpty( $this->rows( "client_id = '" . self::URL . "' AND type = 'refresh' AND revoked = 0" ) );
	}

	public function test_an_unknown_or_unusable_refresh_token_never_makes_the_server_fetch_a_cimd_document(): void {
		$token = $this->cimd_refresh_token_past_hard_bound();
		$this->respond_with( $this->document() );

		$this->assertSame( 'invalid_grant', $this->refresh_cimd( 'not-a-token' )->get_data()['error'], 'forged token' );
		$this->assertCount( 1, $this->calls );

		// An access token is not a refresh token.
		$access = $this->rows( "client_id = '" . self::URL . "' AND type = 'access'" )[0];
		$this->assertCount( 1, $this->calls );

		// A live refresh token that belongs to another (stored, past-bound) client.
		$other = 'https://other.cimd-host.test/new.json';
		$this->dns['other.cimd-host.test'] = array( '93.184.216.35' );
		$this->respond_with( $this->document( array(), $other ) );
		wp_set_current_user( $this->admin_id );
		$this->find( $other );
		$this->expire_cache( true );
		wp_set_current_user( 0 );
		$calls = count( $this->calls );
		$wrong = $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => $other ) );
		$this->assertSame( 'invalid_grant', $wrong->get_data()['error'] );
		$this->assertCount( $calls, $this->calls, 'a token of another client' );

		// A revoked refresh token.
		( new \NexoForge\OAuth\TokenStore() )->revoke_family( (string) $access['family_id'] );
		$this->assertSame( 'invalid_grant', $this->refresh_cimd( $token )->get_data()['error'] );
		$this->assertCount( $calls, $this->calls, 'a revoked token' );
	}

	public function test_an_expired_refresh_token_of_a_cimd_app_past_the_hard_bound_never_fetches(): void {
		$token = $this->cimd_refresh_token_past_hard_bound();
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Schema::tokens_table() . ' SET expires_at = ' . ( time() - 5 ) . " WHERE type = 'refresh'" ); // phpcs:ignore
		$this->respond_with( $this->document() );
		$this->assertSame( 'invalid_grant', $this->refresh_cimd( $token )->get_data()['error'] );
		$this->assertCount( 1, $this->calls );
	}

	public function test_removing_a_cimd_client_revokes_its_tokens(): void {
		$this->respond_with( $this->document() );
		$pkce = $this->pkce();
		$over = array( 'client_id' => self::URL, 'redirect_uri' => 'https://app.example/callback' );
		$code = $this->get_code( $pkce['challenge'], $over + array( 'scope' => 'nexoforge offline_access' ) );
		$this->assertArrayHasKey( 'access_token', $this->exchange( $code, $pkce['verifier'], $over ) );
		$this->assertNotEmpty( $this->rows( "client_id = '" . self::URL . "' AND revoked = 0" ) );

		$this->expire_cache( false );
		$this->respond_with( $this->document(), array(), 404 );
		$this->assertNull( $this->find(), 'refresh removes the client' );
		$this->assertSame( array(), $this->rows( "client_id = '" . self::URL . "' AND revoked = 0" ), 'refresh removal revoked the tokens' );
	}

	public function test_the_purge_revokes_the_tokens_of_the_cimd_clients_it_removes(): void {
		$this->respond_with( $this->document() );
		$this->find();
		( new \NexoForge\OAuth\TokenStore() )->issue( 'access', array( 'client_id' => self::URL, 'family_id' => 'fam', 'resource' => 'r', 'scope' => 'nexoforge', 'user_id' => $this->admin_id ), 100 );
		$this->expire_cache( true );
		Cimd::purge();
		$this->assertNull( $this->stored() );
		$this->assertSame( array(), $this->rows( "client_id = '" . self::URL . "' AND revoked = 0" ) );
	}

	public function test_the_dns_seams_are_a_test_only_switch(): void {
		// In the test run the constant is defined by tests/bootstrap.php: seams work.
		$this->assertTrue( defined( 'NEXOFORGE_TESTING' ) );
		Cimd::seam( 'dns_get_record', static fn() => array() );
		Cimd::reset_seams();

		// Without the constant (a production request) the same call must not change anything.
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( ! function_exists( 'shell_exec' ) || in_array( 'shell_exec', $disabled, true ) ) {
			$this->markTestSkipped( 'This check runs PHP in a subprocess and shell_exec() is not available here.' );
		}
		if ( '' === PHP_BINARY || ! is_file( PHP_BINARY ) || ! is_executable( PHP_BINARY ) ) {
			$this->markTestSkipped( 'This check runs PHP in a subprocess and PHP_BINARY (' . PHP_BINARY . ') is not an executable file.' );
		}
		$autoload = dirname( __DIR__, 3 ) . '/vendor/autoload.php';
		$script   = 'require ' . var_export( $autoload, true ) . ';'
			. 'try { \NexoForge\OAuth\Cimd::seam( "dns_get_record", static fn() => array( array( "ip" => "10.0.0.1" ) ) ); echo "ACCEPTED"; }'
			. 'catch ( \Throwable $e ) { echo "REFUSED"; }'
			. 'echo "|" . ( defined( "NEXOFORGE_TESTING" ) ? "defined" : "undefined" );';
		$output = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=0 -r ' . escapeshellarg( $script ) . ' 2>&1' );
		$this->assertStringStartsWith( 'REFUSED|undefined', $output );
	}

	private function use_real_resolver(): void {
		remove_filter( 'nexoforge_oauth_cimd_resolve_host', array( $this, 'fake_dns' ), 10 );
	}

	public function test_dns_collects_a_and_aaaa_records_without_duplicates(): void {
		$seen = array();
		Cimd::seam( 'dns_get_record', static function ( $host, $type ) use ( &$seen ) {
			$seen[] = array( $host, $type );
			return array( array( 'ip' => '93.184.216.34' ), array( 'ipv6' => '2606:4700:4700::1111' ), array( 'ip' => '93.184.216.34' ), array( 'target' => 'alias.example' ) );
		} );
		$this->assertSame( array( '93.184.216.34', '2606:4700:4700::1111' ), Cimd::dns( self::HOST ) );
		$this->assertSame( array( array( self::HOST, DNS_A | DNS_AAAA ) ), $seen );
	}

	public function test_dns_falls_back_to_gethostbynamel_and_gives_up_cleanly(): void {
		Cimd::seam( 'dns_get_record', static fn() => array() );
		Cimd::seam( 'gethostbynamel', static fn( $host ) => self::HOST === $host ? array( '93.184.216.34' ) : false );
		$this->assertSame( array( '93.184.216.34' ), Cimd::dns( self::HOST ) );

		Cimd::seam( 'dns_get_record', static fn() => false );
		Cimd::seam( 'gethostbynamel', static fn() => false );
		$this->assertSame( array(), Cimd::dns( self::HOST ) );
	}

	public function test_the_real_resolution_path_fetches_public_hosts_and_refuses_private_answers(): void {
		$this->use_real_resolver();
		$this->respond_with( $this->document() );

		Cimd::seam( 'dns_get_record', static fn() => array( array( 'ip' => '93.184.216.34' ), array( 'ip' => '10.0.0.8' ) ) );
		$this->assertRefused( self::URL, 'one private address poisons the answer' );
		$this->assertCount( 0, $this->calls );

		Cimd::seam( 'dns_get_record', static fn() => array() );
		Cimd::seam( 'gethostbynamel', static fn() => array( '169.254.169.254' ) );
		$this->assertRefused( self::URL, 'the fallback answer is checked too' );
		$this->assertCount( 0, $this->calls );

		Cimd::seam( 'dns_get_record', static fn() => array() );
		Cimd::seam( 'gethostbynamel', static fn() => false );
		$this->assertRefused( self::URL, 'no answer, no fetch' );
		$this->assertCount( 0, $this->calls );

		Cimd::seam( 'dns_get_record', static fn() => array( array( 'ip' => '93.184.216.34' ) ) );
		$this->assertNotNull( $this->find() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_the_connection_is_pinned_to_the_validated_addresses_with_curlopt_resolve(): void {
		$this->use_real_resolver();
		Cimd::seam( 'dns_get_record', static fn() => array( array( 'ip' => '93.184.216.34' ), array( 'ipv6' => '2606:4700:4700::1111' ) ) );
		$set = array();
		Cimd::seam( 'curl_setopt', static function ( $handle, $option, $value ) use ( &$set ) {
			$set[] = array( $handle, $option, $value );
			return true;
		} );
		$active = array();
		$this->during_request = function ( string $url ) use ( &$active ): void {
			$active[] = false !== has_action( 'http_api_curl' );
			$handle = curl_init( $url ); // The very action WordPress fires with its real handle.
			do_action_ref_array( 'http_api_curl', array( &$handle, array(), $url ) );
		};
		$this->respond_with( $this->document() );

		$this->assertNotNull( $this->find() );

		$this->assertSame( array( true ), $active, 'the pin hook is installed for the request' );
		$this->assertFalse( has_action( 'http_api_curl' ), 'and removed again afterwards' );
		$this->assertCount( 1, $set );
		$this->assertInstanceOf( \CurlHandle::class, $set[0][0] );
		$this->assertSame( CURLOPT_RESOLVE, $set[0][1] );
		$this->assertSame( array( self::HOST . ':443:93.184.216.34,[2606:4700:4700::1111]' ), $set[0][2] );
	}

	public function test_no_pin_is_installed_when_the_resolver_filter_supplies_the_addresses(): void {
		$active = array();
		$this->during_request = static function () use ( &$active ): void {
			$active[] = has_action( 'http_api_curl' );
		};
		$this->respond_with( $this->document() );
		$this->assertNotNull( $this->find() );
		$this->assertSame( array( false ), $active );
	}

	public function test_the_fetch_is_refused_when_wordpress_will_not_use_curl(): void {
		$this->use_real_resolver();
		Cimd::seam( 'dns_get_record', static fn() => array( array( 'ip' => '93.184.216.34' ) ) );
		Cimd::seam( 'curl_transport', static fn() => false );
		$this->respond_with( $this->document() );

		$this->assertRefused( self::URL, 'without cURL the pin cannot be applied, so nothing is fetched' );
		$this->assertCount( 0, $this->calls );

		Cimd::seam( 'curl_transport', static fn() => true );
		$this->assertNotNull( $this->find() );
	}

	public function test_this_installation_uses_curl_as_the_transport(): void {
		$this->use_real_resolver();
		Cimd::seam( 'dns_get_record', static fn() => array( array( 'ip' => '93.184.216.34' ) ) );
		$this->respond_with( $this->document() );
		$this->assertNotNull( $this->find(), 'the real transport probe accepts the stack the tests run on' );
	}

	/**
	 * Fetches `/doc.json` from a local socket through a real cURL handle that only the pin can
	 * point there: the host name does not resolve anywhere.
	 *
	 * @return array{body:string,error:int,primary_ip:string,request:string}
	 */
	private function pinned_get( string $bind, string $pin_ip, bool $pinned = true ): array {
		$server = @stream_socket_server( 'tcp://' . $bind . ':0', $errno, $errstr );
		if ( false === $server ) {
			$this->markTestSkipped( 'Cannot listen on ' . $bind . ': ' . $errstr );
		}
		$name = (string) stream_socket_get_name( $server, false );
		$port = (int) substr( $name, (int) strrpos( $name, ':' ) + 1 );
		stream_set_blocking( $server, false );

		$host = 'pinned.cimd-host.test';
		$ch   = curl_init( 'http://' . $host . ':' . $port . '/doc.json' );
		curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4 ) );
		if ( $pinned ) {
			( Cimd::pin_hook( $host, $port, array( $pin_ip ) ) )( $ch );
		}
		$multi = curl_multi_init();
		curl_multi_add_handle( $multi, $ch );

		$conn     = null;
		$request  = '';
		$errno    = -1;
		$running  = 1;
		$deadline = microtime( true ) + 8;
		do {
			curl_multi_exec( $multi, $running );
			if ( null === $conn ) {
				$accepted = @stream_socket_accept( $server, 0 );
				if ( false !== $accepted ) {
					$conn = $accepted;
					stream_set_blocking( $conn, false );
				}
			}
			if ( null !== $conn ) {
				$request .= (string) fread( $conn, 4096 );
				if ( str_contains( $request, "\r\n\r\n" ) ) {
					fwrite( $conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}" );
					fclose( $conn );
					$conn = null;
				}
			}
			while ( false !== ( $done = curl_multi_info_read( $multi ) ) ) {
				$errno = (int) $done['result'];
			}
			if ( $running ) {
				curl_multi_select( $multi, 0.05 );
			}
		} while ( $running && microtime( true ) < $deadline );

		$result = array(
			'body'       => (string) curl_multi_getcontent( $ch ),
			'error'      => $errno,
			'primary_ip' => (string) curl_getinfo( $ch, CURLINFO_PRIMARY_IP ),
			'request'    => $request,
		);
		curl_multi_remove_handle( $multi, $ch );
		curl_multi_close( $multi );
		fclose( $server );
		return $result;
	}

	public function test_the_pin_format_really_redirects_a_curl_connection_ipv4(): void {
		$control = $this->pinned_get( '127.0.0.1', '127.0.0.1', false );
		$this->assertSame( CURLE_COULDNT_RESOLVE_HOST, $control['error'], 'without the pin the name leads nowhere' );

		$result = $this->pinned_get( '127.0.0.1', '127.0.0.1' );
		$this->assertSame( 0, $result['error'], 'curl error ' . $result['error'] );
		$this->assertSame( '{}', $result['body'] );
		$this->assertSame( '127.0.0.1', $result['primary_ip'] );
		$this->assertMatchesRegularExpression( '/^Host: pinned\.cimd-host\.test:\d+\r$/mi', $result['request'], 'the Host header keeps the name' );
	}

	public function test_the_pin_format_really_redirects_a_curl_connection_ipv6(): void {
		$result = $this->pinned_get( '[::1]', '::1' );
		$this->assertSame( 0, $result['error'], 'curl error ' . $result['error'] );
		$this->assertSame( '{}', $result['body'] );
		$this->assertSame( '::1', $result['primary_ip'] );
	}

	// -- R3-002: grant types from the document -----------------------------------------------------------

	public function test_declared_grant_types_are_stored_and_absent_ones_default_to_both(): void {
		$this->respond_with( $this->document() );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $this->find()->grant_types, 'documented default' );

		$other = 'https://metadata.cimd-host.test/no-refresh.json';
		$this->respond_with( $this->document( array( 'grant_types' => array( 'authorization_code' ) ), $other ) );
		$this->assertSame( array( 'authorization_code' ), $this->find( $other )->grant_types );
		$this->assertSame( 'authorization_code', $this->stored( $other )['grant_types'] );

		$this->expire_cache( false );
		$this->respond_with( $this->document( array( 'grant_types' => array( 'authorization_code', 'refresh_token' ) ), $other ) );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $this->find( $other )->grant_types, 'a refresh picks up the change' );
	}

	public function test_unsupported_extra_grant_and_response_types_are_ignored_like_claudes_document(): void {
		// Shape of https://claude.ai/oauth/mcp-oauth-client-metadata (checked 2026-12-03).
		$this->respond_with( $this->document( array(
			'grant_types'    => array( 'authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:jwt-bearer' ),
			'response_types' => array( 'code', 'token' ),
		) ) );

		$client = $this->find();

		$this->assertNotNull( $client, 'document with extra grant types is accepted' );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $client->grant_types, 'only supported grants are stored' );
		$this->assertFalse( $client->allows_grant( 'urn:ietf:params:oauth:grant-type:jwt-bearer' ) );
	}
}
