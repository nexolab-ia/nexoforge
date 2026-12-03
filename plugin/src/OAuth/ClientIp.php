<?php

namespace NexoForge\OAuth;

/**
 * The address abuse limits are keyed on.
 *
 * It is `REMOTE_ADDR`, except when the request comes from one of Cloudflare's edge servers: those
 * are the only proxies whose `CF-Connecting-IP` header is trusted (only Cloudflare can set it, and
 * only from those ranges; anybody else could send it themselves). `X-Forwarded-For`, `X-Real-IP`
 * and friends are NEVER read: a client can write whatever it likes in them.
 *
 * Filters:
 *  - `nexoforge_trusted_proxy_ranges` (list of CIDR strings, default CLOUDFLARE_RANGES): addresses
 *    whose `CF-Connecting-IP` is believed. Return an empty list to trust nobody, add your own
 *    reverse proxy that sets that header, or refresh the list.
 *  - `nexoforge_oauth_client_ip` ($ip, $remote_addr): the final word, e.g. to read another header
 *    your host guarantees. A value that is not an IP address is ignored.
 */
final class ClientIp {

	public const RANGES_FILTER = 'nexoforge_trusted_proxy_ranges';
	public const IP_FILTER     = 'nexoforge_oauth_client_ip';

	/**
	 * Cloudflare's published edge ranges, https://www.cloudflare.com/ips-v4 and /ips-v6, copied on
	 * 2026-12-03. They change rarely; refresh this list from those two pages (or use the filter) when
	 * Cloudflare announces a change.
	 */
	public const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	public static function resolve(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$ip     = false !== filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : 'unknown';

		$header = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && is_string( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( $_SERVER['HTTP_CF_CONNECTING_IP'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( 'unknown' !== $ip && '' !== $header && false !== filter_var( $header, FILTER_VALIDATE_IP ) ) {
			$ranges = apply_filters( self::RANGES_FILTER, self::CLOUDFLARE_RANGES );
			if ( is_array( $ranges ) && self::in_any_range( $ip, array_filter( $ranges, 'is_string' ) ) ) {
				$ip = $header;
			}
		}

		$filtered = apply_filters( self::IP_FILTER, $ip, $remote );
		return is_string( $filtered ) && false !== filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : $ip;
	}

	/** @param array<int,string> $cidrs */
	public static function in_any_range( string $ip, array $cidrs ): bool {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bin ) {
			return false;
		}
		foreach ( $cidrs as $cidr ) {
			$parts = explode( '/', $cidr, 2 );
			$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $net || strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			$bits = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
			if ( $bits > strlen( $net ) * 8 ) {
				continue;
			}
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;
			if ( substr( $bin, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
				continue;
			}
			$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
			if ( 0 === $rest || ( ord( $bin[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}
		return false;
	}
}
