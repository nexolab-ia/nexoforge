<?php

namespace NexoForge\OAuth;

/**
 * Serves the OAuth discovery documents (RFC 9728 protected resource, RFC 8414 authorization
 * server) on /.well-known/*.
 *
 * Matching is done on the request path in `parse_request`, so no rewrite rules are involved and
 * nothing has to be flushed. The request must still reach WordPress: with pretty permalinks the
 * standard .htaccess / nginx `try_files` does that; without them the web server answers
 * /.well-known/* itself (usually 404) and discovery needs the server fallback to index.php.
 */
final class Metadata {

	public function register(): void {
		add_action( 'parse_request', array( $this, 'maybe_serve' ), 0 );
	}

	public function maybe_serve(): void {
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		$result = $this->respond( $method, $path );
		if ( null === $result ) {
			return;
		}

		status_header( $result['status'] );
		foreach ( $result['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( 'HEAD' !== $method && '' !== $result['body'] ) {
			echo $result['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON document.
		}
		exit;
	}

	/**
	 * @return array{status:int,headers:array<string,string>,body:string}|null Null when the path is not ours.
	 */
	public function respond( string $method, string $path ): ?array {
		$path = '/' === $path ? $path : untrailingslashit( $path );

		if ( in_array( $path, Endpoints::prm_paths(), true ) ) {
			$document = $this->protected_resource();
		} elseif ( in_array( $path, Endpoints::as_paths(), true ) ) {
			$document = $this->authorization_server();
		} else {
			return null;
		}

		$headers = array(
			'Access-Control-Allow-Origin'  => '*',
			'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
			'Access-Control-Allow-Headers' => 'Content-Type, MCP-Protocol-Version',
		);

		if ( 'OPTIONS' === $method ) {
			return array( 'status' => 204, 'headers' => $headers, 'body' => '' );
		}
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			$headers['Allow'] = 'GET, HEAD, OPTIONS';
			return array( 'status' => 405, 'headers' => $headers, 'body' => '' );
		}

		$headers['Content-Type']  = 'application/json';
		$headers['Cache-Control'] = 'public, max-age=300';
		return array( 'status' => 200, 'headers' => $headers, 'body' => (string) wp_json_encode( $document, JSON_UNESCAPED_SLASHES ) );
	}

	/** @return array<string,mixed> */
	public function protected_resource(): array {
		return array(
			'resource'                 => Endpoints::resource(),
			'authorization_servers'    => array( Endpoints::issuer() ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => Endpoints::scopes(),
			'resource_name'            => 'NexoForge – ' . get_bloginfo( 'name' ),
		);
	}

	/** @return array<string,mixed> */
	public function authorization_server(): array {
		return array(
			'issuer'                                => Endpoints::issuer(),
			'authorization_endpoint'                => Endpoints::authorization_endpoint(),
			'token_endpoint'                        => Endpoints::token_endpoint(),
			'registration_endpoint'                 => Endpoints::registration_endpoint(),
			'revocation_endpoint'                   => Endpoints::revocation_endpoint(),
			'scopes_supported'                      => Endpoints::scopes(),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none' ),
			'client_id_metadata_document_supported' => true,
			'authorization_response_iss_parameter_supported' => true,
		);
	}
}
