<?php

namespace NexoForge\Audit;

/**
 * Performance hints from data already on the site (no request, no rendering): the weight and size of
 * the images the content uses, read from the media library, and the number of sections and modules.
 *
 * An image counts as local when its address is in this site's uploads folder and belongs to an
 * attachment (attachment_url_to_postid, also for size suffixes such as -1024x768 and -scaled); as
 * external when its host is not this site's; as unresolved when it is on this site but is not a media
 * library attachment, or when MAX_IMAGE_LOOKUPS distinct addresses were already looked up. Only local
 * images are judged. The weight is the file's own: the metadata `filesize` of the original or of the
 * registered size the address points to, else filesize() of the local file, never a remote read.
 * A file used several times is judged once (at its first use, the message says how many uses) and its
 * bytes are counted once; the image counts (total, local…) count every use.
 */
final class Performance {

	/** Bytes above which an image is a notice (300 KB) and a warning (1 MB). */
	public const NOTICE_BYTES  = 307200;
	public const WARNING_BYTES = 1048576;
	/** Width in pixels above which an original is more than any page shows (WordPress itself scales down to 2560). */
	public const MAX_WIDTH = 2560;
	/** An original wider than this and heavier than NOTICE_BYTES is a notice when a registered size of at least SIZE_MIN_WIDTH exists. */
	public const LARGE_ORIGINAL_WIDTH = 1600;
	public const SIZE_MIN_WIDTH       = 1024;
	/** More sections or modules than this on a page is a notice (split the page). */
	public const MAX_SECTIONS = 15;
	public const MAX_MODULES  = 150;
	/** Distinct image addresses of the uploads folder looked up in the media library per audit; the rest count as unresolved. Addresses outside it cost no lookup. */
	public const MAX_IMAGE_LOOKUPS = 40;

	/** @var array<string,array<string,mixed>|null> Result per address: a resolved image, or null when not in the library. */
	private array $cache = array();
	/** Media-library lookups done (the cap counts these only). */
	private int $lookups = 0;

	/**
	 * @param list<array{src:string,at:array<string,mixed>}> $images Image references in tree order.
	 * @return array{summary:array<string,mixed>,findings:list<array{check:string,severity:string,at:array<string,mixed>,message:string,fix:string}>}
	 */
	public function analyze( array $images, int $sections, int $modules ): array {
		$counts   = array( 'total' => 0, 'local' => 0, 'external' => 0, 'unresolved' => 0 );
		$known    = 0;
		$findings = array();
		$files    = array(); // distinct local files, in order of first use: image, first reference, uses
		foreach ( $images as $ref ) {
			++$counts['total'];
			$image = $this->resolve( $ref['src'] );
			if ( is_string( $image ) ) { // 'external' or 'unresolved'
				++$counts[ $image ];
				continue;
			}
			++$counts['local'];
			if ( isset( $files[ $image['key'] ] ) ) {
				++$files[ $image['key'] ]['uses'];
			} else {
				$files[ $image['key'] ] = array( 'image' => $image, 'at' => $ref['at'], 'uses' => 1 );
				$known                 += (int) $image['bytes'];
			}
		}
		foreach ( $files as $file ) {
			foreach ( $this->judge( $file['image'] ) as $f ) {
				if ( $file['uses'] > 1 ) {
					/* translators: 1: the finding, 2: number of times the image is used on the page. */
					$f['message'] = sprintf( __( '%1$s It is used %2$d times on this page.', 'nexoforge' ), $f['message'], $file['uses'] );
				}
				$findings[] = $f + array( 'at' => $file['at'] );
			}
		}
		$page = array( 'ord' => 0, 'path' => '', 'name' => '', 'label' => '' );
		if ( $sections > self::MAX_SECTIONS ) {
			$findings[] = array(
				'check'    => 'page-size',
				'severity' => 'notice',
				'at'       => $page,
				/* translators: 1: number of sections, 2: section threshold. */
				'message'  => sprintf( __( 'This page has %1$d sections (more than %2$d).', 'nexoforge' ), $sections, self::MAX_SECTIONS ),
				'fix'      => __( 'Consider splitting the page into several pages, or merging sections, to keep it light to build and load.', 'nexoforge' ),
			);
		}
		if ( $modules > self::MAX_MODULES ) {
			$findings[] = array(
				'check'    => 'page-size',
				'severity' => 'notice',
				'at'       => $page,
				/* translators: 1: number of modules, 2: module threshold. */
				'message'  => sprintf( __( 'This page has %1$d modules (more than %2$d).', 'nexoforge' ), $modules, self::MAX_MODULES ),
				'fix'      => __( 'Consider splitting the page into several pages, or using fewer modules (for example one Text module instead of many), to keep it light to build and load.', 'nexoforge' ),
			);
		}
		return array(
			'summary'  => array( 'sections' => $sections, 'modules' => $modules, 'images' => $counts, 'image_bytes_known' => $known ),
			'findings' => $findings,
		);
	}

	/**
	 * @return list<array{check:string,severity:string,message:string,fix:string}>
	 */
	private function judge( array $image ): array {
		$out   = array();
		$bytes = $image['bytes'];
		$name  = $image['name'];
		if ( null !== $bytes && $bytes > self::NOTICE_BYTES ) {
			$out[] = array(
				'check'    => 'image-weight',
				'severity' => $bytes > self::WARNING_BYTES ? 'warning' : 'notice',
				/* translators: 1: image file name, 2: file size, e.g. "1.4 MB". */
				'message'  => sprintf( __( 'The image %1$s weighs %2$s.', 'nexoforge' ), $name, size_format( $bytes, 1 ) ),
				'fix'      => __( 'Compress the image or replace it with a smaller one (a registered smaller size, or a resized copy in the media library).', 'nexoforge' ),
			);
		}
		$width = (int) $image['width'];
		if ( $image['full'] && $width > self::MAX_WIDTH ) {
			$out[] = array(
				'check'    => 'image-weight',
				'severity' => 'notice',
				/* translators: 1: image file name, 2: width in pixels, 3: width threshold. */
				'message'  => sprintf( __( 'The image %1$s is %2$d px wide, more than the %3$d px any page needs.', 'nexoforge' ), $name, $width, self::MAX_WIDTH ),
				'fix'      => __( 'Upload a copy no wider than that, or use a smaller registered size of the image.', 'nexoforge' ),
			);
		} elseif ( $image['full'] && $width > self::LARGE_ORIGINAL_WIDTH && null !== $bytes && $bytes > self::NOTICE_BYTES && '' !== $image['smaller'] ) {
			$out[] = array(
				'check'    => 'image-weight',
				'severity' => 'notice',
				/* translators: 1: image file name, 2: width in pixels, 3: registered size name, 4: that size's width in pixels. */
				'message'  => sprintf( __( 'The full-size image %1$s (%2$d px wide) is used although a smaller registered size exists: %3$s (%4$d px wide).', 'nexoforge' ), $name, $width, $image['smaller'], $image['smaller_width'] ),
				'fix'      => __( 'Pick the smaller size of the image instead of the full-size original.', 'nexoforge' ),
			);
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>|string A resolved image, 'external' (an http(s) address on another host) or 'unresolved' (anything else).
	 */
	private function resolve( string $src ) {
		$src = trim( $src );
		$url = $this->absolute( $src );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) { // data:, file:, php:, relative…: not an address to judge
			return 'unresolved';
		}
		if ( ! in_array( $host, $this->own_hosts(), true ) ) {
			return 'external';
		}
		$key = preg_replace( '/[?#].*$/', '', $url );
		if ( array_key_exists( $key, $this->cache ) ) {
			return $this->cache[ $key ] ?? 'unresolved';
		}
		if ( ! $this->in_uploads( $key ) ) { // a theme or plugin asset: no database lookup, no slot used
			return 'unresolved';
		}
		if ( $this->lookups >= self::MAX_IMAGE_LOOKUPS ) {
			return 'unresolved';
		}
		++$this->lookups;
		return ( $this->cache[ $key ] = $this->lookup( $key ) ) ?? 'unresolved';
	}

	private function in_uploads( string $url ): bool {
		$base = preg_replace( '#^https?:#', '', rtrim( wp_get_upload_dir()['baseurl'], '/' ) ) . '/';
		return str_starts_with( (string) preg_replace( '#^https?:#', '', $url ), $base );
	}

	/** @return array<string,mixed>|null */
	private function lookup( string $url ): ?array {
		$uploads = wp_get_upload_dir();
		$base    = preg_replace( '#^https?:#', '', rtrim( $uploads['baseurl'], '/' ) ) . '/';
		$bare    = preg_replace( '#^https?:#', '', $url );
		if ( ! str_starts_with( $bare, $base ) ) {
			return null;
		}
		$rel = rawurldecode( substr( $bare, strlen( $base ) ) );
		$id  = 0;
		foreach ( $this->candidates( $url ) as $candidate ) {
			$id = (int) attachment_url_to_postid( $candidate );
			if ( $id > 0 ) {
				break;
			}
		}
		if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
			return null;
		}
		$meta  = wp_get_attachment_metadata( $id );
		$meta  = is_array( $meta ) ? $meta : array();
		$file  = basename( $rel );
		$image = array( 'key' => $id . '/' . $rel, 'name' => $file, 'bytes' => null, 'width' => 0, 'full' => false, 'smaller' => '', 'smaller_width' => 0 );

		if ( basename( (string) ( $meta['file'] ?? '' ) ) === $file ) { // the full-size file (the -scaled one when WordPress scaled it)
			$image['full']  = true;
			$image['bytes'] = isset( $meta['filesize'] ) ? (int) $meta['filesize'] : null;
			$image['width'] = (int) ( $meta['width'] ?? 0 );
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $slug => $size ) {
				$w = (int) ( $size['width'] ?? 0 );
				if ( $w >= self::SIZE_MIN_WIDTH && $w < $image['width'] && ( '' === $image['smaller'] || $w < $image['smaller_width'] ) ) {
					$image['smaller']       = (string) $slug;
					$image['smaller_width'] = $w;
				}
			}
		} elseif ( basename( (string) ( $meta['original_image'] ?? '' ) ) === $file ) { // the unscaled original: width not in the metadata
			$image['full'] = false;
		} else {
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
				if ( ( $size['file'] ?? '' ) === $file ) {
					$image['bytes'] = isset( $size['filesize'] ) ? (int) $size['filesize'] : null;
					$image['width'] = (int) ( $size['width'] ?? 0 );
					break;
				}
			}
		}
		if ( null === $image['bytes'] ) {
			$image['bytes'] = $this->disk_size( $uploads['basedir'], $rel );
		}
		return $image;
	}

	/** Size of a file under the uploads folder, or null when it is not there (never a remote read). */
	private function disk_size( string $basedir, string $rel ): ?int {
		if ( in_array( '..', explode( '/', str_replace( '\\', '/', rawurldecode( $rel ) ) ), true ) ) { // no stat outside uploads, even before realpath()
			return null;
		}
		$root = realpath( $basedir );
		$path = realpath( $basedir . '/' . $rel );
		if ( false === $root || false === $path || ! str_starts_with( $path, $root . DIRECTORY_SEPARATOR ) || ! is_file( $path ) ) {
			return null;
		}
		$size = filesize( $path );
		return false === $size ? null : $size;
	}

	/** @return list<string> The address, then without a size suffix, without or with -scaled (the original attachment). */
	private function candidates( string $url ): array {
		$out  = array( $url );
		$ext  = '(\.[A-Za-z0-9]+)$';
		$bare = preg_replace( '/-\d+x\d+' . $ext . '/', '$1', $url );
		if ( $bare !== $url ) {
			$out[] = $bare;
		}
		$scaled = preg_replace( '/-scaled' . $ext . '/', '$1', $bare );
		if ( $scaled !== $bare ) {
			$out[] = $scaled;
		}
		// WordPress stores a big upload as name-scaled.ext: a name.ext or name-640x425.ext address points at it too.
		if ( ! str_contains( $bare, '-scaled.' ) ) {
			$out[] = preg_replace( '/' . $ext . '/', '-scaled$1', $bare );
		}
		return array_values( array_unique( $out ) );
	}

	private function absolute( string $src ): string {
		if ( str_starts_with( $src, '//' ) ) {
			return 'https:' . $src;
		}
		if ( str_starts_with( $src, '/' ) ) {
			$home = (array) wp_parse_url( home_url() );
			return ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $src;
		}
		return $src;
	}

	/** @return list<string> */
	private function own_hosts(): array {
		$hosts = array();
		foreach ( array( home_url(), site_url(), wp_get_upload_dir()['baseurl'] ) as $url ) {
			$hosts[] = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		}
		return array_values( array_unique( array_filter( $hosts ) ) );
	}
}
