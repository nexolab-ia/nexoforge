<?php

namespace NexoForge\Content;

use NexoForge\Divi\Gateway;
use WP_Error;

/**
 * Validates the compact content tree ({name, attrs, children} nodes) an AI sends before it is
 * turned into Divi 5 block markup. Every problem is reported with the node path, e.g.
 * "tree[0].children[1]: unknown module divi/foo".
 *
 * Module names come from Divi's own metadata. Nesting follows the metadata `childrenName` for
 * parent modules (accordion → accordion-item); Divi does not describe the structural nesting
 * (section → row → column → modules), so that part is the STRUCTURE map below.
 */
final class TreeValidator {

	public const MAX_NODES = 2000;
	public const MAX_DEPTH = 12;
	public const MAX_BYTES = 2097152;

	private const NODE_KEYS = array( 'name', 'attrs', 'children' );


	/** Fixed structural nesting; modules are added by category in allowed_children(). */
	private const STRUCTURE = array(
		'divi/section'      => array( 'divi/row' ),
		'divi/row'          => array( 'divi/column' ),
		'divi/row-inner'    => array( 'divi/column-inner' ),
		'divi/column'       => array( 'divi/row-inner', 'divi/group' ),
		'divi/column-inner' => array( 'divi/group' ),
		'divi/group'        => array( 'divi/group' ),
	);

	/** @var array<string,array{category:string,children:list<string>}> */
	private array $modules;

	/** @var list<string> */
	private array $errors = array();

	private int $nodes = 0;

	/** Reject a leading javascript:/vbscript: value (off when TreeSerializer::unsafe_urls() reports every unsafe URL instead). */
	private bool $check_schemes = true;

	/** @var list<string> Layout IDs the post being updated already references (kept as stored). */
	private array $stored_layouts = array();

	/**
	 * @param array<string,array{category:string,children:list<string>}> $modules Known modules by name.
	 */
	public function __construct( array $modules ) {
		$this->modules = $modules;
	}

	/**
	 * @return self|WP_Error
	 */
	public static function from_gateway( Gateway $gateway ) {
		$list = $gateway->modules();
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$modules = array();
		foreach ( $list as $module ) {
			$modules[ $module['name'] ] = array(
				'category' => $module['category'],
				'children' => $module['children'],
			);
		}
		return new self( $modules );
	}

	/**
	 * @param mixed $tree
	 * @param list<string> $stored_layouts globalModule IDs already in the post's stored content (update only):
	 *                                     those references round-trip even when the layout is gone or unreadable.
	 * @param bool $check_schemes false: leave script URLs to TreeSerializer::unsafe_urls() (create/update-content do, for users without unfiltered_html).
	 * @return list<string> One message per problem (empty when valid).
	 */
	public function validate( $tree, array $stored_layouts = array(), bool $check_schemes = true ): array {
		$this->check_schemes  = $check_schemes;
		$this->errors         = array();
		$this->nodes          = 0;
		$this->stored_layouts = $stored_layouts;

		if ( ! is_array( $tree ) || array() === $tree ) {
			return array( __( 'tree: add at least one top-level divi/section', 'nexoforge' ) );
		}
		$tree = TreeSerializer::as_list( $tree );

		foreach ( $tree as $i => $node ) {
			if ( $this->nodes > self::MAX_NODES ) {
				break;
			}
			$this->check_node( $node, "tree[{$i}]", null, 1 );
		}
		if ( $this->nodes > self::MAX_NODES ) {
			/* translators: %d: maximum number of nodes. */
			return array( sprintf( __( 'tree: too many nodes (the limit is %d)', 'nexoforge' ), self::MAX_NODES ) );
		}
		return $this->errors;
	}

	/**
	 * @param mixed       $node
	 * @param string|null $parent Parent module name, null at the top level.
	 */
	private function check_node( $node, string $path, ?string $parent, int $depth ): void {
		++$this->nodes;
		if ( $this->nodes > self::MAX_NODES ) {
			return;
		}
		if ( ! is_array( $node ) || ( array() !== $node && array_is_list( $node ) ) ) {
			$this->errors[] = "{$path}: " . __( 'node must be an object with name, attrs and children', 'nexoforge' );
			return;
		}
		foreach ( array_diff( array_keys( $node ), self::NODE_KEYS ) as $key ) {
			/* translators: %s: key name. */
			$this->errors[] = "{$path}: " . sprintf( __( 'unexpected key "%s" (allowed: name, attrs, children)', 'nexoforge' ), $key );
		}

		$name      = $node['name'] ?? null;
		$effective = '';
		if ( ! is_string( $name ) || '' === $name ) {
			$this->errors[] = "{$path}: " . __( 'missing node name', 'nexoforge' );
			$name           = null;
		} elseif ( ! isset( $this->modules[ $name ] ) ) {
			/* translators: %s: module name such as divi/foo. */
			$this->errors[] = "{$path}: " . sprintf( __( 'unknown module %s', 'nexoforge' ), $name );
			$name           = null;
		} else {
			$effective = $this->effective_name( $name, $node );
			if ( 'divi/global-layout' === $name ) {
				$this->check_layout_reference( $node, $path, $effective );
			}
			$this->check_placement( $name, $parent, $path, $effective );
		}

		if ( array_key_exists( 'attrs', $node ) ) {
			if ( ! is_array( $node['attrs'] ) || ( array() !== $node['attrs'] && array_is_list( $node['attrs'] ) ) ) {
				$this->errors[] = "{$path}: " . __( 'attrs must be an object', 'nexoforge' );
			} else {
				$this->check_values( $node['attrs'], "{$path}.attrs", false, 'divi/global-layout' === $name );
			}
		}

		if ( ! array_key_exists( 'children', $node ) ) {
			return;
		}
		if ( ! is_array( $node['children'] ) || ( array() !== $node['children'] && ! array_is_list( $node['children'] ) ) ) {
			$this->errors[] = "{$path}: " . __( 'children must be a list of nodes', 'nexoforge' );
			return;
		}
		if ( $depth >= self::MAX_DEPTH && array() !== $node['children'] ) {
			/* translators: %d: maximum depth. */
			$this->errors[] = "{$path}: " . sprintf( __( 'nested too deeply (the limit is %d levels)', 'nexoforge' ), self::MAX_DEPTH );
			return;
		}
		foreach ( $node['children'] as $i => $child ) {
			// A component reference holds the children of the module it stands for.
			$this->check_node( $child, "{$path}.children[{$i}]", null === $name ? '' : $effective, $depth + 1 );
		}
	}

	/**
	 * The module a node stands for: itself, or for a component reference the module named in its
	 * `blockName` attr ('' when that is missing or unknown).
	 *
	 * @param array<string,mixed> $node
	 */
	private function effective_name( string $name, array $node ): string {
		if ( ! in_array( $name, TreeSerializer::REFERENCES, true ) ) {
			return $name;
		}
		$block = is_array( $node['attrs'] ?? null ) ? ( $node['attrs']['blockName'] ?? null ) : null;
		return is_string( $block ) && isset( $this->modules[ $block ] ) && ! in_array( $block, TreeSerializer::REFERENCES, true ) ? $block : '';
	}

	/**
	 * A divi/global-layout points to a library layout (et_pb_layout post) by `globalModule`, and its
	 * children are the local children Divi swaps in for the layout's own (BlockParser::get_global_layout_content):
	 * Divi modules, so they must be ones the module named in `blockName` takes.
	 *
	 * @param array<string,mixed> $node
	 */
	private function check_layout_reference( array $node, string $path, string $effective ): void {
		$attrs = is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array();
		$id    = $attrs['globalModule'] ?? null;
		$id    = is_int( $id ) ? (string) $id : $id;
		// A reference the page already stores is kept as is (a Visual Builder page may point to a deleted layout).
		$stored = is_string( $id ) && in_array( $id, $this->stored_layouts, true );
		$post   = ! $stored && is_string( $id ) && ctype_digit( $id ) ? get_post( (int) $id ) : null;
		if ( $stored ) {
			// Accepted as stored.
		} elseif ( ! $post || 'et_pb_layout' !== $post->post_type || ! current_user_can( 'read_post', $post->ID ) ) {
			$this->errors[] = "{$path}.attrs.globalModule: " . __( 'globalModule must be the ID of an existing Divi Library layout you can read', 'nexoforge' );
		}
		if ( '' === $effective && is_array( $node['children'] ?? null ) && array() !== $node['children'] ) {
			$this->errors[] = "{$path}: " . __( 'a divi/global-layout with children needs attrs.blockName naming the Divi module it stands for', 'nexoforge' );
		}
	}

	/**
	 * A component reference may sit at the top level or inside any structural container (section,
	 * row, column… as Divi's converter writes them), whatever module it stands for; elsewhere it
	 * is checked as the module it stands for.
	 *
	 * @param string|null $parent null at the top level; '' when the parent is unknown (skip).
	 */
	private function check_placement( string $name, ?string $parent, string $path, string $effective ): void {
		if ( '' === $parent ) {
			return;
		}
		if ( in_array( $name, TreeSerializer::REFERENCES, true ) ) {
			if ( null === $parent || isset( self::STRUCTURE[ $parent ] ) ) {
				return;
			}
			if ( '' !== $effective ) {
				$name = $effective;
			}
		} elseif ( null === $parent ) {
			if ( 'divi/section' !== $name ) {
				/* translators: %s: module name. */
				$this->errors[] = "{$path}: " . sprintf( __( '%s cannot be at the top level (use divi/section)', 'nexoforge' ), $name );
			}
			return;
		}
		if ( null === $parent ) {
			return;
		}
		$allowed = $this->allowed_children( $parent );
		if ( in_array( $name, $allowed, true ) ) {
			return;
		}
		if ( array() === $allowed ) {
			/* translators: 1: module name, 2: parent module name. */
			$this->errors[] = "{$path}: " . sprintf( __( '%1$s cannot be inside %2$s (%2$s takes no child modules)', 'nexoforge' ), $name, $parent );
			return;
		}
		/* translators: 1: module name, 2: parent module name, 3: allowed module names. */
		$this->errors[] = "{$path}: " . sprintf( __( '%1$s cannot be inside %2$s (allowed: %3$s)', 'nexoforge' ), $name, $parent, $this->summarize( $allowed ) );
	}

	/**
	 * @return list<string>
	 */
	private function allowed_children( string $parent ): array {
		$meta     = $this->modules[ $parent ] ?? array( 'category' => '', 'children' => array() );
		$children = array_merge( $meta['children'], self::STRUCTURE[ $parent ] ?? array() );

		if ( 'divi/section' === $parent ) {
			$children = array_merge( $children, $this->names_in( array( 'fullwidth-module' ) ) );
		}
		if ( in_array( $parent, array( 'divi/column', 'divi/column-inner', 'divi/group' ), true ) ) {
			$children = array_merge( $children, $this->names_in( array( 'module' ) ) );
		}
		return array_values( array_unique( $children ) );
	}

	/**
	 * @param list<string> $categories
	 * @return list<string>
	 */
	private function names_in( array $categories ): array {
		$names = array();
		foreach ( $this->modules as $name => $meta ) {
			if ( in_array( $meta['category'], $categories, true ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * @param list<string> $names
	 */
	private function summarize( array $names ): string {
		return count( $names ) > 8 ? implode( ', ', array_slice( $names, 0, 8 ) ) . ', …' : implode( ', ', $names );
	}

	/**
	 * Rejects values Divi cannot render (null; an innerContent that is not a breakpoint
	 * map, which makes ModuleUtils::has_value throw a TypeError) and script-capable URL schemes.
	 *
	 * Null is accepted only inside the `localAttrs` of a divi/global-layout ($component): it is the
	 * one place where Divi's own save keeps explicit nulls (ModuleUtils::remove_empty_array_attributes
	 * strips them everywhere else; localAttrOverridePaths is a list of paths and never holds one), so
	 * a page saved by the Visual Builder carries them and must round-trip.
	 *
	 * @param array<mixed> $values
	 */
	private function check_values( array $values, string $path, bool $snapshot = false, bool $component = false ): void {
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				if ( $snapshot ) {
					continue;
				}
				$this->errors[] = "{$path}.{$key}: " . __( 'null is not allowed (omit the key)', 'nexoforge' );
			} elseif ( 'innerContent' === $key && ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) ) {
				$this->errors[] = "{$path}.{$key}: " . __( 'innerContent must be an object keyed by breakpoint, e.g. {"desktop":{"value":…}}', 'nexoforge' );
			} elseif ( ! $snapshot && 'gradient' === $key && is_array( $value ) && str_contains( $path, '.background.' ) ) {
				$this->check_gradient( $value, "{$path}.{$key}" );
				$this->check_values( $value, "{$path}.{$key}", $snapshot, $component );
			} elseif ( is_array( $value ) ) {
				$this->check_values( $value, "{$path}.{$key}", $snapshot || ( $component && 'localAttrs' === $key ) );
			} elseif ( $this->check_schemes && is_string( $value ) && preg_match( '/^[\s\x00-\x20]*(javascript|vbscript)\s*:/i', $value ) ) {
				$this->errors[] = "{$path}.{$key}: " . __( 'unsafe URL scheme', 'nexoforge' );
			}
		}
	}

	/**
	 * A background gradient Divi can draw (B18). GradientUtils::gradient_style_declaration() keeps a stop only when
	 * its position is a plain number ("0", "50", "12.5": the unit comes from gradient.length, default %) and its
	 * colour is not empty, and draws nothing with fewer than two kept stops. A stop like {"position":"0%"} is
	 * dropped silently, the gradient disappears and the section CSS becomes `background-image:url(…),!important`,
	 * which hides the background image too. A gradient switched off, or whose stops are a global gradient variable
	 * (a string) or are not sent (Divi's defaults apply), is not checked. A null `stops` is left to check_values(), which already
	 * reports it once as "null is not allowed (omit the key)".
	 *
	 * @param array<mixed> $gradient
	 */
	private function check_gradient( array $gradient, string $path ): void {
		if ( 'off' === ( $gradient['enabled'] ?? null ) || ! isset( $gradient['stops'] ) || is_string( $gradient['stops'] ) ) {
			return;
		}
		$stops = $gradient['stops'];
		if ( ! is_array( $stops ) || ( array() !== $stops && ! array_is_list( $stops ) ) || count( $stops ) < 2 ) {
			$this->errors[] = "{$path}.stops: " . __( 'a gradient needs at least 2 stops, e.g. [{"position":"0","color":"#000000"},{"position":"100","color":"#ffffff"}]', 'nexoforge' );
			return;
		}
		foreach ( $stops as $i => $stop ) {
			if ( ! is_array( $stop ) || array_is_list( $stop ) ) {
				$this->errors[] = "{$path}.stops.{$i}: " . __( 'a stop must be an object like {"position":"0","color":"#000000"}', 'nexoforge' );
				continue;
			}
			$position = $stop['position'] ?? null;
			if ( ! ( is_string( $position ) || is_int( $position ) || is_float( $position ) ) || '' === $position ) {
				$this->errors[] = "{$path}.stops.{$i}.position: " . __( 'a stop needs a position, a plain number such as "0" or "100"', 'nexoforge' );
			} elseif ( 1 !== preg_match( '/^-?(?:\d+|\d+\.\d+|\.\d+)$/', (string) $position ) ) {
				/* translators: %s: the stop position that was sent, e.g. 0%. */
				$this->errors[] = "{$path}.stops.{$i}.position: " . sprintf( __( '"%s" is not a valid stop position; use a plain number without a unit, e.g. "0" or "100" (the unit comes from gradient.length)', 'nexoforge' ), $position );
			}
			$color = $stop['color'] ?? null;
			if ( ! is_string( $color ) || '' === trim( $color ) ) {
				$this->errors[] = "{$path}.stops.{$i}.color: " . __( 'a stop needs a colour string such as "#000000" or "rgba(0,0,0,0.5)"', 'nexoforge' );
			} elseif ( 1 !== preg_match( '/^\s*\$variable\((?:(?!\)\$).)*\)\$\s*$/s', $color ) && 1 === preg_match( '/[;{}\\\\<>]/', $color ) ) {
				// safecss_filter_attr() drops the whole gradient declaration on CSS punctuation ("#000;"), and Divi strips tags.
				// A global colour ($variable({…})$, JSON braces) is resolved by Divi before that, so it is not checked here.
				$this->errors[] = "{$path}.stops.{$i}.color: " . __( 'a stop colour cannot contain ; { } \\ < or >; send only the colour, e.g. "#000000" or "rgba(0,0,0,0.5)"', 'nexoforge' );
			}
		}
	}
}
