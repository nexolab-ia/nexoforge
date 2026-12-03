<?php

namespace NexoForge\Mcp;

use NexoForge\Access\AiUser;

/**
 * Transport-level authentication for the NexoForge MCP endpoint.
 *
 * The connector key is the only credential. Cookies and whoever is logged in are
 * ignored: a valid key makes the request run as the AI user, nothing else does.
 */
final class Authenticator {

	/** '1' lets the key arrive as `?key=` (off by default: URLs end up in logs). */
	public const QUERY_KEY_OPTION = 'nexoforge_allow_query_key';

	/**
	 * @return true|\WP_Error
	 */
	public function authenticate( \WP_REST_Request $request ) {
		$key = $this->extract_key( $request );

		if ( '' === $key && $this->has_disabled_query_key( $request ) ) {
			return new \WP_Error(
				'nexoforge_query_key_disabled',
				__( 'Keys in the URL are disabled on this site. Send the key in the Authorization header, or ask the site administrator to allow the key in the URL.', 'nexoforge' ),
				array( 'status' => 401 )
			);
		}

		if ( '' === $key || ! ( new ConnectorKey() )->verify( $key ) ) {
			return new \WP_Error(
				'nexoforge_invalid_key',
				__( 'Missing or invalid connector key.', 'nexoforge' ),
				array( 'status' => 401 )
			);
		}

		$ai_user = new AiUser();
		$ai_id   = $ai_user->get_ai_user_id();
		// Fails closed, like the capability filter: only an exact '1' enables access.
		$enabled = '1' === (string) get_option( AiUser::ACCESS_OPTION, '1' );

		if ( ! $enabled || $ai_id <= 0 || ! get_userdata( $ai_id ) ) {
			return new \WP_Error(
				'nexoforge_ai_access_disabled',
				__( 'AI access is disabled on this site.', 'nexoforge' ),
				array( 'status' => 403 )
			);
		}

		// Abilities run later in this same request and read the current user.
		wp_set_current_user( $ai_id );

		return true;
	}

	/**
	 * Reads the key from the Authorization Bearer header, X-NexoForge-Key, or (only when the site
	 * administrator enabled `nexoforge_allow_query_key`) the `key` query parameter.
	 *
	 * The query parameter exists for AI apps that only accept a URL. Tradeoff: URLs end up in
	 * browser history, proxy and server access logs, so it is off by default and headers are
	 * preferred wherever the client supports them.
	 */
	/** True when the request carries any credential (valid or not). */
	public function has_credential( \WP_REST_Request $request ): bool {
		return '' !== $this->extract_key( $request ) || $this->has_disabled_query_key( $request );
	}

	private function extract_key( \WP_REST_Request $request ): string {
		$auth = (string) $request->get_header( 'authorization' );
		if ( preg_match( '/^Bearer\s+(\S+)$/i', trim( $auth ), $matches ) ) {
			return $matches[1];
		}

		$header = trim( (string) $request->get_header( 'x_nexoforge_key' ) );
		if ( '' !== $header ) {
			return $header;
		}

		return '1' === (string) get_option( self::QUERY_KEY_OPTION, '0' ) ? $this->query_key( $request ) : '';
	}

	private function query_key( \WP_REST_Request $request ): string {
		$query = $request->get_query_params();
		return isset( $query['key'] ) && is_string( $query['key'] ) ? trim( $query['key'] ) : '';
	}

	private function has_disabled_query_key( \WP_REST_Request $request ): bool {
		return '' !== $this->query_key( $request );
	}
}
