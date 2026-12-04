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
		delete_option( 'nexoforge_ai_write_mode' );
	}

	private function ai_user_id(): int {
		$id = ( new AiUser() )->create_ai_user();
		$this->assertIsInt( $id );
		return $id;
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

	public function test_require_draft_removes_publishing_and_published_editing(): void {
		$id = $this->ai_user_id();
		update_option( 'nexoforge_require_draft', '1' );

		$this->assertFalse( user_can( $id, 'publish_pages' ) );
		$this->assertFalse( user_can( $id, 'publish_posts' ) );
		$this->assertTrue( user_can( $id, 'edit_pages' ) );
		$this->assertFalse( user_can( $id, 'edit_published_pages' ) );
		$this->assertFalse( user_can( $id, 'delete_published_posts' ) );

		wp_set_current_user( $id );
		$this->assertFalse( current_user_can( 'publish_pages' ) );
		$this->assertTrue( current_user_can( 'edit_pages' ) );
	}

	public function test_publishing_allowed_by_default(): void {
		$id = $this->ai_user_id();

		$this->assertTrue( user_can( $id, 'publish_pages' ) );
		$this->assertTrue( user_can( $id, 'publish_posts' ) );
	}

	public function test_plugin_boot_wires_role_registration_and_capability_filter(): void {
		global $wp_filter;

		$this->assertNotFalse( has_action( 'init', array( \NexoForge\Plugin::instance(), 'register_access' ) ) );
		$found = false;
		foreach ( $wp_filter['user_has_cap']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AiUser && 'filter_capabilities' === $callback['function'][1] ) {
					$found = true;
				}
			}
		}
		$this->assertTrue( $found, 'AiUser capability filter is registered on user_has_cap.' );
	}

	public function test_create_ai_user_does_not_adopt_unmarked_account(): void {
		$admin = self::factory()->user->create( array( 'user_login' => 'nexoforge-ai', 'role' => 'administrator' ) );

		$result = ( new AiUser() )->create_ai_user();

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_ai_login_taken', $result->get_error_code() );
		$this->assertSame( array( 'administrator' ), get_userdata( $admin )->roles );
		$this->assertSame( 0, ( new AiUser() )->get_ai_user_id() );
		$this->assertFalse( ( new AiUser() )->is_ai_user( $admin ) );
	}

	public function test_create_ai_user_readopts_marked_account(): void {
		$id = $this->ai_user_id();
		delete_option( 'nexoforge_ai_user_id' );

		$this->assertSame( $id, $this->ai_user_id() );
		$this->assertSame( $id, ( new AiUser() )->get_ai_user_id() );
		$this->assertSame( '1', get_user_meta( $id, '_nexoforge_ai_user', true ) );
	}

	public function test_delete_ai_user_reassigns_content(): void {
		$service = new AiUser();
		$id      = $this->ai_user_id();
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$page    = self::factory()->post->create( array( 'post_type' => 'page', 'post_author' => $id ) );

		$this->assertTrue( $service->delete_ai_user( $editor ) );

		$this->assertFalse( get_userdata( $id ) );
		$this->assertSame( 0, $service->get_ai_user_id() );
		$this->assertSame( $editor, (int) get_post( $page )->post_author );
	}

	public function test_delete_ai_user_rejects_invalid_reassign_target(): void {
		$service = new AiUser();
		$id      = $this->ai_user_id();

		foreach ( array( $id, 999999, 0 ) as $target ) {
			$result = $service->delete_ai_user( $target );
			$this->assertWPError( $result );
			$this->assertNotFalse( get_userdata( $id ) );
			$this->assertSame( $id, $service->get_ai_user_id() );
		}
	}

	/**
	 * @dataProvider disabled_access_values
	 * @param mixed $value Stored option value.
	 */
	public function test_access_fails_closed_on_odd_values( $value ): void {
		$id = $this->ai_user_id();
		update_option( 'nexoforge_ai_access', '1' ); // Ensure the option row exists so false is really stored.
		update_option( 'nexoforge_ai_access', $value );

		$this->assertFalse( user_can( $id, 'read' ) );
		$this->assertFalse( user_can( $id, 'edit_pages' ) );
	}

	public static function disabled_access_values(): array {
		return array(
			'zero'  => array( '0' ),
			'empty' => array( '' ),
			'off'   => array( 'off' ),
			'false' => array( false ),
			'no'    => array( 'no' ),
			'int'   => array( 0 ),
		);
	}

	/**
	 * @dataProvider draft_only_values
	 * @param mixed $value Stored option value.
	 */
	public function test_draft_only_fails_closed_on_odd_values( $value ): void {
		$id = $this->ai_user_id();
		update_option( 'nexoforge_require_draft', $value );

		$this->assertFalse( user_can( $id, 'publish_pages' ) );
	}

	public static function draft_only_values(): array {
		return array(
			'one'   => array( '1' ),
			'empty' => array( '' ),
			'on'    => array( 'on' ),
			'yes'   => array( 'yes' ),
		);
	}

	public function test_missing_options_use_defaults(): void {
		$id = $this->ai_user_id();

		$this->assertTrue( user_can( $id, 'edit_pages' ) );
		$this->assertTrue( user_can( $id, 'publish_pages' ) );
	}

	public function test_draft_only_limits_ai_to_unpublished_content(): void {
		$id        = $this->ai_user_id();
		$published = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_author' => $id ) );
		$draft     = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => $id ) );

		$this->assertTrue( user_can( $id, 'edit_post', $published ) );
		update_option( 'nexoforge_require_draft', '1' );

		$this->assertFalse( user_can( $id, 'edit_post', $published ) );
		$this->assertFalse( user_can( $id, 'delete_post', $published ) );
		$this->assertTrue( user_can( $id, 'edit_post', $draft ) );
		$this->assertTrue( user_can( $id, 'delete_post', $draft ) );
	}

	/** @group divi */
	public function test_divi_project_post_type_uses_post_capabilities(): void {
		$id   = $this->ai_user_id();
		$type = get_post_type_object( 'project' );

		$this->assertNotNull( $type, 'Divi registers the project post type.' );
		$this->assertSame( 'edit_posts', $type->cap->edit_posts );
		$this->assertSame( 'edit_others_posts', $type->cap->edit_others_posts );
		$this->assertSame( 'publish_posts', $type->cap->publish_posts );
		$this->assertTrue( user_can( $id, 'edit_posts' ) );

		$project = self::factory()->post->create( array( 'post_type' => 'project', 'post_status' => 'draft' ) );
		$this->assertTrue( user_can( $id, 'edit_post', $project ) );
		$this->assertTrue( user_can( $id, 'delete_post', $project ) );
	}

	/**
	 * @dataProvider forbidden_caps
	 */
	public function test_per_user_granted_dangerous_cap_stays_false( string $cap ): void {
		$id = $this->ai_user_id();
		get_userdata( $id )->add_cap( $cap );
		clean_user_cache( $id );

		$this->assertFalse( user_can( $id, $cap ) );
		$this->assertTrue( user_can( $id, 'edit_pages' ) );
	}

	public static function forbidden_caps(): array {
		return array(
			'manage_options'  => array( 'manage_options' ),
			'unfiltered_html' => array( 'unfiltered_html' ),
			'edit_users'      => array( 'edit_users' ),
			'activate_plugins' => array( 'activate_plugins' ),
		);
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
