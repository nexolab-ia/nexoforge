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

	/**
	 * @param array<mixed> $tree Top-level nodes (a single node object is accepted too).
	 */
	public static function serialize( array $tree, string $builder_version ): string {
		$root = array(
			'blockName'    => self::WRAPPER,
			'attrs'        => array(),
			'innerBlocks'  => array_map(
				static fn( array $node ) => self::to_block( $node, $builder_version ),
				self::as_list( $tree )
			),
			'innerHTML'    => '',
		);
		$root['innerContent'] = self::interleave( $root['innerBlocks'] );

		return serialize_block( $root );
	}

	/**
	 * Parses stored post_content into the compact tree (wrapper, whitespace blocks and builderVersion dropped).
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function to_tree( string $content ): array {
		$blocks = parse_blocks( $content );
		foreach ( $blocks as $block ) {
			if ( self::WRAPPER === $block['blockName'] ) {
				$blocks = $block['innerBlocks'];
				break;
			}
		}
		return self::compact( $blocks );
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
	 * Schemes that run code or embed documents when used as a URL. Anything else that merely
	 * looks like "word:" (a label such as "Email:" or "Offer:50%") is plain text.
	 */
	private const DANGEROUS_SCHEMES = array( 'javascript', 'vbscript', 'livescript', 'mocha', 'data' );

	/**
	 * Filters dangerous protocols (javascript:, data:, obfuscated with tabs, newlines or
	 * entity-encoded colons) out of URL values. Applies to (a) any value under a key with
	 * url, link, href or src as a whole word (linkUrl, image_src, href; not "description"), and
	 * (b) unnamed values only when the whole value is "scheme:rest" without spaces and the
	 * scheme is javascript, vbscript or data (after removing the obfuscation). Everything
	 * else, including text with colons, URLs with an allowed scheme, relative paths and
	 * anchors, is returned untouched (no entity rewriting).
	 */
	private static function sanitize_url( string $value, string $key ): string {
		$words = preg_split( '/[^a-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $key, -1, PREG_SPLIT_NO_EMPTY );
		$named = array() !== array_intersect( array_map( 'strtolower', (array) $words ), array( 'url', 'link', 'href', 'src' ) );
		if ( ! preg_match( '/:|&#|&colon;/i', $value ) ) {
			return $value;
		}
		if ( preg_match( '/^\s*([a-z][a-z0-9+.\-]*):/i', $value, $m ) && in_array( strtolower( $m[1] ), wp_allowed_protocols(), true ) ) {
			return $value;
		}
		if ( ! $named ) {
			$plain = trim( preg_replace( '/[\t\r\n\0]/', '', str_ireplace( '&colon;', ':', wp_kses_decode_entities( $value ) ) ) ?? '' );
			if ( ! preg_match( '/^([a-z][a-z0-9+.\-]*):\S/i', $plain, $m ) || ! in_array( strtolower( $m[1] ), self::DANGEROUS_SCHEMES, true ) ) {
				return $value;
			}
		}
		return wp_kses_bad_protocol( $value, wp_allowed_protocols() );
	}

	/**
	 * Top-level HTML that is not a Divi block (text between or around the blocks, which
	 * to_tree() cannot represent), concatenated in order. Empty when there is none.
	 */
	public static function stray_html( string $content ): string {
		$found = array();
		self::collect_stray( parse_blocks( $content ), $found );
		return implode( "\n", $found );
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
	 * @return array<string,mixed>
	 */
	private static function to_block( array $node, string $builder_version ): array {
		$attrs                    = (array) ( $node['attrs'] ?? array() );
		unset( $attrs['builderVersion'] );
		$attrs['builderVersion']  = $builder_version;
		$children                 = array_map(
			static fn( array $child ) => self::to_block( $child, $builder_version ),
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
	private static function compact( array $blocks ): array {
		$nodes = array();
		foreach ( $blocks as $block ) {
			// Whitespace and any non-block HTML between blocks is not part of the tree.
			if ( null === $block['blockName'] ) {
				continue;
			}
			$attrs = (array) $block['attrs'];
			unset( $attrs['builderVersion'] );
			$nodes[] = array(
				'name'     => $block['blockName'],
				'attrs'    => array() === $attrs ? new \stdClass() : $attrs,
				'children' => self::compact( $block['innerBlocks'] ),
			);
		}
		return $nodes;
	}
}
