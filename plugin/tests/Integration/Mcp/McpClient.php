<?php

namespace NexoForge\Tests\Integration\Mcp;

use NexoForge\Access\AiUser;
use NexoForge\Access\Role;
use NexoForge\Mcp\ConnectorKey;
use WP_REST_Request;

/**
 * Drives the /nexoforge/mcp endpoint from a WP_UnitTestCase.
 */
trait McpClient {

	private int $ai_id = 0;

	protected function set_up_mcp(): void {
		// The bundled adapter logs a one-off "bundled dependency" deprecation the first time it
		// initialises; the test harness turns that into a failure, so mark the adapter as loaded.
		if ( ! defined( 'WP_MCP_VERSION' ) ) {
			define( 'WP_MCP_VERSION', \WP\MCP\Core\McpAdapter::VERSION );
		}
		( new Role() )->ensure();
		delete_option( AiUser::ACCESS_OPTION );
		delete_option( AiUser::DRAFT_OPTION );
		delete_option( \NexoForge\Access\WriteMode::OPTION );
		( new ConnectorKey() )->revoke();
		$this->ai_id = ( new AiUser() )->create_ai_user();

		// The adapter initialises once per process; let every test build its own server and routes.
		foreach ( array( 'initialized' => false, 'servers' => null ) as $prop => $value ) {
			$ref = new \ReflectionProperty( \WP\MCP\Core\McpAdapter::class, $prop );
			$ref->setAccessible( true );
			if ( 'servers' === $prop ) {
				$ref->setValue( \WP\MCP\Core\McpAdapter::instance(), array() );
			} else {
				$ref->setValue( null, $value );
			}
		}
	}

	/**
	 * @param array<string,string> $headers
	 * @param array<string,string> $query
	 */
	private function rpc( string $method, array $params = array(), array $headers = array(), array $query = array(), int $id = 1, string $route = '/nexoforge/mcp' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_query_params( $query );
		$request->set_body( (string) wp_json_encode( array_filter( array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => $method,
			'params'  => $params ? $params : null,
		), static fn( $v ) => null !== $v ) ) );
		return rest_get_server()->dispatch( $request );
	}

	/** @return array<string,mixed> JSON-RPC payload as a plain array. */
	private function payload( \WP_REST_Response $response ): array {
		return json_decode( (string) wp_json_encode( $response->get_data() ), true );
	}

	private function initialize( array $headers = array(), array $query = array() ): \WP_REST_Response {
		return $this->rpc(
			'initialize',
			array(
				'protocolVersion' => '2025-11-25',
				'capabilities'    => new \stdClass(),
				'clientInfo'      => array( 'name' => 'phpunit', 'version' => '1' ),
			),
			$headers,
			$query
		);
	}

	private function bearer( string $key ): array {
		return array( 'Authorization' => 'Bearer ' . $key );
	}

	/**
	 * initialize + tools/call with a fresh connector key.
	 *
	 * @param array<string,mixed> $arguments
	 * @return array<string,mixed> JSON-RPC payload.
	 */
	private function call_tool( string $tool, array $arguments = array() ): array {
		$headers = $this->bearer( ( new ConnectorKey() )->generate() );
		$init    = $this->initialize( $headers );
		$this->assertSame( 200, $init->get_status() );
		$headers['Mcp-Session-Id'] = $init->get_headers()['Mcp-Session-Id'] ?? '';
		return $this->payload( $this->rpc( 'tools/call', array( 'name' => $tool, 'arguments' => $arguments ? $arguments : new \stdClass() ), $headers, array(), 3 ) );
	}

	/**
	 * Calls a tool that must succeed and returns its structured result.
	 *
	 * @param array<string,mixed> $arguments
	 * @return array<string,mixed>
	 */
	private function tool_ok( string $tool, array $arguments = array() ): array {
		$call = $this->call_tool( $tool, $arguments );
		$this->assertArrayNotHasKey( 'error', $call, (string) wp_json_encode( $call ) );
		$this->assertNotTrue( $call['result']['isError'] ?? false, (string) wp_json_encode( $call ) );
		return $call['result']['structuredContent'] ?? json_decode( $call['result']['content'][0]['text'], true );
	}

	/**
	 * Calls a tool that must fail with a tool error and returns the error text.
	 *
	 * @param array<string,mixed> $arguments
	 */
	private function tool_failure( string $tool, array $arguments = array() ): string {
		$call = $this->call_tool( $tool, $arguments );
		$this->assertTrue( $call['result']['isError'] ?? false, (string) wp_json_encode( $call ) );
		return (string) $call['result']['content'][0]['text'];
	}
}
