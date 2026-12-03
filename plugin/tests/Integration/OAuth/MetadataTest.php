<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\Endpoints;
use NexoForge\OAuth\Metadata;
use WP_UnitTestCase;

final class MetadataTest extends WP_UnitTestCase {

	private function get( string $path, string $method = 'GET' ): array {
		$result = ( new Metadata() )->respond( $method, $path );
		$this->assertNotNull( $result, "no metadata at $path" );
		return $result;
	}

	private function json( string $path ): array {
		$result = $this->get( $path );
		$this->assertSame( 200, $result['status'] );
		return json_decode( $result['body'], true );
	}

	public function test_prm_is_served_at_path_inserted_and_root_forms_with_identical_documents(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$mcp  = rest_url( 'nexoforge/mcp' );
		$path = wp_parse_url( $mcp, PHP_URL_PATH );
		$this->assertSame( '/wp-json/nexoforge/mcp', $path );

		$inserted = $this->json( '/.well-known/oauth-protected-resource' . $path );
		$root     = $this->json( '/.well-known/oauth-protected-resource' );

		$this->assertSame( $inserted, $root );
		$this->assertSame( $mcp, $inserted['resource'] );
		$this->assertSame( array( untrailingslashit( home_url() ) ), $inserted['authorization_servers'] );
		$this->assertSame( array( 'header' ), $inserted['bearer_methods_supported'] );
		$this->assertSame( array( 'nexoforge', 'offline_access' ), $inserted['scopes_supported'] );
		$this->assertSame( 'NexoForge – ' . get_bloginfo( 'name' ), $inserted['resource_name'] );
		$this->assertSame(
			array( 'authorization_servers', 'bearer_methods_supported', 'resource', 'resource_name', 'scopes_supported' ),
			array_values( ( static function ( array $a ) { ksort( $a ); return array_keys( $a ); } )( $inserted ) )
		);
		$this->assertSame( home_url( '/.well-known/oauth-protected-resource/wp-json/nexoforge/mcp' ), Endpoints::prm_url() );
	}

	public function test_prm_trailing_slash_is_tolerated(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->assertSame( 200, $this->get( '/.well-known/oauth-protected-resource/wp-json/nexoforge/mcp/' )['status'] );
	}

	public function test_response_headers_are_json_cacheable_and_cors_open(): void {
		$this->set_permalink_structure( '/%postname%/' );
		foreach ( array( '/.well-known/oauth-protected-resource', '/.well-known/oauth-authorization-server' ) as $path ) {
			$headers = $this->get( $path )['headers'];
			$this->assertSame( 'application/json', $headers['Content-Type'] );
			$this->assertSame( 'public, max-age=300', $headers['Cache-Control'] );
			$this->assertSame( '*', $headers['Access-Control-Allow-Origin'] );
		}
	}

	public function test_head_options_and_other_methods(): void {
		$head = $this->get( '/.well-known/oauth-authorization-server', 'HEAD' );
		$this->assertSame( 200, $head['status'] );

		$options = $this->get( '/.well-known/oauth-authorization-server', 'OPTIONS' );
		$this->assertSame( 204, $options['status'] );
		$this->assertSame( '*', $options['headers']['Access-Control-Allow-Origin'] );
		$this->assertSame( '', $options['body'] );

		$post = $this->get( '/.well-known/oauth-authorization-server', 'POST' );
		$this->assertSame( 405, $post['status'] );
		$this->assertSame( 'GET, HEAD, OPTIONS', $post['headers']['Allow'] );
	}

	public function test_authorization_server_metadata_is_exact(): void {
		$doc    = $this->json( '/.well-known/oauth-authorization-server' );
		$issuer = untrailingslashit( home_url() );

		$this->assertSame( $issuer, $doc['issuer'] );
		$this->assertSame( home_url( '/?nexoforge_oauth=authorize' ), $doc['authorization_endpoint'] );
		$this->assertSame( rest_url( 'nexoforge/oauth/token' ), $doc['token_endpoint'] );
		$this->assertSame( rest_url( 'nexoforge/oauth/register' ), $doc['registration_endpoint'] );
		$this->assertSame( rest_url( 'nexoforge/oauth/revoke' ), $doc['revocation_endpoint'] );
		$this->assertSame( array( 'code' ), $doc['response_types_supported'] );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $doc['grant_types_supported'] );
		$this->assertSame( array( 'S256' ), $doc['code_challenge_methods_supported'] );
		$this->assertSame( array( 'none' ), $doc['token_endpoint_auth_methods_supported'] );
		$this->assertTrue( $doc['client_id_metadata_document_supported'] );
		$this->assertSame( array( 'nexoforge', 'offline_access' ), $doc['scopes_supported'] );
		$this->assertTrue( $doc['authorization_response_iss_parameter_supported'] );
		$this->assertCount( 12, $doc );
	}

	public function test_unrelated_paths_are_not_ours(): void {
		foreach ( array( '/', '/.well-known/security.txt', '/.well-known/oauth-protected-resource/other', '/.well-known/openid-configuration', '/.well-known/oauth-authorization-server/x' ) as $path ) {
			$this->assertNull( ( new Metadata() )->respond( 'GET', $path ), $path );
		}
	}

	public function test_without_pretty_permalinks_prm_falls_back_to_root_form(): void {
		$this->set_permalink_structure( '' );
		$this->assertSame( home_url( '/index.php' ) . '?rest_route=/nexoforge/mcp', rest_url( 'nexoforge/mcp' ) );
		$this->assertSame( untrailingslashit( home_url() ) . '/.well-known/oauth-protected-resource', Endpoints::prm_url() );
		$this->assertSame( rest_url( 'nexoforge/mcp' ), $this->json( '/.well-known/oauth-protected-resource' )['resource'] );
	}

	public function test_hook_is_registered_and_no_rewrite_rules_are_needed(): void {
		$this->assertNotEmpty( array_filter( $GLOBALS['wp_filter']['parse_request']->callbacks[0] ?? array(), static fn( $cb ) => is_array( $cb['function'] ) && $cb['function'][0] instanceof Metadata ) );
	}
}
