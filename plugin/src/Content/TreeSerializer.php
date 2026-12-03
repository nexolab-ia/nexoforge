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
	private static function sanitize_values( array $values ): array {
		foreach ( $values as $key => $value ) {
			if ( is_array( $value ) ) {
				$values[ $key ] = self::sanitize_values( $value );
			} elseif ( is_string( $value ) && str_contains( $value, '<' ) ) {
				$values[ $key ] = wp_kses_post( $value );
			}
		}
		return $values;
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
			if ( null === $block['blockName'] ) {
				if ( '' === trim( (string) $block['innerHTML'] ) ) {
					continue;
				}
				$nodes[] = array(
					'name'     => 'core/freeform',
					'attrs'    => new \stdClass(),
					'children' => array(),
					'html'     => $block['innerHTML'],
				);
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
