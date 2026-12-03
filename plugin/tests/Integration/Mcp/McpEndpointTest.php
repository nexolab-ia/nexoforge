<?php

namespace NexoForge\Tests\Integration\Mcp;

use NexoForge\Access\AiUser;
use NexoForge\Access\Role;
use NexoForge\Mcp\ConnectorKey;
use WP_REST_Request;
use WP_UnitTestCase;

final class McpEndpointTest extends WP_UnitTestCase {

	use McpClient;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_no_key_is_401(): void {
		$response = $this->initialize();

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_401_without_credential_carries_resource_metadata_challenge(): void {
		$response = $this->initialize();

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame(
			'Bearer resource_metadata="' . \NexoForge\OAuth\Endpoints::prm_url() . '"',
			$response->get_headers()['WWW-Authenticate'] ?? null
		);
	}

	public function test_401_with_invalid_credential_adds_invalid_token_error(): void {
		( new ConnectorKey() )->generate();
		$expected = 'Bearer resource_metadata="' . \NexoForge\OAuth\Endpoints::prm_url() . '", error="invalid_token"';

		$this->assertSame( $expected, $this->initialize( $this->bearer( 'nope' ) )->get_headers()['WWW-Authenticate'] ?? null );
		$this->assertSame( $expected, $this->initialize( array( 'X-NexoForge-Key' => 'nope' ) )->get_headers()['WWW-Authenticate'] ?? null );
	}

	public function test_403_has_no_challenge_and_valid_key_still_returns_200(): void {
		$key = ( new ConnectorKey() )->generate();
		$ok  = $this->initialize( $this->bearer( $key ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $ok->get_headers() );

		update_option( AiUser::ACCESS_OPTION, '0' );
		$off = $this->initialize( $this->bearer( $key ) );
		$this->assertSame( 403, $off->get_status() );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', $off->get_headers() );
	}

	public function test_wrong_key_is_401(): void {
		( new ConnectorKey() )->generate();

		$this->assertSame( 401, $this->initialize( $this->bearer( 'nope' ) )->get_status() );
		$this->assertSame( 401, $this->initialize( array(), array( 'key' => 'nope' ) )->get_status() );
		update_option( 'nexoforge_allow_query_key', '1' );
		$this->assertSame( 401, $this->initialize( array(), array( 'key' => 'nope' ) )->get_status() );
		$this->assertSame( 401, $this->initialize( array( 'X-NexoForge-Key' => 'nope' ) )->get_status() );
	}

	public function test_key_never_generated_is_401(): void {
		$this->assertSame( 401, $this->initialize( $this->bearer( '' ) )->get_status() );
	}

	public function test_admin_cookie_without_key_is_401(): void {
		( new ConnectorKey() )->generate();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 401, $this->initialize()->get_status() );
	}

	public function test_bearer_key_full_session_runs_as_ai_user(): void {
		$key     = ( new ConnectorKey() )->generate();
		$headers = $this->bearer( $key );

		$init = $this->initialize( $headers );
		$this->assertSame( 200, $init->get_status() );
		$this->assertSame( $this->ai_id, get_current_user_id() );
		$session = $init->get_headers()['Mcp-Session-Id'] ?? '';
		$this->assertNotSame( '', $session );
		$headers['Mcp-Session-Id'] = $session;

		$list  = $this->payload( $this->rpc( 'tools/list', array(), $headers, array(), 2 ) );
		$names = wp_list_pluck( $list['result']['tools'], 'name' );
		$this->assertContains( 'nexoforge-get-site-info', $names );

		$call = $this->payload( $this->rpc( 'tools/call', array( 'name' => 'nexoforge-get-site-info', 'arguments' => new \stdClass() ), $headers, array(), 3 ) );
		$this->assertArrayNotHasKey( 'error', $call, wp_json_encode( $call ) );
		$info = $call['result']['structuredContent'] ?? json_decode( $call['result']['content'][0]['text'], true );
		$this->assertSame( 'nexoforge-ai', $info['current_user_login'] );
		$this->assertSame( get_bloginfo( 'name' ), $info['name'] );
		$this->assertSame( home_url(), $info['url'] );
		$this->assertSame( get_bloginfo( 'version' ), $info['wordpress_version'] );
		$this->assertSame( NEXOFORGE_VERSION, $info['nexoforge_version'] );
		$this->assertArrayHasKey( 'divi_version', $info );
	}

	public function test_query_key_is_off_by_default_and_says_so(): void {
		$key = ( new ConnectorKey() )->generate();
		$this->assertFalse( get_option( 'nexoforge_allow_query_key', false ) );

		$response = $this->initialize( array(), array( 'key' => $key ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertStringContainsString( 'Keys in the URL are disabled', wp_json_encode( $response->get_data() ) );
		$this->assertSame( 0, get_current_user_id() );
		foreach ( array( '0', '', 'yes', 'true', '2' ) as $value ) {
			update_option( 'nexoforge_allow_query_key', $value );
			$this->assertSame( 401, $this->initialize( array(), array( 'key' => $key ) )->get_status(), 'value ' . $value );
		}
		// Headers keep working while the URL key is disabled.
		update_option( 'nexoforge_allow_query_key', '0' );
		$this->assertSame( 200, $this->initialize( $this->bearer( $key ) )->get_status() );
	}

	public function test_valid_header_wins_over_a_query_key_while_url_keys_are_disabled(): void {
		$key = ( new ConnectorKey() )->generate();

		$this->assertSame( 200, $this->initialize( $this->bearer( $key ), array( 'key' => 'garbage' ) )->get_status() );
		wp_set_current_user( 0 );
		$response = $this->initialize( array(), array( 'key' => $key ) );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'nexoforge_query_key_disabled', $response->get_data()['code'] ?? '' );
	}

	public function test_alternative_header_and_query_param_work(): void {
		$key = ( new ConnectorKey() )->generate();
		update_option( 'nexoforge_allow_query_key', '1' );

		$this->assertSame( 200, $this->initialize( array( 'X-NexoForge-Key' => $key ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 200, $this->initialize( array(), array( 'key' => $key ) )->get_status() );
		$this->assertSame( $this->ai_id, get_current_user_id() );
	}

	public function test_access_switch_off_is_403_even_with_valid_key(): void {
		$key = ( new ConnectorKey() )->generate();
		update_option( AiUser::ACCESS_OPTION, '0' );

		$response = $this->initialize( $this->bearer( $key ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_missing_ai_user_is_403(): void {
		$key = ( new ConnectorKey() )->generate();
		delete_option( AiUser::USER_OPTION );

		$this->assertSame( 403, $this->initialize( $this->bearer( $key ) )->get_status() );
	}

	public function test_regenerated_key_invalidates_old_one(): void {
		$old = ( new ConnectorKey() )->generate();
		$new = ( new ConnectorKey() )->generate();

		$this->assertNotSame( $old, $new );
		$this->assertSame( 401, $this->initialize( $this->bearer( $old ) )->get_status() );
		$this->assertSame( 200, $this->initialize( $this->bearer( $new ) )->get_status() );
	}

	public function test_revoke_invalidates_key(): void {
		$connector = new ConnectorKey();
		$key       = $connector->generate();
		$connector->revoke();

		$this->assertFalse( $connector->verify( $key ) );
		$this->assertSame( 401, $this->initialize( $this->bearer( $key ) )->get_status() );
	}

	public function test_key_format_and_hash_only_storage(): void {
		global $wpdb;
		$connector = new ConnectorKey();
		$key       = $connector->generate();

		$this->assertGreaterThanOrEqual( 40, strlen( $key ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $key );
		$this->assertTrue( $connector->verify( $key ) );
		$this->assertFalse( $connector->verify( $key . 'x' ) );
		$this->assertFalse( $connector->verify( '' ) );

		$stored = get_option( 'nexoforge_connector_key_hash' );
		$this->assertNotSame( $key, $stored );
		$this->assertStringNotContainsString( $key, (string) $stored );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'nexoforge_connector_key_hash' ) );
		$this->assertContains( $autoload, array( 'no', 'off' ) );
		$this->assertNotSame( $key, ( new ConnectorKey() )->generate() );
	}

	public function test_ability_registered_with_expected_shape(): void {
		$ability = wp_get_ability( 'nexoforge/get-site-info' );

		$this->assertNotNull( $ability );
		$this->assertSame( 'nexoforge', $ability->get_category() );
		$this->assertArrayNotHasKey( 'mcp', $ability->get_meta() );
		$this->assertNotTrue( $ability->get_meta()['public'] ?? false );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertTrue( $ability->check_permissions() );
		wp_set_current_user( 0 );
		$this->assertNotTrue( $ability->check_permissions() );
	}

	public function test_valid_session_id_without_key_is_401(): void {
		$key  = ( new ConnectorKey() )->generate();
		$init = $this->initialize( $this->bearer( $key ) );
		$sid  = $init->get_headers()['Mcp-Session-Id'] ?? '';
		$this->assertNotSame( '', $sid );
		wp_set_current_user( 0 );

		$response = $this->rpc( 'tools/list', array(), array( 'Mcp-Session-Id' => $sid ), array(), 2 );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_access_off_with_wrong_key_is_401_not_403(): void {
		( new ConnectorKey() )->generate();
		update_option( AiUser::ACCESS_OPTION, '0' );

		$this->assertSame( 401, $this->initialize( $this->bearer( 'nope' ) )->get_status() );
	}

	public function test_revoking_the_last_key_returns_401(): void {
		$connector = new ConnectorKey();
		$key       = $connector->generate();
		$this->assertSame( 200, $this->initialize( $this->bearer( $key ) )->get_status() );
		$connector->revoke();

		$this->assertSame( 401, $this->initialize( $this->bearer( $key ) )->get_status() );
	}

	public function test_admin_cookie_with_valid_key_still_runs_as_ai_user(): void {
		$key = ( new ConnectorKey() )->generate();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$headers = $this->bearer( $key );
		$init    = $this->initialize( $headers );
		$this->assertSame( 200, $init->get_status() );
		$headers['Mcp-Session-Id'] = $init->get_headers()['Mcp-Session-Id'] ?? '';

		$call = $this->payload( $this->rpc( 'tools/call', array( 'name' => 'nexoforge-get-site-info', 'arguments' => new \stdClass() ), $headers, array(), 3 ) );

		$info = $call['result']['structuredContent'] ?? json_decode( $call['result']['content'][0]['text'], true );
		$this->assertSame( 'nexoforge-ai', $info['current_user_login'] );
	}

	public function test_x_nexoforge_key_header_initializes(): void {
		$key = ( new ConnectorKey() )->generate();

		$response = $this->initialize( array( 'X-NexoForge-Key' => $key ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->ai_id, get_current_user_id() );
	}

	public function test_default_adapter_server_does_not_expose_nexoforge_abilities(): void {
		$route = '/mcp/mcp-adapter-default-server';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$init = $this->rpc(
			'initialize',
			array( 'protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 'phpunit', 'version' => '1' ) ),
			array(),
			array(),
			1,
			$route
		);
		$this->assertSame( 200, $init->get_status(), wp_json_encode( $init->get_data() ) );
		$headers = array( 'Mcp-Session-Id' => $init->get_headers()['Mcp-Session-Id'] ?? '' );

		$list = wp_json_encode( $this->payload( $this->rpc( 'tools/list', array(), $headers, array(), 2, $route ) ) );
		$this->assertStringContainsString( 'mcp-adapter-discover-abilities', $list, 'Default server is up.' );
		$this->assertStringNotContainsString( 'nexoforge', $list );

		$discover = wp_json_encode( $this->payload( $this->rpc( 'tools/call', array( 'name' => 'mcp-adapter-discover-abilities', 'arguments' => new \stdClass() ), $headers, array(), 3, $route ) ) );
		$this->assertStringNotContainsString( 'get-site-info', $discover );

		$exec = $this->payload( $this->rpc( 'tools/call', array( 'name' => 'mcp-adapter-execute-ability', 'arguments' => array( 'ability_name' => 'nexoforge/get-site-info', 'parameters' => new \stdClass() ) ), $headers, array(), 4, $route ) );
		$this->assertStringNotContainsString( 'current_user_login', (string) wp_json_encode( $exec ) );
		$this->assertTrue( isset( $exec['error'] ) || ! empty( $exec['result']['isError'] ), wp_json_encode( $exec ) );
	}
}
