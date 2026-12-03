<?php

namespace NexoForge\Tests\Integration\Access;

use NexoForge\Access\AiUser;
use NexoForge\Access\Role;
use WP_UnitTestCase;

final class AiAccessTest extends WP_UnitTestCase {

	private const EXPECTED_CAPS = array(
		'read',
		'edit_pages',
		'edit_others_pages',
		'edit_published_pages',
		'publish_pages',
		'delete_pages',
		'delete_others_pages',
		'delete_published_pages',
		'edit_posts',
		'edit_others_posts',
		'edit_published_posts',
		'publish_posts',
		'delete_posts',
		'delete_others_posts',
		'delete_published_posts',
		'upload_files',
	);

	private const DENIED_CAPS = array( 'manage_options', 'edit_theme_options', 'unfiltered_html', 'activate_plugins', 'install_plugins', 'edit_users', 'list_users', 'edit_files' );

	public function set_up(): void {
		parent::set_up();
		( new Role() )->ensure();
		delete_option( 'nexoforge_ai_access' );
		delete_option( 'nexoforge_require_draft' );
	}

	private function ai_user_id(): int {
		return ( new AiUser() )->create_ai_user();
	}

	public function test_role_has_exact_capability_set(): void {
		$role = get_role( 'nexoforge_ai' );

		$this->assertNotNull( $role );
		$caps = array_keys( array_filter( $role->capabilities ) );
		sort( $caps );
		$expected = self::EXPECTED_CAPS;
		sort( $expected );
		$this->assertSame( $expected, $caps );
		$this->assertSame( 'NexoForge AI', wp_roles()->role_names['nexoforge_ai'] );
	}

	public function test_role_is_repaired_when_capabilities_drift(): void {
		get_role( 'nexoforge_ai' )->add_cap( 'manage_options' );

		( new Role() )->ensure();

		$this->assertArrayNotHasKey( 'manage_options', get_role( 'nexoforge_ai' )->capabilities );
		$this->assertArrayHasKey( 'edit_pages', get_role( 'nexoforge_ai' )->capabilities );
	}

	public function test_create_ai_user_is_idempotent_with_only_the_ai_role(): void {
		$first  = $this->ai_user_id();
		$second = $this->ai_user_id();

		$this->assertGreaterThan( 0, $first );
		$this->assertSame( $first, $second );
		$user = get_userdata( $first );
		$this->assertSame( 'nexoforge-ai', $user->user_login );
		$this->assertSame( array( 'nexoforge_ai' ), $user->roles );
		$service = new AiUser();
		$this->assertSame( $first, $service->get_ai_user_id() );
		$this->assertSame( $first, (int) get_option( 'nexoforge_ai_user_id' ) );
		$this->assertTrue( $service->is_ai_user( $first ) );
		$this->assertFalse( $service->is_ai_user( self::factory()->user->create() ) );
	}

	public function test_ai_user_effective_caps_equal_role_caps_and_deny_sensitive(): void {
		$id = $this->ai_user_id();

		foreach ( self::EXPECTED_CAPS as $cap ) {
			$this->assertTrue( user_can( $id, $cap ), $cap );
		}
		foreach ( self::DENIED_CAPS as $cap ) {
			$this->assertFalse( user_can( $id, $cap ), $cap );
		}
		$extra = array_diff( array_keys( array_filter( get_userdata( $id )->allcaps ) ), self::EXPECTED_CAPS, array( 'nexoforge_ai' ) );
		$this->assertSame( array(), array_values( $extra ) );
	}

	public function test_ai_user_given_administrator_still_cannot_escalate(): void {
		$id = $this->ai_user_id();
		get_userdata( $id )->add_role( 'administrator' );

		$this->assertFalse( user_can( $id, 'manage_options' ) );
		$this->assertFalse( user_can( $id, 'unfiltered_html' ) );
		$this->assertTrue( user_can( $id, 'edit_pages' ) );
	}

	public function test_switch_off_removes_every_capability(): void {
		$id = $this->ai_user_id();
		update_option( 'nexoforge_ai_access', '0' );

		$this->assertFalse( user_can( $id, 'read' ) );
		$this->assertFalse( user_can( $id, 'edit_pages' ) );
		$this->assertFalse( user_can( $id, 'upload_files' ) );

		update_option( 'nexoforge_ai_access', '1' );
		$this->assertTrue( user_can( $id, 'edit_pages' ) );
	}

	public function test_require_draft_removes_only_publishing(): void {
		$id = $this->ai_user_id();
		update_option( 'nexoforge_require_draft', '1' );

		$this->assertFalse( user_can( $id, 'publish_pages' ) );
		$this->assertFalse( user_can( $id, 'publish_posts' ) );
		$this->assertTrue( user_can( $id, 'edit_pages' ) );
		$this->assertTrue( user_can( $id, 'edit_published_pages' ) );

		wp_set_current_user( $id );
		$this->assertFalse( current_user_can( 'publish_pages' ) );
		$this->assertTrue( current_user_can( 'edit_pages' ) );
	}

	public function test_publishing_allowed_by_default(): void {
		$id = $this->ai_user_id();

		$this->assertTrue( user_can( $id, 'publish_pages' ) );
		$this->assertTrue( user_can( $id, 'publish_posts' ) );
	}

	public function test_plugin_boot_wires_role_and_capability_filter(): void {
		$this->assertNotFalse( has_action( 'init', array( \NexoForge\Plugin::instance(), 'register_access' ) ) );
	}

	public function test_delete_ai_user_removes_user_and_option(): void {
		$service = new AiUser();
		$id      = $service->create_ai_user();

		$service->delete_ai_user();

		$this->assertFalse( get_userdata( $id ) );
		$this->assertSame( 0, $service->get_ai_user_id() );
		$this->assertFalse( $service->is_ai_user( $id ) );
	}

	/**
	 * @dataProvider human_roles
	 */
	public function test_human_users_unaffected_by_switches( string $role ): void {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		$this->ai_user_id();
		$before = get_userdata( $id )->allcaps;

		update_option( 'nexoforge_ai_access', '0' );
		update_option( 'nexoforge_require_draft', '1' );

		$this->assertTrue( user_can( $id, 'read' ) );
		$this->assertTrue( user_can( $id, 'publish_pages' ) );
		$this->assertTrue( user_can( $id, 'edit_pages' ) );
		$this->assertSame( 'administrator' === $role, user_can( $id, 'manage_options' ) );
		$this->assertSame( $before, get_userdata( $id )->allcaps );
	}

	public static function human_roles(): array {
		return array(
			'editor'        => array( 'editor' ),
			'administrator' => array( 'administrator' ),
		);
	}
}
