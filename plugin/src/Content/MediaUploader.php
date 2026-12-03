<?php

namespace NexoForge\Content;

use WP_Error;

/**
 * Downloads an image from a public http(s) URL into the media library, or reuses the existing
 * attachment when the URL is one of this site's own media files (a supported image). Any other
 * URL recognised as this site (same host as home_url(), site_url() or the uploads URL) is refused
 * instead of requested; other spellings of this site (an IP literal, a host alias) are not
 * recognised and fall through to the download, where wp_safe_remote_get() blocks private addresses.
 *
 * Uses wp_safe_remote_get (through download_url), which refuses private, loopback and
 * otherwise unsafe addresses (SSRF protection).
 */
final class MediaUploader {

	public const MAX_BYTES = 10485760;

	private const EXTENSIONS = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
		'image/avif' => 'avif',
	);

	/**
	 * @return array{id:int,url:string}|array{id:int,url:string,reused:true}|WP_Error
	 */
	public function upload( string $url, string $title = '', string $alt = '' ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'nexoforge_forbidden', __( 'You are not allowed to upload files.', 'nexoforge' ) );
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new WP_Error( 'nexoforge_bad_url', __( 'Only http and https URLs are allowed.', 'nexoforge' ) );
		}

		if ( self::is_same_site( $url ) ) {
			$id = $this->find_attachment( $url );
			if ( $id && isset( self::EXTENSIONS[ (string) get_post_mime_type( $id ) ] ) && current_user_can( 'read_post', $id ) ) {
				return array(
					'id'     => $id,
					'url'    => (string) wp_get_attachment_url( $id ),
					'reused' => true,
				);
			}
			return new WP_Error( 'nexoforge_same_site_url', __( 'That URL belongs to this site and is not a media library item you can use, so it is not downloaded. Use an existing media item (its media library URL) instead.', 'nexoforge' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// Stop downloading just past the limit instead of fetching an arbitrarily large file.
		$limit = static function ( array $args, string $request_url ) use ( $url ): array {
			if ( $request_url === $url ) {
				$args['limit_response_size'] = self::MAX_BYTES + 1;
			}
			return $args;
		};
		add_filter( 'http_request_args', $limit, 10, 2 );
		$tmp = download_url( $url, 30 );
		remove_filter( 'http_request_args', $limit, 10 );

		if ( is_wp_error( $tmp ) ) {
			/* translators: %s: error message. */
			return new WP_Error( 'nexoforge_download_failed', sprintf( __( 'The image could not be downloaded: %s', 'nexoforge' ), $tmp->get_error_message() ) );
		}

		if ( (int) filesize( $tmp ) > self::MAX_BYTES ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'nexoforge_too_large', __( 'The image is larger than 10 MB.', 'nexoforge' ) );
		}

		// Trust the file's content, not its name or the server's Content-Type.
		$mime = wp_get_image_mime( $tmp );
		if ( ! $mime || ! isset( self::EXTENSIONS[ $mime ] ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'nexoforge_not_an_image', __( 'The file is not a supported image (JPEG, PNG, GIF, WebP or AVIF).', 'nexoforge' ) );
		}

		$base = sanitize_file_name( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_FILENAME ) );
		$id   = media_handle_sideload(
			array(
				'name'     => ( '' !== $base ? $base : 'image' ) . '.' . self::EXTENSIONS[ $mime ],
				'tmp_name' => $tmp,
			),
			0,
			'' !== $title ? $title : null
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}

		if ( '' !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}
		return array(
			'id'  => (int) $id,
			'url' => (string) wp_get_attachment_url( $id ),
		);
	}

	/**
	 * Whether the URL points at this site: its host matches home_url(), site_url() or the uploads
	 * base URL (case-insensitive, ignoring a trailing dot; a port only counts when it is not the scheme's default).
	 */
	public static function is_same_site( string $url ): bool {
		$target = self::origin( $url );
		if ( null === $target ) {
			return false;
		}
		$uploads = wp_get_upload_dir();
		foreach ( array( home_url(), site_url(), (string) ( $uploads['baseurl'] ?? '' ) ) as $site ) {
			$origin = self::origin( $site );
			if ( null !== $origin && $origin === $target ) {
				return true;
			}
		}
		return false;
	}

	/** "host" or "host:port" (lowercase, default ports dropped), null without a host. */
	private static function origin( string $url ): ?string {
		$parts = wp_parse_url( $url );
		$host  = rtrim( strtolower( (string) ( $parts['host'] ?? '' ) ), '.' );
		if ( '' === $host ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( in_array( $port, array( 0, 80, 443 ), true ) ) {
			return $host;
		}
		return $host . ':' . $port;
	}

	/**
	 * The attachment behind one of this site's file URLs, mapping resized variants
	 * (-300x200) and -scaled files back to it. 0 when there is none.
	 */
	private function find_attachment( string $url ): int {
		$uploads = wp_get_upload_dir();
		$base    = (string) ( $uploads['baseurl'] ?? '' );
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base_path = rtrim( (string) wp_parse_url( $base, PHP_URL_PATH ), '/' ) . '/';
		$pos     = stripos( $path, $base_path );
		if ( 0 !== $pos ) {
			return 0;
		}
		$relative = rawurldecode( substr( $path, strlen( $base_path ) ) );
		if ( '' === $relative || in_array( '..', preg_split( '#[/\\\\]#', $relative ) ?: array(), true ) ) {
			return 0;
		}

		$info  = pathinfo( $relative );
		$dir   = '.' === ( $info['dirname'] ?? '.' ) ? '' : $info['dirname'] . '/';
		$name  = $info['filename'];
		$ext   = isset( $info['extension'] ) ? '.' . $info['extension'] : '';
		$names = array( $name );
		$plain = (string) preg_replace( '/-\d+x\d+$/', '', $name );
		$names[] = $plain;
		$unscaled = (string) preg_replace( '/-scaled$/', '', $plain );
		$names[]  = $unscaled;
		$names[]  = $unscaled . '-scaled';

		foreach ( array_unique( $names ) as $candidate ) {
			$id = attachment_url_to_postid( trailingslashit( $base ) . $dir . $candidate . $ext );
			if ( $id && 'attachment' === get_post_type( $id ) ) {
				return (int) $id;
			}
		}
		return 0;
	}
}
