<?php

namespace NexoForge\OAuth;

/** Redirect URI matching: exact, except loopback `http` URIs, which ignore the port (RFC 8252 §7.3). */
final class RedirectUri {

	private const LOOPBACK = array( 'localhost', '127.0.0.1', '[::1]' );

	/** @param list<string> $registered */
	public static function matches( string $requested, array $registered ): bool {
		if ( '' === $requested ) {
			return false;
		}
		foreach ( $registered as $uri ) {
			if ( $uri === $requested ) {
				return true;
			}
		}

		$wanted = self::loopback_parts( $requested );
		if ( null === $wanted ) {
			return false;
		}
		foreach ( $registered as $uri ) {
			if ( self::loopback_parts( $uri ) === $wanted ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Scheme/host/path/query of a loopback http URI, without the port; null for anything else.
	 *
	 * @return array{string,string,string,string}|null
	 */
	private static function loopback_parts( string $uri ): ?array {
		if ( ! preg_match( '#^http://(localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?(/[^?\#]*)?(?:\?([^\#]*))?$#', $uri, $m ) ) {
			return null;
		}
		return array( 'http', $m[1], $m[2] ?? '/', $m[3] ?? '' );
	}
}
