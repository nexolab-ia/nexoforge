<?php
/**
 * Plugin Name:       NexoForge – AI connector for Divi 5
 * Description:       Connect your AI assistant (MCP) to your Divi 5 site: read your design system and build Divi 5 pages from the chat.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            NexoLabs
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nexoforge
 * Domain Path:       /languages
 *
 * Divi is a registered trademark of Elegant Themes, Inc. This plugin is not affiliated
 * with nor endorsed by Elegant Themes.
 */

defined( 'ABSPATH' ) || exit;

define( 'NEXOFORGE_VERSION', '0.1.0' );
define( 'NEXOFORGE_FILE', __FILE__ );
define( 'NEXOFORGE_DIR', __DIR__ );

if ( ! file_exists( __DIR__ . '/vendor/autoload_packages.php' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'NexoForge is missing its dependencies. Reinstall the plugin from a release package.', 'nexoforge' )
				. '</p></div>';
		}
	);
	return;
}

require_once __DIR__ . '/vendor/autoload_packages.php';

// Lifecycle hooks attach here, at load time and from the main file, so they exist before
// WordPress fires them on (de)activation.
register_activation_hook( __FILE__, array( \NexoForge\OAuth\Schema::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \NexoForge\OAuth\Schema::class, 'unschedule' ) );

\NexoForge\Plugin::instance()->boot();
