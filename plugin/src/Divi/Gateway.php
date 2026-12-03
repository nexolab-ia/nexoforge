<?php

namespace NexoForge\Divi;

use WP_Error;

/**
 * The only place that touches Divi 5's internal ET\Builder\* classes. Those APIs change
 * between Divi releases, so every call is guarded and returns plain arrays (or a WP_Error
 * `nexoforge_divi_unavailable` when the API is missing).
 */
final class Gateway {

	private const CLASSES = array(
		'GlobalData'         => 'ET\Builder\Packages\GlobalData\GlobalData',
		'GlobalPreset'       => 'ET\Builder\Packages\GlobalData\GlobalPreset',
		'ModuleRegistration' => 'ET\Builder\Packages\ModuleLibrary\ModuleRegistration',
	);

	/** @var array<string,string> */
	private array $classes;

	/**
	 * @param array<string,string> $overrides Alias => class name (tests only).
	 */
	public function __construct( array $overrides = array() ) {
		$this->classes = array_merge( self::CLASSES, $overrides );
	}

	/**
	 * @return list<array{id:string,label:string,color:string,status:string}>|WP_Error
	 */
	public function global_colors() {
		$class = $this->require_api( 'GlobalData', 'get_global_colors' );
		if ( is_wp_error( $class ) ) {
			return $class;
		}

		$colors = array();
		foreach ( (array) $class::get_global_colors() as $id => $data ) {
			$data     = (array) $data;
			$colors[] = array(
				'id'     => (string) $id,
				'label'  => (string) ( $data['label'] ?? '' ),
				'color'  => (string) ( $data['color'] ?? '' ),
				'status' => (string) ( $data['status'] ?? '' ),
			);
		}
		return $colors;
	}

	/**
	 * @return array<string,list<array{id:string,label:string,value:string}>>|WP_Error Grouped by Divi type.
	 */
	public function global_variables() {
		$class = $this->require_api( 'GlobalData', 'get_global_variables' );
		if ( is_wp_error( $class ) ) {
			return $class;
		}

		$grouped = array();
		foreach ( (array) $class::get_global_variables() as $type => $items ) {
			$items = array_map( static fn( $item ) => (array) $item, (array) $items );
			uasort( $items, static fn( $a, $b ) => (int) ( $a['order'] ?? 0 ) <=> (int) ( $b['order'] ?? 0 ) );

			$grouped[ (string) $type ] = array();
			foreach ( $items as $id => $item ) {
				$grouped[ (string) $type ][] = array(
					'id'    => (string) ( $item['id'] ?? $id ),
					'label' => (string) ( $item['label'] ?? '' ),
					'value' => is_scalar( $item['value'] ?? null ) ? (string) $item['value'] : '',
				);
			}
		}
		return $grouped;
	}

	/**
	 * @return array{module:array<string,list<array>>,group:array<string,list<array>>}|WP_Error
	 */
	public function presets() {
		$class = $this->require_api( 'GlobalPreset', 'get_data' );
		if ( is_wp_error( $class ) ) {
			return $class;
		}

		$data   = (array) $class::get_data();
		$result = array( 'module' => array(), 'group' => array() );
		foreach ( array_keys( $result ) as $kind ) {
			foreach ( (array) ( $data[ $kind ] ?? array() ) as $name => $collection ) {
				$default = (string) ( $collection['default'] ?? '' );
				foreach ( (array) ( $collection['items'] ?? array() ) as $id => $item ) {
					$result[ $kind ][ (string) $name ][] = array(
						'id'        => (string) ( $item['id'] ?? $id ),
						'name'      => (string) ( $item['name'] ?? '' ),
						'isDefault' => '' !== $default && (string) ( $item['id'] ?? $id ) === $default,
					);
				}
			}
		}
		return $result;
	}

	/**
	 * @return list<array{name:string,title:string,description:string,category:string,children:list<string>}>|WP_Error
	 */
	public function modules() {
		$all = $this->core_modules();
		if ( is_wp_error( $all ) ) {
			return $all;
		}

		$modules = array();
		foreach ( $all as $meta ) {
			$modules[] = array(
				'name'        => (string) ( $meta['name'] ?? '' ),
				'title'       => (string) ( $meta['title'] ?? '' ),
				'description' => (string) ( $meta['description'] ?? '' ),
				'category'    => (string) ( $meta['category'] ?? '' ),
				'children'    => array_values( (array) ( $meta['childrenName'] ?? array() ) ),
			);
		}
		return $modules;
	}

	/**
	 * Version stamped into every block as builderVersion: the active Divi 5 version.
	 */
	public function version(): string {
		if ( defined( 'ET_BUILDER_VERSION' ) ) {
			return (string) ET_BUILDER_VERSION;
		}
		$theme = wp_get_theme( 'Divi' );
		return $theme->exists() ? (string) $theme->get( 'Version' ) : '';
	}

	/**
	 * Raw Divi metadata for one core module plus its default attrs; SchemaCompactor shrinks it.
	 *
	 * @return array{metadata:array<string,mixed>,defaults:array<string,mixed>}|WP_Error
	 */
	public function module_schema( string $name ) {
		$all = $this->core_modules();
		if ( is_wp_error( $all ) ) {
			return $all;
		}

		foreach ( $all as $meta ) {
			if ( ( $meta['name'] ?? '' ) === $name ) {
				$class = $this->classes['ModuleRegistration'];
				return array(
					'metadata' => $meta,
					'defaults' => method_exists( $class, 'get_default_attrs' ) ? (array) $class::get_default_attrs( $name ) : array(),
				);
			}
		}

		return new WP_Error(
			'nexoforge_unknown_module',
			/* translators: %s: Divi module name such as divi/text. */
			sprintf( __( 'Unknown Divi module "%s". Call nexoforge-list-modules to see the available names.', 'nexoforge' ), $name )
		);
	}

	/**
	 * @return list<array<string,mixed>>|WP_Error
	 */
	private function core_modules() {
		$class = $this->require_api( 'ModuleRegistration', 'get_all_core_modules_metadata' );
		return is_wp_error( $class ) ? $class : array_values( (array) $class::get_all_core_modules_metadata() );
	}

	/**
	 * @return string|WP_Error The class name when it and the method exist.
	 */
	private function require_api( string $alias, string $method ) {
		$class = $this->classes[ $alias ];
		if ( class_exists( $class ) && method_exists( $class, $method ) ) {
			return $class;
		}

		return new WP_Error(
			'nexoforge_divi_unavailable',
			__( 'The Divi 5 APIs NexoForge needs are not available. Make sure the Divi 5 theme is active.', 'nexoforge' )
		);
	}
}
