<?php

namespace NexoForge\Content;

/**
 * Converts between the compact tree ({name, attrs, children}) and Divi 5 block markup.
 *
 * Markup format (verified in docs/spike-divi5.md): everything inside a divi/placeholder wrapper;
 * every block carries builderVersion; leaf modules are self-closing blocks.
 */
final class TreeSerializer {

	public const WRAPPER = 'divi/placeholder';

	/** Component references: Divi writes them without a builderVersion. */
	public const REFERENCES = array( 'divi/global-layout', 'divi/global-slot' );

	/**
	 * @param array<mixed> $tree             Top-level nodes (a single node object is accepted too).
	 * @param list<string> $keep_versions    builderVersion values a node may keep as supplied: only the
	 *                                       ones the post already stores (see builder_versions()), so a
	 *                                       client cannot introduce versions. Everything else gets $builder_version.
	 */
	public static function serialize( array $tree, string $builder_version, array $keep_versions = array() ): string {
		$root = array(
			'blockName'    => self::WRAPPER,
			'attrs'        => array(),
			'innerBlocks'  => array_map(
				static fn( array $node ) => self::to_block( $node, $builder_version, $keep_versions ),
				self::as_list( $tree )
			),
			'innerHTML'    => '',
		);
		$root['innerContent'] = self::interleave( $root['innerBlocks'] );

		return serialize_block( $root );
	}

	/**
	 * Every distinct builderVersion that occurs in stored content, in order of appearance.
	 *
	 * @return list<string>
	 */
	public static function builder_versions( string $content ): array {
		$found = array();
		self::collect_versions( self::parse( $content ), $found );
		return array_keys( $found );
	}

	/**
	 * Every distinct divi/global-layout `globalModule` that occurs in stored content, as strings.
	 *
	 * @return list<string>
	 */
	public static function layout_references( string $content ): array {
		$found = array();
		self::collect_layouts( self::parse( $content ), $found );
		return array_map( 'strval', array_keys( $found ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @param array<string,true>             $found
	 */
	private static function collect_layouts( array $blocks, array &$found ): void {
		foreach ( $blocks as $block ) {
			$id = $block['attrs']['globalModule'] ?? null;
			if ( 'divi/global-layout' === $block['blockName'] && ( is_string( $id ) || is_int( $id ) ) ) {
				$found[ (string) $id ] = true;
			}
			self::collect_layouts( (array) $block['innerBlocks'], $found );
		}
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @param array<string,true>             $found
	 */
	private static function collect_versions( array $blocks, array &$found ): void {
		foreach ( $blocks as $block ) {
			$version = $block['attrs']['builderVersion'] ?? null;
			if ( is_string( $version ) ) {
				$found[ $version ] = true;
			}
			self::collect_versions( (array) $block['innerBlocks'], $found );
		}
	}

	/**
	 * Parses stored post_content into the compact tree (wrapper, whitespace blocks and, normally,
	 * builderVersion dropped).
	 *
	 * A block saved by another Divi version keeps its builderVersion (in place) when
	 * $current_version is given: Divi decides which migrations a module still needs from it, so
	 * restamping an old block with the current version on the way back would skip them.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function to_tree( string $content, ?string $current_version = null ): array {
		$blocks = self::parse( $content );
		foreach ( $blocks as $block ) {
			if ( self::WRAPPER === $block['blockName'] ) {
				$blocks = $block['innerBlocks'];
				break;
			}
		}
		return self::compact( $blocks, $current_version );
	}

	/**
	 * Parses stored content exactly as written. WordPress's own parser is used on purpose: Divi's
	 * replaces the parser (block_parser_class) with one that resolves component references
	 * (`divi/global-layout`) into the module they point to, merges their local attrs and drops a
	 * reference whose template is missing, so a round trip through it would silently un-link
	 * components. Divi itself switches back to the core parser when it must keep references
	 * (Portability::_run_with_core_block_parser).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function parse( string $content ): array {
		return ( new \WP_Block_Parser() )->parse( $content );
	}

	/**
	 * The canonical shape of a tree: what to_tree() returns for the same data.
	 *
	 * @param array<mixed> $tree
	 * @return list<array<string,mixed>>
	 */
	public static function normalize( array $tree ): array {
		return array_map(
			static fn( array $node ) => array(
				'name'     => $node['name'],
				'attrs'    => empty( $node['attrs'] ) ? new \stdClass() : $node['attrs'],
				'children' => self::normalize( (array) ( $node['children'] ?? array() ) ),
			),
			self::as_list( $tree )
		);
	}

	/**
	 * Strips scripts and other unsafe markup from HTML-bearing attr values, the same way
	 * WordPress does for users without unfiltered_html. Needed because block attributes
	 * are JSON-escaped (<), so post_content kses never sees the markup inside them.
	 * Plain strings (colors, URLs with &) are left untouched.
	 *
	 * @param array<mixed> $tree
	 * @return array<mixed>
	 */
	public static function sanitize( array $tree, bool $allow_unfiltered_html ): array {
		if ( $allow_unfiltered_html ) {
			return $tree;
		}
		$tree = self::as_list( $tree );
		foreach ( $tree as &$node ) {
			if ( isset( $node['attrs'] ) && is_array( $node['attrs'] ) ) {
				$node['attrs'] = self::sanitize_values( $node['attrs'] );
			}
			if ( isset( $node['children'] ) && is_array( $node['children'] ) ) {
				$node['children'] = self::sanitize( $node['children'], false );
			}
		}
		return $tree;
	}

	/**
	 * Rewrites a bare global color id ("gcid-heading-color") under a key that ends in "color"
	 * (color, backgroundColor, borderColor…) into Divi's variable syntax. Divi prints a bare id
	 * verbatim (`color:gcid-heading-color`), which is invalid CSS the browser ignores; the variable
	 * syntax renders `var(--gcid-heading-color)`. Anything else is left untouched.
	 *
	 * @param array<mixed> $tree
	 * @return array<mixed>
	 */
	public static function global_colors( array $tree ): array {
		$tree = self::as_list( $tree );
		foreach ( $tree as &$node ) {
			if ( isset( $node['attrs'] ) && is_array( $node['attrs'] ) ) {
				$node['attrs'] = self::global_color_values( $node['attrs'] );
			}
			if ( isset( $node['children'] ) && is_array( $node['children'] ) ) {
				$node['children'] = self::global_colors( $node['children'] );
			}
		}
		return $tree;
	}

	/**
	 * @param array<mixed> $values
	 * @return array<mixed>
	 */
	private static function global_color_values( array $values ): array {
		foreach ( $values as $key => $value ) {
			if ( is_array( $value ) && ! array_is_list( $value ) ) {
				$values[ $key ] = self::global_color_values( $value );
			} elseif ( is_string( $key ) && is_string( $value ) && preg_match( '/color$/i', $key )
				&& preg_match( '/^gcid-[a-z0-9-]+$/', trim( $value ) ) ) {
				$values[ $key ] = '$variable(' . wp_json_encode( array(
					'type'  => 'color',
					'value' => array( 'name' => trim( $value ), 'settings' => new \stdClass() ),
				) ) . ')$';
			}
		}
		return $values;
	}

	/**
	 * A lone node object becomes a one-item list.
	 *
	 * @param array<mixed> $tree
	 * @return array<mixed>
	 */
	public static function as_list( array $tree ): array {
		return isset( $tree['name'] ) && is_string( $tree['name'] ) && ! array_is_list( $tree ) ? array( $tree ) : $tree;
	}

	/**
	 * @param array<mixed> $values
	 * @return array<mixed>
	 */
	private static function sanitize_values( array $values, string $parent_key = '' ): array {
		foreach ( $values as $key => $value ) {
			// List items inherit the name of the key that holds the list.
			$name = is_int( $key ) ? $parent_key : (string) $key;
			if ( is_array( $value ) ) {
				$values[ $key ] = self::sanitize_values( $value, $name );
			} elseif ( is_string( $value ) ) {
				if ( str_contains( $value, '<' ) ) {
					$value = wp_kses_post( $value );
				}
				$values[ $key ] = self::sanitize_url( $value, $name );
			}
		}
		return $values;
	}

	/**
	 * Schemes that run code, read local files or embed documents when used as a URL. Anything
	 * else that merely looks like "word:" (a label such as "Email:" or "Offer:50%") is plain text.
	 */
	private const DANGEROUS_SCHEMES = array( 'javascript', 'vbscript', 'livescript', 'mocha', 'data', 'file', 'blob', 'filesystem', 'view-source' );

	/**
	 * Whole words that mark an attribute key as holding a URL. Taken from the site's Divi module
	 * schema (see ContentToolsTest::schema_url_leaves): url (linkUrl, facebookUrl, imageUrl,
	 * redirectUrl), src (image, logo, lottie, svg), link, href, srcset, and the background video
	 * files mp4 and webm.
	 */
	private const URL_WORDS = array( 'url', 'uri', 'link', 'href', 'src', 'srcset', 'mp4', 'webm', 'm4v', 'ogv' );

	/**
	 * Whether an attribute key holds a URL: it has one of URL_WORDS as a whole word (linkUrl,
	 * image_src, href; not "description") or is a background image/video (backgroundImage).
	 */
	public static function is_url_key( string $key ): bool {
		$words = self::key_words( $key );
		if ( array() !== array_intersect( $words, self::URL_WORDS ) ) {
			return true;
		}
		foreach ( $words as $i => $word ) {
			if ( 'background' === $word && in_array( $words[ $i + 1 ] ?? '', array( 'image', 'video' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lowercase words of a key split on separators and camelCase (linkUrl => link, url).
	 *
	 * @return list<string>
	 */
	private static function key_words( string $key ): array {
		return array_values( array_map( 'strtolower', (array) preg_split( '/[^a-zA-Z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $key, -1, PREG_SPLIT_NO_EMPTY ) ) );
	}

	/**
	 * Neutralises protocols that must not appear in a value. Under URL keys (is_url_key) only
	 * the protocols of wp_allowed_protocols() survive (plus relative paths, anchors and
	 * query-only values); under any other key only a value that is entirely "scheme:rest"
	 * without spaces with a DANGEROUS_SCHEMES scheme (after removing tabs, newlines and entity
	 * encoded colons) is touched, so text with colons ("Oferta:50%", "Nota: importante") stays
	 * byte-identical. A refused protocol is removed, leaving the rest of the value.
	 */
	private static function sanitize_url( string $value, string $key ): string {
		if ( ! preg_match( '/:|&#|&colon;/i', $value ) ) {
			return $value;
		}
		$url_key = self::is_url_key( $key );
		if ( $url_key && in_array( 'srcset', self::key_words( $key ), true ) ) {
			// "url 1x, url 2x": every candidate is a URL.
			$candidates = explode( ',', $value );
			foreach ( $candidates as $i => $candidate ) {
				$candidates[ $i ] = self::strip_schemes( $candidate, true );
			}
			return implode( ',', $candidates );
		}
		if ( preg_match( '/^\s*([a-z][a-z0-9+.\-]*):/i', $value, $m ) && in_array( strtolower( $m[1] ), wp_allowed_protocols(), true ) ) {
			return $value;
		}
		return self::strip_schemes( $value, $url_key );
	}

	/**
	 * Removes leading schemes that are not allowed, repeatedly ("javascript:javascript:x").
	 *
	 * @param bool $allow_list True: keep only wp_allowed_protocols(). False: remove only DANGEROUS_SCHEMES, and only when the colon is not followed by a plain space ("File: informe.pdf" is text; a tab, newline or NUL after the colon is still a scheme).
	 */
	private static function strip_schemes( string $value, bool $allow_list ): string {
		for ( $round = 0; $round < 10; $round++ ) {
			preg_match( '/^\s*/', $value, $ws );
			$leading = $ws[0];
			$body    = substr( $value, strlen( $leading ) );
			$cut     = 0;
			$scheme  = '';
			// One linear pass building the normalised scheme candidate: tabs, newlines, NULs and
			// spaces are skipped, a "&...;" entity (at most 12 characters) is decoded on its own,
			// and the scan stops at the first character a scheme cannot contain ("/", "?", "#"...,
			// so "/shop?time=10:30" or "img/a:b.jpg" are not schemes) or at the first colon,
			// literal or encoded (&colon;, &#58;, &#x3a;).
			$length = strlen( $body );
			$name   = '';
			for ( $i = 0; $i < $length; $i++ ) {
				$step = $body[ $i ];
				if ( '&' === $step && preg_match( '/\G&#(?:[xX]0*([0-9a-fA-F]{1,6})|0*([0-9]{1,7}));?/', $body, $num, 0, $i ) ) {
					// Numeric references as browsers read them: any number of leading zeros, ";"
					// optional ("&#0000058;", "&#58", "&#x00003A"). Each is consumed once: linear.
					$code = '' !== $num[1] ? hexdec( $num[1] ) : (int) $num[2];
					if ( $code < 1 || $code > 127 ) {
						break;
					}
					$step = chr( (int) $code );
					$i   += strlen( $num[0] ) - 1;
				} elseif ( '&' === $step ) {
					$end = strpos( $body, ';', $i );
					if ( false === $end || $end - $i > 12 ) {
						break;
					}
					$entity = substr( $body, $i, $end - $i + 1 );
					$step   = wp_kses_decode_entities( $entity );
					if ( $step === $entity ) {
						$step = html_entity_decode( $entity, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}
					if ( $step === $entity || 1 !== strlen( $step ) ) {
						break;
					}
					$i = $end;
				}
				if ( "\t" === $step || "\r" === $step || "\n" === $step || "\0" === $step || ' ' === $step ) {
					continue;
				}
				if ( ':' === $step ) {
					if ( 1 === preg_match( '/^[a-z][a-z0-9+.\-]*$/i', $name ) ) {
						$cut    = $i + 1;
						$scheme = strtolower( $name );
					}
					break;
				}
				if ( 1 !== preg_match( '/^[a-z0-9+.\-]$/i', $step ) ) {
					break;
				}
				$name .= $step;
			}
			if ( 0 === $cut ) {
				return $value;
			}
			$rest = substr( $body, $cut );
			if ( $allow_list ? in_array( $scheme, wp_allowed_protocols(), true ) : ( ! in_array( $scheme, self::DANGEROUS_SCHEMES, true ) || '' === $rest || ' ' === $rest[0] ) ) {
				return $value;
			}
			$value = $leading . $rest;
		}
		// Still stripping after the last round: the value never converged (stacked schemes), so
		// clear it the way wp_kses_bad_protocol() does instead of returning a live remainder.
		return '';
	}

	/**
	 * Top-level HTML that is not a Divi block (text between or around the blocks, which
	 * to_tree() cannot represent), concatenated in order. Empty when there is none.
	 */
	public static function stray_html( string $content ): string {
		$found = array();
		self::collect_stray( self::parse( $content ), $found );
		return implode( "\n", $found );
	}

	/**
	 * Names of the blocks that are not Divi modules (core/paragraph, core/group…) anywhere in the
	 * content. They are not part of the tree; stray_html() carries their full markup.
	 *
	 * @return list<string>
	 */
	public static function non_divi_blocks( string $content ): array {
		$names = array();
		self::collect_foreign_names( self::parse( $content ), $names );
		return array_keys( $names );
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @param array<string,true>             $names
	 */
	private static function collect_foreign_names( array $blocks, array &$names ): void {
		foreach ( $blocks as $block ) {
			if ( self::is_foreign( $block ) ) {
				$names[ (string) $block['blockName'] ] = true;
				continue;
			}
			self::collect_foreign_names( (array) $block['innerBlocks'], $names );
		}
	}

	/**
	 * A named block that is not a Divi module.
	 *
	 * @param array<string,mixed> $block
	 */
	private static function is_foreign( array $block ): bool {
		return null !== $block['blockName'] && ! str_starts_with( (string) $block['blockName'], 'divi/' );
	}

	/**
	 * Free HTML is either a top-level freeform block or, inside a block that has children,
	 * the string pieces of its innerContent that sit between the child placeholders.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @param list<string>                   $found
	 */
	private static function collect_stray( array $blocks, array &$found ): void {
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] ) {
				if ( '' !== trim( (string) $block['innerHTML'] ) ) {
					$found[] = trim( (string) $block['innerHTML'] );
				}
				continue;
			}
			if ( self::is_foreign( $block ) ) {
				// A block that is not a Divi module (core/paragraph…): its whole markup is reported, as written.
				$found[] = trim( serialize_block( $block ) );
				continue;
			}
			if ( array() === $block['innerBlocks'] ) {
				continue;
			}
			foreach ( (array) $block['innerContent'] as $piece ) {
				if ( is_string( $piece ) && '' !== trim( $piece ) ) {
					$found[] = trim( $piece );
				}
			}
			self::collect_stray( $block['innerBlocks'], $found );
		}
	}

	/**
	 * @param array<string,mixed> $node
	 * @param list<string>        $keep_versions
	 * @return array<string,mixed>
	 */
	private static function to_block( array $node, string $builder_version, array $keep_versions ): array {
		$attrs                    = (array) ( $node['attrs'] ?? array() );
		$kept                     = $attrs['builderVersion'] ?? null;
		$keep_as_saved            = is_string( $kept ) && in_array( $kept, $keep_versions, true ) && 1 === preg_match( '/^[0-9][0-9A-Za-z.\-]*$/', $kept );
		if ( $keep_as_saved ) {
			// A block that came from get-content with a version the post already stores: leave it as saved, in place.
			unset( $kept );
		} elseif ( in_array( $node['name'], self::REFERENCES, true ) ) {
			// Component references never carry a builderVersion when Divi writes them.
			unset( $attrs['builderVersion'] );
		} else {
			unset( $attrs['builderVersion'] );
			$attrs['builderVersion'] = $builder_version;
		}
		$children                 = array_map(
			static fn( array $child ) => self::to_block( $child, $builder_version, $keep_versions ),
			array_values( (array) ( $node['children'] ?? array() ) )
		);

		return array(
			'blockName'    => $node['name'],
			'attrs'        => $attrs,
			'innerBlocks'  => $children,
			'innerHTML'    => '',
			'innerContent' => self::interleave( $children ),
		);
	}

	/**
	 * innerContent with a newline around every child, matching how Divi lays out its markup.
	 *
	 * @param array<int,array<string,mixed>> $children
	 * @return array<int,string|null>
	 */
	private static function interleave( array $children ): array {
		if ( array() === $children ) {
			return array();
		}
		$content = array( "\n" );
		foreach ( $children as $unused ) {
			$content[] = null;
			$content[] = "\n";
		}
		return $content;
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @return list<array<string,mixed>>
	 */
	private static function compact( array $blocks, ?string $current_version ): array {
		$nodes = array();
		foreach ( $blocks as $block ) {
			// Whitespace, non-block HTML and blocks that are not Divi modules are not part of the tree.
			if ( null === $block['blockName'] || self::is_foreign( $block ) ) {
				continue;
			}
			$attrs = (array) $block['attrs'];
			if ( null === $current_version || '' === $current_version || ( $attrs['builderVersion'] ?? null ) === $current_version ) {
				unset( $attrs['builderVersion'] );
			}
			$nodes[] = array(
				'name'     => $block['blockName'],
				'attrs'    => array() === $attrs ? new \stdClass() : $attrs,
				'children' => self::compact( $block['innerBlocks'], $current_version ),
			);
		}
		return $nodes;
	}
}
