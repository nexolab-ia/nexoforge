<?php

namespace NexoForge\Divi;

use NexoForge\Mcp\Server;

/**
 * Read-only abilities that describe the site's Divi 5 design system and module schema.
 * Exposed only through the NexoForge MCP server (no meta.mcp.public).
 */
final class Abilities {

	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_abilities(): void {
		$this->add(
			'nexoforge/get-design-system',
			__( 'Get design system', 'nexoforge' ),
			__( 'Returns the site design system: global colors, global variables (fonts, numbers, colors, gradients, …) and module/group presets. Use these IDs and values instead of hard-coding styles.', 'nexoforge' ),
			array( $this, 'design_system' )
		);
		$this->add(
			'nexoforge/list-modules',
			__( 'List Divi modules', 'nexoforge' ),
			__( 'Lists every core Divi 5 module (name such as divi/text, title, description, category and allowed child modules).', 'nexoforge' ),
			array( $this, 'list_modules' ),
			array(
				'type'       => 'object',
				'properties' => array( 'modules' => array( 'type' => 'array' ) ),
			)
		);
		$this->add(
			'nexoforge/get-module-schema',
			__( 'Get module schema', 'nexoforge' ),
			__( 'Returns a compact schema for one Divi 5 module: content field paths, available design options and default attrs.', 'nexoforge' ),
			array( $this, 'module_schema' ),
			null,
			array(
				'type'                 => 'object',
				'properties'           => array(
					'name' => array(
						'type'        => 'string',
						'description' => __( 'Module name, e.g. divi/text.', 'nexoforge' ),
					),
				),
				'required'             => array( 'name' ),
				'additionalProperties' => false,
			)
		);
	}

	private function add( string $name, string $label, string $description, callable $callback, ?array $output = null, ?array $input = null ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => Server::CATEGORY,
			'execute_callback'    => $callback,
			'permission_callback' => static fn() => current_user_can( 'edit_pages' ),
			'meta'                => array(
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				// No meta.mcp.public: only the keyed NexoForge server may list these.
			),
		);
		if ( null !== $input ) {
			$args['input_schema'] = $input;
		}
		if ( null !== $output ) {
			$args['output_schema'] = $output;
		}
		wp_register_ability( $name, $args );
	}

	/**
	 * @return array<string,mixed>|\WP_Error
	 */
	public function design_system() {
		$gateway = new Gateway();
		$parts   = array(
			'colors'    => $gateway->global_colors(),
			'variables' => $gateway->global_variables(),
			'presets'   => $gateway->presets(),
		);
		foreach ( $parts as $part ) {
			if ( is_wp_error( $part ) ) {
				return $part;
			}
		}

		$variables = array_merge( array_fill_keys( array( 'fonts', 'numbers', 'colors', 'gradients', 'images', 'links', 'strings' ), array() ), $parts['variables'] );
		// Empty maps must stay JSON objects, not [].
		$parts['presets']['module'] = (object) $parts['presets']['module'];
		$parts['presets']['group']  = (object) $parts['presets']['group'];

		return array(
			'colors'    => $parts['colors'],
			'variables' => $variables,
			'presets'   => $parts['presets'],
		);
	}

	/**
	 * @return array{modules:list<array<string,mixed>>}|\WP_Error
	 */
	public function list_modules() {
		$modules = ( new Gateway() )->modules();
		return is_wp_error( $modules ) ? $modules : array( 'modules' => $modules );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public function module_schema( $input = array() ) {
		$schema = ( new Gateway() )->module_schema( (string) ( $input['name'] ?? '' ) );
		return is_wp_error( $schema ) ? $schema : SchemaCompactor::compact( $schema['metadata'], $schema['defaults'] );
	}
}
