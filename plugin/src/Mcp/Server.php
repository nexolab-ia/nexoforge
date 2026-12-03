<?php

namespace NexoForge\Mcp;

use NexoForge\OAuth\Endpoints;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler;

/**
 * Registers the NexoForge ability category, abilities and the dedicated MCP server
 * (endpoint /wp-json/nexoforge/mcp).
 */
final class Server {

	public const ID        = 'nexoforge';
	public const NAMESPACE = 'nexoforge';
	public const ROUTE     = 'mcp';
	public const CATEGORY  = 'nexoforge';
	private const PREFIX   = 'nexoforge/';

	/**
	 * Sent to MCP clients in the initialize result (the adapter returns the server description
	 * as `instructions`). Deliberately English and untranslated: it is for the AI, not for people.
	 */
	public const INSTRUCTIONS = 'NexoForge builds and manages Divi 5 pages. Before creating or changing any content, call nexoforge-get-skill (no arguments) and read the "workflow" and "tree-format" topics: they explain how to build valid, on-brand pages with these tools. Write page copy in the site\'s language.';

	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( new SiteInfoAbility(), 'register' ) );
		add_action( 'mcp_adapter_init', array( $this, 'create_server' ) );
		add_filter( 'rest_request_after_callbacks', array( $this, 'add_challenge' ), 10, 3 );

		// instance() is idempotent: if the canonical MCP Adapter plugin (or another bundled
		// copy) already created it, we reuse that instance and only add our server to it.
		if ( class_exists( McpAdapter::class ) ) {
			McpAdapter::instance();
			$this->silence_bundled_notice();
		}
	}

	/**
	 * The adapter logs a "loaded as a bundled dependency" deprecation when it initialises
	 * without its canonical plugin. We bundle it on purpose (Requires Plugins is not
	 * supported yet), so keep that one notice out of end-user logs. Only the adapter's
	 * init window is covered, and the adapter's own WP_MCP_VERSION constant is left alone.
	 */
	private function silence_bundled_notice(): void {
		if ( defined( 'WP_MCP_VERSION' ) ) {
			return;
		}
		foreach ( array( 'rest_api_init' => 15, 'init' => 20 ) as $hook => $priority ) {
			add_action( $hook, array( $this, 'mute_deprecations' ), $priority - 1 );
			add_action( $hook, array( $this, 'unmute_deprecations' ), $priority + 1 );
		}
	}

	public function mute_deprecations(): void {
		add_filter( 'deprecated_function_trigger_error', '__return_false' );
	}

	public function unmute_deprecations(): void {
		remove_filter( 'deprecated_function_trigger_error', '__return_false' );
	}

	/**
	 * RFC 9728 / MCP authorization: every 401 from the MCP endpoint points clients at the
	 * protected resource metadata. 403 responses are left untouched.
	 *
	 * @param mixed                      $result  Response (or WP_Error).
	 * @param mixed                      $handler Matched route handler.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return mixed
	 */
	public function add_challenge( $result, $handler, $request ) {
		if ( '/' . self::NAMESPACE . '/' . self::ROUTE !== $request->get_route() ) {
			return $result;
		}
		if ( is_wp_error( $result ) ) {
			$result = rest_convert_error_to_response( $result );
		}
		if ( ! $result instanceof \WP_REST_Response || 401 !== $result->get_status() ) {
			return $result;
		}

		$challenge = 'Bearer resource_metadata="' . Endpoints::prm_url() . '"';
		if ( ( new Authenticator() )->has_credential( $request ) ) {
			$challenge .= ', error="invalid_token"';
		}
		$result->header( 'WWW-Authenticate', $challenge );
		return $result;
	}

	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'NexoForge', 'nexoforge' ),
				'description' => __( 'Abilities that let an AI assistant work on your Divi 5 site.', 'nexoforge' ),
			)
		);
	}

	public function create_server( McpAdapter $adapter ): void {
		$result = $adapter->create_server(
			self::ID,
			self::NAMESPACE,
			self::ROUTE,
			'NexoForge',
			self::INSTRUCTIONS,
			NEXOFORGE_VERSION,
			array( Transport::class ),
			ErrorLogMcpErrorHandler::class,
			NullMcpObservabilityHandler::class,
			$this->tool_names(),
			array(),
			array(),
			array( new Authenticator(), 'authenticate' )
		);

		if ( is_wp_error( $result ) ) {
			error_log( 'NexoForge MCP server was not created: ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Every registered ability named nexoforge/*, so later tasks only have to register abilities.
	 *
	 * @return list<string>
	 */
	private function tool_names(): array {
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), self::PREFIX ) ) {
				$names[] = $ability->get_name();
			}
		}
		return $names;
	}
}
