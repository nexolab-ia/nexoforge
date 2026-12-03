<?php

namespace NexoForge\Tests\Integration\Admin;

use NexoForge\Admin\Screen;
use NexoForge\OAuth\ClientRepository;
use NexoForge\OAuth\Endpoints;
use NexoForge\OAuth\Schema;
use NexoForge\OAuth\TokenStore;
use NexoForge\Tests\Integration\Mcp\McpClient;
use NexoForge\Tests\Integration\OAuth\OAuthFlow;
use WP_UnitTestCase;

/** Connection tab → "Connected apps": the list and the Disconnect actions (S5.9, S5.8). */
final class ConnectedAppsTest extends WP_UnitTestCase {

	use McpClient;
	use OAuthFlow;

	private const DCR = 'dcr-0123456789abcdef';

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
		$this->set_up_oauth();
	}

	public function tear_down(): void {
		$this->tear_down_oauth();
		parent::tear_down();
	}

	/** @param array<string,string> $fields */
	private function act( string $name, array $fields = array(), ?string $nonce_action = null, ?string $nonce = null ): string {
		$action = 'nexoforge_' . $name;
		$_POST  = $_REQUEST = array_merge(
			array( 'action' => $action, '_wpnonce' => $nonce ?? wp_create_nonce( $nonce_action ?? $action ) ),
			$fields
		);
		try {
			do_action( 'admin_post_' . $action );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'redirect:', $e->getMessage() );
			return substr( $e->getMessage(), 9 );
		}
		$this->fail( 'No redirect.' );
	}

	private function render(): string {
		$_GET = array( 'page' => 'nexoforge', 'tab' => 'connection' );
		ob_start();
		try {
			( new Screen() )->render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function connected_section( string $html ): string {
		$this->assertSame( 1, preg_match( '#<h2>Connected apps</h2>(.*?)<h2>Connect an AI app</h2>#s', $html, $m ), 'section present' );
		return $m[1];
	}

	/** Stores one token row directly (no HTTP flow). */
	private function token( string $type, string $client_id, string $family, int $ttl, array $state = array(), ?int $user = null ): string {
		global $wpdb;
		$plain = ( new TokenStore() )->issue( $type, array(
			'client_id' => $client_id,
			'family_id' => $family,
			'resource'  => Endpoints::resource(),
			'scope'     => 'nexoforge',
			'user_id'   => $user ?? $this->admin_id,
		), 100 );
		$wpdb->update( Schema::tokens_table(), array_merge( array( 'expires_at' => time() + $ttl ), $state ), array( 'token_hash' => TokenStore::hash( $plain ) ) );
		return $plain;
	}

	/** Inserts a client row without any sanitising (a third party controls these values). */
	private function raw_client( string $id, string $name, string $source ): void {
		global $wpdb;
		$wpdb->insert( Schema::clients_table(), array(
			'client_id'     => $id,
			'name'          => $name,
			'redirect_uris' => (string) wp_json_encode( array( self::CALLBACK ) ),
			'source'        => $source,
			'created_at'    => time() - 1000,
		) );
	}

	private function live( string $client_id ): bool {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::tokens_table() . ' WHERE client_id = %s AND revoked = 0', $client_id ) ) > 0; // phpcs:ignore
	}

	/** Two clients with a real, working token each: the default one and a DCR one. */
	private function connect_two(): array {
		( new ClientRepository() )->create( self::DCR, 'Registered App', array( self::CALLBACK ), 'dcr' );
		$a    = $this->issue_tokens();
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'], array( 'client_id' => self::DCR, 'scope' => 'nexoforge offline_access' ) );
		$b    = $this->exchange( $code, $pkce['verifier'], array( 'client_id' => self::DCR ) );
		$this->assertArrayHasKey( 'access_token', $b );
		wp_set_current_user( $this->admin_id );
		return array( $a, $b );
	}

	private function mcp_status( string $access_token ): int {
		wp_set_current_user( 0 );
		$status = $this->initialize( $this->bearer( $access_token ) )->get_status();
		wp_set_current_user( $this->admin_id );
		return $status;
	}

	public function test_empty_state(): void {
		$section = $this->connected_section( $this->render() );
		$this->assertStringContainsString( 'No apps are connected yet.', $section );
		$this->assertStringNotContainsString( 'Disconnect', $section );
	}

	public function test_lists_only_clients_with_a_live_token_family(): void {
		$live_access  = 'https://live-access.example/c.json';
		$live_refresh = 'live-refresh-client';
		$clients      = array(
			$live_access   => 'Live Access App',
			$live_refresh  => 'Live Refresh App',
			'expired-c'    => 'Expired App',
			'revoked-c'    => 'Revoked App',
			'code-only'    => 'Code Only App',
			'never-c'      => 'Never Used App',
			'used-refresh' => 'Used Refresh App',
		);
		foreach ( $clients as $id => $name ) {
			$this->raw_client( $id, $name, 'dcr' );
		}
		$this->token( TokenStore::ACCESS, $live_access, 'f1', 3600 );
		$this->token( TokenStore::ACCESS, $live_refresh, 'f2', -5 );
		$this->token( TokenStore::REFRESH, $live_refresh, 'f2', 3600 );
		$this->token( TokenStore::ACCESS, 'expired-c', 'f3', -5 );
		$this->token( TokenStore::REFRESH, 'expired-c', 'f3', -5 );
		$this->token( TokenStore::ACCESS, 'revoked-c', 'f4', 3600, array( 'revoked' => 1 ) );
		$this->token( TokenStore::CODE, 'code-only', 'f5', 60 );
		$this->token( TokenStore::ACCESS, 'used-refresh', 'f6', -5 );
		$this->token( TokenStore::REFRESH, 'used-refresh', 'f6', 3600, array( 'used' => 1 ) );

		$section = $this->connected_section( $this->render() );

		$this->assertStringContainsString( 'Live Access App', $section );
		$this->assertStringContainsString( 'Live Refresh App', $section );
		foreach ( array( 'Expired App', 'Revoked App', 'Code Only App', 'Never Used App', 'Used Refresh App' ) as $name ) {
			$this->assertStringNotContainsString( $name, $section, $name );
		}
		$this->assertSame( 2, substr_count( $section, 'name="client_id"' ) );
		$this->assertStringContainsString( 'Disconnect all apps', $section );
		$this->assertStringNotContainsString( 'No apps are connected yet.', $section );
	}

	public function test_row_shows_source_approver_since_and_last_used(): void {
		global $wpdb;
		$this->raw_client( 'https://doc.example/client.json', 'Doc App', 'cimd' );
		$this->raw_client( 'dcr-xyz', 'Auto App', 'dcr' );
		$wpdb->update( Schema::clients_table(), array( 'last_used' => 1700000000 ), array( 'client_id' => 'dcr-xyz' ) );
		wp_update_user( array( 'ID' => $this->admin_id, 'display_name' => 'Ana Admin' ) );
		$this->token( TokenStore::ACCESS, 'https://doc.example/client.json', 'g1', 3600 );
		$this->token( TokenStore::ACCESS, 'dcr-xyz', 'g2', 3600 );
		$wpdb->update( Schema::tokens_table(), array( 'created_at' => 1690000000 ), array( 'client_id' => 'dcr-xyz' ) );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		$section = $this->connected_section( $this->render() );

		$this->assertStringContainsString( 'doc.example', $section, 'CIMD domain' );
		$this->assertStringContainsString( 'registered automatically', $section );
		$this->assertStringContainsString( 'Ana Admin', $section );
		$this->assertStringContainsString( esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', 1690000000 ), $format ) ), $section, 'connected since' );
		$this->assertStringContainsString( esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', 1700000000 ), $format ) ), $section, 'last used' );
		foreach ( array( 'App', 'Source', 'Approved by', 'Connected since', 'Last used' ) as $heading ) {
			$this->assertStringContainsString( '>' . $heading . '</th>', $section );
		}
		$this->assertStringContainsString( 'Never', $section, 'Doc App was never used' );
	}

	public function test_third_party_values_are_escaped(): void {
		$id = 'https://evil.example/x"onfocus="alert(2)';
		$this->raw_client( $id, '<script>alert(1)</script><img src=x onerror=alert(3)>', 'cimd' );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'display_name' => '<b>Mallory</b>' ), array( 'ID' => $user ) );
		clean_user_cache( $user );
		$this->token( TokenStore::ACCESS, $id, 'h1', 3600, array(), $user );

		$section = $this->connected_section( $this->render() );

		$this->assertStringNotContainsString( '<script>alert(1)', $section );
		$this->assertStringNotContainsString( '<img src=x', $section );
		$this->assertStringNotContainsString( '<b>Mallory', $section );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $section );
		$this->assertStringContainsString( '&lt;b&gt;Mallory&lt;/b&gt;', $section );
		$this->assertStringNotContainsString( 'value="' . $id, $section );
		$this->assertStringContainsString( 'value="https://evil.example/x&quot;onfocus=&quot;alert(2)"', $section );
	}

	public function test_disconnect_revokes_that_client_only_and_deletes_dcr_client(): void {
		[ $a, $b ] = $this->connect_two();
		$this->assertSame( 200, $this->mcp_status( $a['access_token'] ) );
		$this->assertSame( 200, $this->mcp_status( $b['access_token'] ) );

		$location = $this->act( 'disconnect_app', array( 'client_id' => self::DCR ), 'nexoforge_disconnect_app' . self::DCR );

		$this->assertStringContainsString( 'tab=connection', $location );
		$this->assertSame( 401, $this->mcp_status( $b['access_token'] ), 'disconnected token is dead' );
		$this->assertSame( 200, $this->mcp_status( $a['access_token'] ), 'other app untouched' );
		$this->assertNull( ( new ClientRepository() )->find_stored( self::DCR ), 'DCR client deleted' );
		$this->assertNotNull( ( new ClientRepository() )->find_stored( self::CLIENT ) );
		$this->assertFalse( $this->live( self::DCR ) );
		$this->assertTrue( $this->live( self::CLIENT ) );
		$this->assertArrayNotHasKey( 'access_token', $this->refresh( $b['refresh_token'], array( 'client_id' => self::DCR ) ), 'refresh token dead too' );
		$html = $this->render();
		$this->assertStringContainsString( 'disconnected', $html );
		$this->assertStringNotContainsString( 'Registered App', $this->connected_section( $html ) );
	}

	public function test_disconnect_keeps_a_non_dcr_client_but_kills_its_tokens(): void {
		[ $a ] = $this->connect_two();

		$this->act( 'disconnect_app', array( 'client_id' => self::CLIENT ), 'nexoforge_disconnect_app' . self::CLIENT );

		$this->assertSame( 401, $this->mcp_status( $a['access_token'] ) );
		$this->assertNotNull( ( new ClientRepository() )->find_stored( self::CLIENT ), 'non-DCR clients are kept' );
		$this->assertArrayNotHasKey( 'access_token', $this->refresh( $a['refresh_token'] ) );
	}

	public function test_disconnect_all(): void {
		[ $a, $b ] = $this->connect_two();

		$location = $this->act( 'disconnect_all_apps' );

		$this->assertStringContainsString( 'tab=connection', $location );
		$this->assertSame( 401, $this->mcp_status( $a['access_token'] ) );
		$this->assertSame( 401, $this->mcp_status( $b['access_token'] ) );
		$this->assertNull( ( new ClientRepository() )->find_stored( self::DCR ) );
		$this->assertNotNull( ( new ClientRepository() )->find_stored( self::CLIENT ) );
		$this->assertStringContainsString( 'No apps are connected yet.', $this->connected_section( $this->render() ) );
	}

	public function test_disconnect_unknown_app_reports_it_and_changes_nothing(): void {
		[ $a, $b ] = $this->connect_two();
		$this->act( 'disconnect_app', array( 'client_id' => 'nope' ), 'nexoforge_disconnect_appnope' );
		$this->assertStringContainsString( 'no longer connected', $this->render() );
		$this->assertSame( 200, $this->mcp_status( $a['access_token'] ) );
		$this->assertSame( 200, $this->mcp_status( $b['access_token'] ) );
	}

	public function test_both_actions_reject_bad_nonce_and_non_admins_without_side_effects(): void {
		[ $a, $b ] = $this->connect_two();
		$cases     = array(
			array( 'disconnect_app', array( 'client_id' => self::DCR ) ),
			array( 'disconnect_all_apps', array() ),
		);
		foreach ( $cases as [ $name, $fields ] ) {
			foreach ( array( 'bad', '' ) as $nonce ) {
				try {
					$this->act( $name, $fields, null, $nonce );
					$this->fail( $name . ' ran with nonce "' . $nonce . '"' );
				} catch ( \WPDieException $e ) {
					$this->assertNotSame( '', $e->getMessage() );
				}
			}
			if ( 'disconnect_app' === $name ) {
				try {
					$this->act( $name, $fields, 'nexoforge_disconnect_app' . self::CLIENT );
					$this->fail( 'nonce of another app accepted' );
				} catch ( \WPDieException $e ) {
					$this->assertNotSame( '', $e->getMessage() );
				}
			}
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			try {
				$this->act( $name, $fields, null, wp_create_nonce( 'nexoforge_' . $name . ( $fields['client_id'] ?? '' ) ) );
				$this->fail( $name . ' ran for an editor' );
			} catch ( \WPDieException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
			wp_set_current_user( $this->admin_id );
		}
		$this->assertSame( 200, $this->mcp_status( $a['access_token'] ) );
		$this->assertSame( 200, $this->mcp_status( $b['access_token'] ) );
		$this->assertNotNull( ( new ClientRepository() )->find_stored( self::DCR ) );
	}

	// -- Orphan tokens: the client row is gone --------------------------------------------------------

	private function drop_client_row( string $client_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::clients_table(), array( 'client_id' => $client_id ) ); // Bypasses ClientRepository on purpose.
	}

	public function test_an_access_token_whose_client_row_is_gone_is_rejected_and_revoked(): void {
		$tokens = $this->issue_tokens();
		$this->assertSame( 200, $this->mcp_status( $tokens['access_token'] ) );

		$this->drop_client_row( self::CLIENT );

		$this->assertSame( 401, $this->mcp_status( $tokens['access_token'] ) );
		$this->assertSame( array(), $this->rows( "client_id = '" . self::CLIENT . "' AND revoked = 0" ), 'the whole family is revoked' );
	}

	public function test_a_refresh_token_whose_client_row_is_gone_is_rejected_and_revoked(): void {
		$tokens = $this->issue_tokens();
		$this->drop_client_row( self::CLIENT );

		$response = $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLIENT ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_grant', $response->get_data()['error'] );
		$this->assertSame( array(), $this->rows( "client_id = '" . self::CLIENT . "' AND revoked = 0" ) );
	}

	public function test_a_code_whose_client_row_is_gone_is_rejected_and_revoked(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );
		$this->drop_client_row( self::CLIENT );

		$data = $this->exchange( $code, $pkce['verifier'] );

		$this->assertSame( 'invalid_grant', $data['error'] ?? null );
		$this->assertSame( array(), $this->rows( "client_id = '" . self::CLIENT . "' AND revoked = 0" ) );
	}

	public function test_an_unknown_client_with_no_token_is_still_invalid_client(): void {
		$response = $this->token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => 'nfr_nothing', 'client_id' => 'never-registered' ) );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'invalid_client', $response->get_data()['error'] );
	}

	public function test_disconnect_all_revokes_every_live_token_even_without_a_client_row(): void {
		[ $a, $b ] = $this->connect_two();
		$this->token( TokenStore::ACCESS, 'ghost-client', 'ghost-fam', 3600 );
		$this->token( TokenStore::REFRESH, 'ghost-client', 'ghost-fam', 3600 );
		$this->assertTrue( $this->live( 'ghost-client' ) );

		$this->act( 'disconnect_all_apps' );

		$this->assertFalse( $this->live( 'ghost-client' ), 'orphan family revoked' );
		$this->assertSame( array(), $this->rows( 'revoked = 0 AND type <> \'code\'' ), 'nothing live remains' );
		$this->assertSame( 401, $this->mcp_status( $a['access_token'] ) );
		$this->assertSame( 401, $this->mcp_status( $b['access_token'] ) );
	}

	public function test_deleting_a_client_revokes_its_tokens_in_the_same_operation(): void {
		$tokens = $this->issue_tokens();
		( new ClientRepository() )->delete( self::CLIENT );
		$this->assertSame( array(), $this->rows( "client_id = '" . self::CLIENT . "' AND revoked = 0" ) );
		$this->assertSame( 401, $this->mcp_status( $tokens['access_token'] ) );
	}

	public function test_disconnect_returns_the_disconnected_app_or_null(): void {
		$this->connect_two();
		$apps = new \NexoForge\OAuth\ConnectedApps();

		$this->assertNull( $apps->disconnect( 'not-connected' ) );
		$app = $apps->disconnect( self::DCR );

		$this->assertIsArray( $app );
		$this->assertSame( self::DCR, $app['client_id'] );
		$this->assertSame( 'Registered App', $app['name'] );
		$this->assertNull( $apps->disconnect( self::DCR ), 'already disconnected' );
	}
}
