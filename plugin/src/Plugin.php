<?php

namespace NexoForge;

use NexoForge\Access\AiUser;
use NexoForge\Access\Role;
use NexoForge\Admin\Screen;
use NexoForge\Content\Abilities as ContentAbilities;
use NexoForge\Divi\Abilities;
use NexoForge\Mcp\Server;
use NexoForge\OAuth\Authorize;
use NexoForge\OAuth\Metadata;
use NexoForge\OAuth\Schema;
use NexoForge\OAuth\TokenEndpoint;
use NexoForge\Skill\Abilities as SkillAbilities;
use NexoForge\Snapshots\Snapshots;

/**
 * Plugin entry point: wires hooks for every NexoForge component.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	private bool $booted = false;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'init', array( $this, 'register_access' ) );
		( new AiUser() )->register();
		( new Abilities() )->register();
		( new ContentAbilities() )->register();
		( new Snapshots() )->register();
		( new SkillAbilities() )->register();
		( new Server() )->register();
		( new Metadata() )->register();
		( new Schema() )->register();
		( new Authorize() )->register();
		( new TokenEndpoint() )->register();
		register_activation_hook( NEXOFORGE_FILE, array( Schema::class, 'activate' ) );
		register_deactivation_hook( NEXOFORGE_FILE, array( Schema::class, 'unschedule' ) );
		( new Screen() )->register();
		add_action( 'admin_notices', array( $this, 'render_environment_notice' ) );
	}

	/**
	 * Registers (or repairs) the AI role.
	 */
	public function register_access(): void {
		( new Role() )->ensure();
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'nexoforge', false, dirname( plugin_basename( NEXOFORGE_FILE ) ) . '/languages' );
	}

	/**
	 * Warns administrators when the active theme is not Divi 5.
	 */
	public function render_environment_notice(): void {
		if ( Environment::is_divi5_active() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>'
			. esc_html__( 'NexoForge needs the Divi 5 theme (or a child theme of it) to be active.', 'nexoforge' )
			. '</p></div>';
	}
}
