<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\Access\AiUser;
use NexoForge\Mcp\ConnectorKey;
use NexoForge\OAuth\Endpoints;
use NexoForge\OAuth\Schema;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

final class McpOAuthTest extends WP_UnitTestCase {

	use McpClient;
	use OAuthFlow;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
		$this->set_up_oauth();
	}

	public function tear_down(): void {
		$this->tear_down_oauth();
		parent::tear_down();
	}

	private function challenge_header( \WP_REST_Response $response ): string {
		return (string) ( $response->get_headers()['WWW-Authenticate'] ?? '' );
	}

	public function test_access_token_authenticates_as_the_ai_user(): void {
		$tokens = $this->issue_tokens();
		wp_set_current_user( 0 );

		$init = $this->initialize( $this->bearer( $tokens['access_token'] ) );
		$this->assertSame( 200, $init->get_status() );
		$this->assertSame( $this->ai_id, get_current_user_id() );

		$headers = $this->bearer( $tokens['access_token'] ) + array( 'Mcp-Session-Id' => $init->get_headers()['Mcp-Session-Id'] ?? '' );
		$call    = $this->payload( $this->rpc( 'tools/call', array( 'name' => 'nexoforge-get-site-info', 'arguments' => new \stdClass() ), $headers, array(), 3 ) );
		$info    = $call['result']['structuredContent'] ?? json_decode( $call['result']['content'][0]['text'], true );
		$this->assertSame( 'nexoforge-ai', $info['current_user_login'], 'never the approving admin' );
		$this->assertFalse( user_can( get_current_user_id(), 'manage_options' ) );
	}

	public function test_connector_key_keeps_working_unchanged(): void {
		$key = ( new ConnectorKey() )->generate();
		wp_set_current_user( 0 );
		$this->assertSame( 200, $this->initialize( $this->bearer( $key ) )->get_status() );
		$this->assertSame( $this->ai_id, get_current_user_id() );
		$this->assertSame( 200, $this->initialize( array( 'X-NexoForge-Key' => $key ) )->get_status() );
		// An OAuth token is not accepted through the key-only channels.
		wp_set_current_user( $this->admin_id );
		$tokens = $this->issue_tokens();
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->initialize( array( 'X-NexoForge-Key' => $tokens['access_token'] ) )->get_status() );
		$this->assertSame( 401, $this->initialize( array(), array( 'key' => $tokens['access_token'] ) )->get_status() );
	}

	public function test_invalid_unknown_expired_revoked_tokens_get_401_with_invalid_token_challenge(): void {
		global $wpdb;
		$tokens   = $this->issue_tokens();
		$expected = 'Bearer resource_metadata="' . Endpoints::prm_url() . '", error="invalid_token"';

		$cases = array( 'unknown' => 'garbage.token' );

		$expired = $this->issue_tokens();
		$wpdb->update( Schema::tokens_table(), array( 'expires_at' => time() - 1 ), array( 'token_hash' => hash( 'sha256', $expired['access_token'] ) ) );
		$cases['expired'] = $expired['access_token'];

		$revoked = $this->issue_tokens();
		$wpdb->update( Schema::tokens_table(), array( 'revoked' => 1 ), array( 'token_hash' => hash( 'sha256', $revoked['access_token'] ) ) );
		$cases['revoked'] = $revoked['access_token'];

		$cases['refresh token'] = $tokens['refresh_token'];
		$cases['truncated']     = substr( $tokens['access_token'], 0, -1 );

		foreach ( $cases as $label => $bearer ) {
			wp_set_current_user( 0 );
			$response = $this->initialize( $this->bearer( $bearer ) );
			$this->assertSame( 401, $response->get_status(), $label );
			$this->assertSame( $expected, $this->challenge_header( $response ), $label );
			$this->assertSame( 0, get_current_user_id(), $label );
		}
	}

	public function test_authorization_code_is_not_a_bearer_credential(): void {
		$pkce = $this->pkce();
		$code = $this->get_code( $pkce['challenge'] );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->initialize( $this->bearer( $code ) )->get_status() );
	}

	public function test_token_for_another_resource_is_rejected(): void {
		global $wpdb;
		$tokens = $this->issue_tokens();
		$wpdb->update( Schema::tokens_table(), array( 'resource' => 'https://other.example/mcp' ), array( 'token_hash' => hash( 'sha256', $tokens['access_token'] ) ) );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );
	}

	public function test_revoked_family_stops_working_immediately(): void {
		$tokens = $this->issue_tokens();
		$this->assertSame( 200, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );
		$this->token_request( array( 'token' => $tokens['refresh_token'] ), false, '/nexoforge/oauth/revoke' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );
	}

	public function test_ai_access_off_is_403_with_an_oauth_token(): void {
		$tokens = $this->issue_tokens();
		foreach ( array( '0', '', 'yes' ) as $value ) {
			update_option( AiUser::ACCESS_OPTION, $value );
			wp_set_current_user( 0 );
			$response = $this->initialize( $this->bearer( $tokens['access_token'] ) );
			$this->assertSame( 403, $response->get_status(), 'value "' . $value . '"' );
			$this->assertSame( '', $this->challenge_header( $response ) );
			$this->assertSame( 0, get_current_user_id() );
		}
		update_option( AiUser::ACCESS_OPTION, '1' );
		$this->assertSame( 200, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );
	}

	public function test_deleted_ai_user_is_403_with_an_oauth_token(): void {
		$tokens = $this->issue_tokens();
		( new AiUser() )->delete_ai_user( $this->admin_id );
		wp_set_current_user( 0 );
		$this->assertSame( 403, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );
	}

	/** @group divi */
	public function test_draft_only_applies_to_oauth_tokens(): void {
		$tokens  = $this->issue_tokens();
		$headers = $this->bearer( $tokens['access_token'] );
		$headers['Mcp-Session-Id'] = $this->initialize( $headers )->get_headers()['Mcp-Session-Id'] ?? '';
		$tree = array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array( array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => '<p>Hi</p>' ) ) ) ) ) ) ) ) ) ) ) );
		$create = fn( string $status ) => $this->payload( $this->rpc( 'tools/call', array( 'name' => 'nexoforge-create-content', 'arguments' => array( 'type' => 'page', 'title' => 'OAuth page', 'status' => $status, 'tree' => $tree ) ), $headers, array(), 4 ) );

		update_option( AiUser::DRAFT_OPTION, '1' );
		$blocked = $create( 'publish' );
		$this->assertTrue( $blocked['result']['isError'] ?? false, (string) wp_json_encode( $blocked ) );
		$this->assertStringContainsString( 'only save drafts', $blocked['result']['content'][0]['text'] );

		$draft = $create( 'draft' );
		$this->assertNotTrue( $draft['result']['isError'] ?? false, (string) wp_json_encode( $draft ) );

		update_option( AiUser::DRAFT_OPTION, '0' );
		$published = $create( 'publish' );
		$this->assertNotTrue( $published['result']['isError'] ?? false, (string) wp_json_encode( $published ) );
	}

	public function test_token_of_a_demoted_admin_is_rejected_and_its_family_revoked(): void {
		$tokens = $this->issue_tokens();
		wp_set_current_user( 0 );
		$this->assertSame( 200, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );

		( new \WP_User( $this->admin_id ) )->set_role( 'subscriber' );
		wp_set_current_user( 0 );
		$response = $this->initialize( $this->bearer( $tokens['access_token'] ) );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'Bearer resource_metadata="' . Endpoints::prm_url() . '", error="invalid_token"', $this->challenge_header( $response ) );
		$this->assertSame( 0, get_current_user_id() );
		foreach ( $this->rows( "type<>'code'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'], $row['type'] );
		}
		// Even if the admin gets the role back, the revoked family stays dead.
		( new \WP_User( $this->admin_id ) )->set_role( 'administrator' );
		$this->assertSame( 401, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );
	}

	public function test_token_of_a_deleted_user_is_rejected(): void {
		$other  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $other );
		$tokens = $this->issue_tokens();
		wp_delete_user( $other );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );
		foreach ( $this->rows( "type='access'" ) as $row ) {
			$this->assertSame( '1', $row['revoked'] );
		}
	}

	public function test_401_message_names_the_credential_type_that_was_presented(): void {
		$message = fn( \WP_REST_Response $r ): string => (string) ( $r->get_data()['message'] ?? '' );

		$bearer = $this->initialize( $this->bearer( 'garbage.token' ) );
		$this->assertSame( 401, $bearer->get_status() );
		$this->assertStringNotContainsStringIgnoringCase( 'connector key', $message( $bearer ), 'a bearer may be an OAuth token' );
		$this->assertNotSame( '', $message( $bearer ) );

		$header = $this->initialize( array( 'X-NexoForge-Key' => 'garbage' ) );
		$this->assertSame( 401, $header->get_status() );
		$this->assertStringContainsStringIgnoringCase( 'connector key', $message( $header ) );
	}

	public function test_oauth_token_is_only_accepted_in_the_authorization_header(): void {
		$tokens = $this->issue_tokens();
		wp_set_current_user( 0 );
		update_option( \NexoForge\Mcp\Authenticator::QUERY_KEY_OPTION, '1' );
		$this->assertSame( 401, $this->initialize( array(), array( 'key' => $tokens['access_token'] ) )->get_status() );
		$this->assertSame( 401, $this->initialize( array( 'X-NexoForge-Key' => $tokens['access_token'] ) )->get_status() );
		$this->assertSame( 200, $this->initialize( $this->bearer( $tokens['access_token'] ) )->get_status() );
	}
}
