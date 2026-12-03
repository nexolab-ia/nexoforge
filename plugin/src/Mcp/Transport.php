<?php

namespace NexoForge\Mcp;

use WP\MCP\Transport\HttpTransport;

/**
 * The adapter's HTTP transport, but returning the permission callback's WP_Error as is.
 *
 * HttpTransport (0.7.2) turns any WP_Error into `false`, which WordPress then reports as
 * 401 for every anonymous request. We need a real 403 when AI access is switched off.
 */
final class Transport extends HttpTransport {

	/**
	 * @param \WP_REST_Request<array<string, mixed>> $request The request.
	 * @return bool|\WP_Error
	 */
	public function check_permission( \WP_REST_Request $request ) {
		$callback = $this->request_handler->get_transport_context()->transport_permission_callback;
		if ( null === $callback ) {
			return false;
		}

		try {
			$result = call_user_func( $callback, $request );
		} catch ( \Throwable $e ) {
			return false;
		}

		return is_wp_error( $result ) ? $result : (bool) $result;
	}
}
