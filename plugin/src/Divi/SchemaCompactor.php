<?php

namespace NexoForge\Divi;

/**
 * Shrinks a Divi module's metadata to what an AI needs to write valid attrs: where each
 * content field lives, which design options exist and the default values. The selectors,
 * styleProps and UI-component plumbing are dropped.
 */
final class SchemaCompactor {

	public const VALUE_SHAPE = 'Every attr value is stored per breakpoint and state: {path}.desktop.value (also tablet / phone, and hover / sticky states), e.g. content.innerContent.desktop.value = "<p>Hello</p>".';

	/**
	 * @param array<string,mixed> $metadata Divi module metadata.
	 * @param array<string,mixed> $defaults Default attrs keyed by attribute group.
	 * @return array<string,mixed>
	 */
	public static function compact( array $metadata, array $defaults ): array {
		$attributes = array();
		foreach ( (array) ( $metadata['attributes'] ?? array() ) as $group => $definition ) {
			$settings = (array) ( $definition['settings'] ?? array() );
			$entry    = array(
				'type'    => (string) ( $definition['type'] ?? 'object' ),
				'fields'  => self::fields( (array) ( $settings['innerContent'] ?? array() ), (string) $group ),
				'options' => self::options( $settings, (string) $group ),
			);
			if ( ! empty( $defaults[ $group ] ) ) {
				$entry['defaults'] = $defaults[ $group ];
			}
			$attributes[ $group ] = $entry;
		}

		return array(
			'name'        => (string) ( $metadata['name'] ?? '' ),
			'title'       => (string) ( $metadata['title'] ?? '' ),
			'description' => (string) ( $metadata['description'] ?? '' ),
			'children'    => array_values( (array) ( $metadata['childrenName'] ?? array() ) ),
			'value_shape' => self::VALUE_SHAPE,
			'attributes'  => $attributes,
		);
	}

	/**
	 * Content fields: walks the innerContent settings tree for field items.
	 *
	 * @param array<string,mixed> $node
	 * @return list<array<string,string>>
	 */
	private static function fields( array $node, string $group ): array {
		$fields = array();
		if ( isset( $node['item'] ) && is_array( $node['item'] ) ) {
			$item  = $node['item'];
			$field = array(
				'path'  => (string) ( $item['attrName'] ?? $group . '.innerContent' ),
				'label' => (string) ( $item['label'] ?? '' ),
			);
			if ( isset( $item['subName'] ) ) {
				$field['sub_key'] = (string) $item['subName'];
			}
			if ( ! empty( $item['description'] ) ) {
				$field['description'] = (string) $item['description'];
			}
			if ( ! empty( $item['component']['name'] ) ) {
				$field['component'] = (string) $item['component']['name'];
			}
			$fields[] = $field;
		}
		foreach ( (array) ( $node['groups'] ?? array() ) as $child ) {
			$fields = array_merge( $fields, self::fields( (array) $child, $group ) );
		}
		return $fields;
	}

	/**
	 * Design / advanced option paths this group supports.
	 *
	 * @param array<string,mixed> $settings
	 * @return list<string>
	 */
	private static function options( array $settings, string $group ): array {
		$options = array();
		foreach ( array( 'decoration', 'advanced' ) as $tab ) {
			foreach ( array_keys( (array) ( $settings[ $tab ] ?? array() ) ) as $key ) {
				$options[] = "{$group}.{$tab}.{$key}";
			}
		}
		return $options;
	}
}
