<?php

namespace NexoForge\Skill;

use NexoForge\Mcp\Server;
use WP_Error;

/**
 * get-skill: serves the built-in Divi 5 skill (instructions for the AI) through the connector.
 * Read-only; exposed only through the NexoForge MCP server (no meta.mcp.public).
 */
final class Abilities {

	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_abilities(): void {
		wp_register_ability(
			'nexoforge/get-skill',
			array(
				'label'               => __( 'Get Divi 5 skill', 'nexoforge' ),
				'description'         => __( 'Returns the NexoForge Divi 5 skill: how to build valid, on-brand Divi 5 pages with these tools. Without a topic it lists the topics; with a topic it returns that guide as markdown. Read it before creating or changing content.', 'nexoforge' ),
				'category'            => Server::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'topic' => array(
							'type'        => 'string',
							'description' => __( 'Topic name from the index (for example workflow). Leave empty for the index.', 'nexoforge' ),
						),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'get_skill' ),
				'permission_callback' => static fn() => current_user_can( 'edit_pages' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					// No meta.mcp.public: only the keyed NexoForge server may list this.
				),
			)
		);
	}

	/**
	 * @param array<string,mixed>|null $input
	 * @return array<string,mixed>|WP_Error
	 */
	public function get_skill( $input = null ) {
		$library = new Library();
		$topic   = isset( $input['topic'] ) ? (string) $input['topic'] : '';

		if ( '' !== $topic ) {
			$markdown = $library->read( $topic );
			if ( null !== $markdown ) {
				return array(
					'topic'   => $topic,
					'content' => $markdown,
				);
			}
			return new WP_Error(
				'nexoforge_unknown_topic',
				sprintf(
					/* translators: 1: requested topic, 2: comma-separated topic names. */
					__( 'Unknown skill topic "%1$s". Available topics: %2$s.', 'nexoforge' ),
					$topic,
					implode( ', ', $library->names() )
				)
			);
		}

		return array(
			'topics' => $library->topics(),
			'hint'   => 'Start with the "workflow" topic, then "tree-format". Call this tool again with {"topic": "<name>"} to read one.',
		);
	}
}
