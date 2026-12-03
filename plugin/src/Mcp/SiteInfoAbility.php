<?php

namespace NexoForge\Mcp;

/**
 * Read-only ability that proves the MCP pipeline end to end.
 */
final class SiteInfoAbility {

	public const NAME = 'nexoforge/get-site-info';

	public function register(): void {
		wp_register_ability(
			self::NAME,
			array(
				'label'               => __( 'Get site info', 'nexoforge' ),
				'description'         => __( 'Returns basic information about the site: name, URL, WordPress, Divi and NexoForge versions, and the user the AI is acting as.', 'nexoforge' ),
				'category'            => Server::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'name'               => array( 'type' => 'string' ),
						'url'                => array( 'type' => 'string' ),
						'wordpress_version'  => array( 'type' => 'string' ),
						'divi_version'       => array( 'type' => array( 'string', 'null' ) ),
						'nexoforge_version'  => array( 'type' => 'string' ),
						'current_user_login' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => static fn() => current_user_can( 'read' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					// No meta.mcp.public / meta.public: that would expose the ability through the
					// adapter's default server (cookie-authenticated). Only our keyed server lists it.
				),
			)
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function execute(): array {
		$divi = wp_get_theme( 'Divi' );

		return array(
			'name'               => get_bloginfo( 'name' ),
			'url'                => home_url(),
			'wordpress_version'  => get_bloginfo( 'version' ),
			'divi_version'       => $divi->exists() ? (string) $divi->get( 'Version' ) : null,
			'nexoforge_version'  => NEXOFORGE_VERSION,
			'current_user_login' => wp_get_current_user()->user_login,
		);
	}
}
