<?php

namespace NexoForge\Content;

use WP_Error;

/**
 * Downloads an image from a public http(s) URL into the media library.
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
	 * @return array{id:int,url:string}|WP_Error
	 */
	public function upload( string $url, string $title = '', string $alt = '' ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'nexoforge_forbidden', __( 'You are not allowed to upload files.', 'nexoforge' ) );
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new WP_Error( 'nexoforge_bad_url', __( 'Only http and https URLs are allowed.', 'nexoforge' ) );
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
}
