<?php

namespace NexoForge\OAuth;

use NexoForge\Mcp\Server;

/**
 * Single owner of every OAuth/discovery URL NexoForge advertises (RFC 9728, RFC 8414).
 *
 * T11b/T11c implement the endpoints below at exactly these URLs; nothing else may build them.
 *
 *  - authorize:  browser page, `home_url('/?nexoforge_oauth=authorize')` (query var `nexoforge_oauth`,
 *                handled on `template_redirect`; must send the user through wp-login).
 *  - token / register / revoke: REST routes `nexoforge/oauth/token|register|revoke`.
 *
 * The authorize page uses a query var (no rewrite rule) so it works with any permalink setting
 * and never needs a rewrite flush.
 */
final class Endpoints {

	public const QUERY_VAR = 'nexoforge_oauth';
	public const SCOPE     = 'nexoforge';
	public const SCOPE_OFFLINE = 'offline_access';

	public const WELL_KNOWN_PRM = '/.well-known/oauth-protected-resource';
	public const WELL_KNOWN_AS  = '/.well-known/oauth-authorization-server';

	/** The protected resource: the exact MCP endpoint URL. */
	public static function resource(): string {
		return rest_url( Server::NAMESPACE . '/' . Server::ROUTE );
	}

	/** Issuer identifier: the site home URL, no trailing slash, no query. */
	public static function issuer(): string {
		return untrailingslashit( home_url() );
	}

	/**
	 * Protected Resource Metadata URL, path-inserted form. Falls back to the root form when the
	 * MCP URL has no usable path (sites without pretty permalinks: `/?rest_route=/nexoforge/mcp`).
	 */
	public static function prm_url(): string {
		$path = (string) wp_parse_url( self::resource(), PHP_URL_PATH );
		if ( str_contains( self::resource(), '?' ) || '' === trim( $path, '/' ) ) {
			return self::origin( self::resource() ) . self::WELL_KNOWN_PRM;
		}
		return self::origin( self::resource() ) . self::WELL_KNOWN_PRM . '/' . ltrim( untrailingslashit( $path ), '/' );
	}

	public static function authorization_endpoint(): string {
		return add_query_arg( self::QUERY_VAR, 'authorize', home_url( '/' ) );
	}

	public static function token_endpoint(): string {
		return rest_url( Server::NAMESPACE . '/oauth/token' );
	}

	public static function registration_endpoint(): string {
		return rest_url( Server::NAMESPACE . '/oauth/register' );
	}

	public static function revocation_endpoint(): string {
		return rest_url( Server::NAMESPACE . '/oauth/revoke' );
	}

	/** @return list<string> */
	public static function scopes(): array {
		return array( self::SCOPE, self::SCOPE_OFFLINE );
	}

	/**
	 * Well-known paths (host-root relative, no trailing slash) that serve the PRM document.
	 *
	 * @return list<string>
	 */
	public static function prm_paths(): array {
		return array_values( array_unique( array(
			self::WELL_KNOWN_PRM,
			(string) wp_parse_url( self::prm_url(), PHP_URL_PATH ),
		) ) );
	}

	/**
	 * Well-known paths that serve the authorization server metadata: root form always, plus the
	 * path-inserted form when the issuer has a path (WordPress in a subdirectory).
	 *
	 * @return list<string>
	 */
	public static function as_paths(): array {
		$paths  = array( self::WELL_KNOWN_AS );
		$issuer = (string) wp_parse_url( self::issuer(), PHP_URL_PATH );
		if ( '' !== trim( $issuer, '/' ) ) {
			$paths[] = self::WELL_KNOWN_AS . '/' . trim( $issuer, '/' );
		}
		return $paths;
	}

	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . $port;
	}
}
