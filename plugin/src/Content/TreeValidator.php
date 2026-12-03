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
	 * @return list<string> One message per problem (empty when valid).
	 */
	public function validate( $tree ): array {
		$this->errors = array();
		$this->nodes  = 0;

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

		$name = $node['name'] ?? null;
		if ( ! is_string( $name ) || '' === $name ) {
			$this->errors[] = "{$path}: " . __( 'missing node name', 'nexoforge' );
			$name           = null;
		} elseif ( ! isset( $this->modules[ $name ] ) ) {
			/* translators: %s: module name such as divi/foo. */
			$this->errors[] = "{$path}: " . sprintf( __( 'unknown module %s', 'nexoforge' ), $name );
			$name           = null;
		} else {
			$this->check_placement( $name, $parent, $path );
		}

		if ( array_key_exists( 'attrs', $node ) ) {
			if ( ! is_array( $node['attrs'] ) || ( array() !== $node['attrs'] && array_is_list( $node['attrs'] ) ) ) {
				$this->errors[] = "{$path}: " . __( 'attrs must be an object', 'nexoforge' );
			} else {
				$this->check_values( $node['attrs'], "{$path}.attrs" );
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
			$this->check_node( $child, "{$path}.children[{$i}]", $name ?? '', $depth + 1 );
		}
	}

	/**
	 * @param string|null $parent null at the top level; '' when the parent is unknown (skip).
	 */
	private function check_placement( string $name, ?string $parent, string $path ): void {
		// Component references: which module they stand for is in their `blockName` attr, so they
		// can sit wherever that module could (a whole section, a row, a module…) and hold local children.
		if ( '' === $parent || in_array( $parent, TreeSerializer::REFERENCES, true ) || in_array( $name, TreeSerializer::REFERENCES, true ) ) {
			return;
		}
		if ( null === $parent ) {
			if ( 'divi/section' !== $name ) {
				/* translators: %s: module name. */
				$this->errors[] = "{$path}: " . sprintf( __( '%s cannot be at the top level (use divi/section)', 'nexoforge' ), $name );
			}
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
	 * Null is accepted only inside a component snapshot (`localAttrs`): it is the one place where
	 * Divi's own save keeps explicit nulls (ModuleUtils::remove_empty_array_attributes strips them
	 * everywhere else), so a page saved by the Visual Builder carries them and must round-trip.
	 *
	 * @param array<mixed> $values
	 */
	private function check_values( array $values, string $path, bool $snapshot = false ): void {
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				if ( $snapshot ) {
					continue;
				}
				$this->errors[] = "{$path}.{$key}: " . __( 'null is not allowed (omit the key)', 'nexoforge' );
			} elseif ( 'innerContent' === $key && ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) ) {
				$this->errors[] = "{$path}.{$key}: " . __( 'innerContent must be an object keyed by breakpoint, e.g. {"desktop":{"value":…}}', 'nexoforge' );
			} elseif ( is_array( $value ) ) {
				$this->check_values( $value, "{$path}.{$key}", $snapshot || 'localAttrs' === $key );
			} elseif ( is_string( $value ) && preg_match( '/^[\s\x00-\x20]*(javascript|vbscript)\s*:/i', $value ) ) {
				$this->errors[] = "{$path}.{$key}: " . __( 'unsafe URL scheme', 'nexoforge' );
			}
		}
	}
}
