<?php

namespace NexoForge\Tests\Integration\Access;

use NexoForge\Access\AiUser;
use NexoForge\Access\Role;
use NexoForge\Access\WriteMode;
use NexoForge\Plugin;
use WP_UnitTestCase;

/** S5.1: direct / drafts / proposals replaces the drafts-only switch. */
final class WriteModeTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new Role() )->ensure();
		delete_option( AiUser::ACCESS_OPTION );
		delete_option( AiUser::DRAFT_OPTION );
		delete_option( WriteMode::OPTION );
	}

	private function ai_id(): int {
		$id = ( new AiUser() )->create_ai_user();
		$this->assertIsInt( $id );
		return $id;
	}

	public function test_the_option_name_and_levels(): void {
		$this->assertSame( 'nexoforge_ai_write_mode', WriteMode::OPTION );
		$this->assertSame( array( 'direct', 'drafts', 'proposals' ), WriteMode::values() );
	}

	public function test_nothing_stored_means_direct_like_before(): void {
		$this->assertSame( 'direct', ( new WriteMode() )->current() );
	}

	/** @dataProvider legacy_values */
	public function test_the_old_draft_only_option_is_read_until_it_is_migrated( $legacy, string $expected ): void {
		update_option( AiUser::DRAFT_OPTION, $legacy );

		$this->assertSame( $expected, ( new WriteMode() )->current() );
		$this->assertFalse( get_option( WriteMode::OPTION, false ), 'reading does not write' );
	}

	public static function legacy_values(): array {
		return array(
			'off'            => array( '0', 'direct' ),
			'on'             => array( '1', 'drafts' ),
			'odd (fails closed like before)' => array( 'on', 'drafts' ),
			'empty'          => array( '', 'drafts' ),
		);
	}

	public function test_migration_stores_the_new_option_and_keeps_the_old_one(): void {
		update_option( AiUser::DRAFT_OPTION, '1' );

		( new WriteMode() )->migrate();

		$this->assertSame( 'drafts', get_option( WriteMode::OPTION ) );
		$this->assertSame( '1', get_option( AiUser::DRAFT_OPTION ), 'nothing is lost' );
	}

	public function test_migration_of_a_site_without_draft_only_stores_direct(): void {
		( new WriteMode() )->migrate();
		$this->assertSame( 'direct', get_option( WriteMode::OPTION ) );

		delete_option( WriteMode::OPTION );
		update_option( AiUser::DRAFT_OPTION, '0' );
		( new WriteMode() )->migrate();
		$this->assertSame( 'direct', get_option( WriteMode::OPTION ) );
	}

	public function test_migration_never_overwrites_a_stored_mode_and_is_idempotent(): void {
		update_option( WriteMode::OPTION, 'proposals' );
		update_option( AiUser::DRAFT_OPTION, '0' );

		( new WriteMode() )->migrate();
		( new WriteMode() )->migrate();

		$this->assertSame( 'proposals', get_option( WriteMode::OPTION ) );
	}

	public function test_the_plugin_migrates_on_load(): void {
		update_option( AiUser::DRAFT_OPTION, '1' );

		Plugin::instance()->register_access();

		$this->assertSame( 'drafts', get_option( WriteMode::OPTION ) );
	}

	public function test_the_old_draft_only_option_can_only_make_direct_stricter(): void {
		// Set out of band (WP-CLI, config management) after the upgrade: drafts-only still applies.
		update_option( WriteMode::OPTION, 'direct' );
		update_option( AiUser::DRAFT_OPTION, '1' );
		$this->assertSame( 'drafts', ( new WriteMode() )->current() );
		$this->assertFalse( user_can( $this->ai_id(), 'publish_pages' ) );

		// It never loosens a stricter stored level.
		update_option( WriteMode::OPTION, 'proposals' );
		update_option( AiUser::DRAFT_OPTION, '0' );
		$this->assertSame( 'proposals', ( new WriteMode() )->current() );
	}

	public function test_choosing_a_level_keeps_the_old_option_in_step(): void {
		update_option( AiUser::DRAFT_OPTION, '1' );
		$mode = new WriteMode();

		$this->assertTrue( $mode->set( 'direct' ) );
		$this->assertSame( '0', get_option( AiUser::DRAFT_OPTION ) );
		$this->assertSame( 'direct', $mode->current() );
		$this->assertTrue( user_can( $this->ai_id(), 'publish_pages' ) );

		$this->assertTrue( $mode->set( 'proposals' ) );
		$this->assertSame( '1', get_option( AiUser::DRAFT_OPTION ) );
		$this->assertTrue( $mode->set( 'direct' ) );
		$this->assertSame( '0', get_option( AiUser::DRAFT_OPTION ) );
		$this->assertTrue( $mode->set( 'drafts' ) );
		$this->assertSame( '1', get_option( AiUser::DRAFT_OPTION ), 'drafts writes the old option itself' );
	}

	/** @dataProvider unknown_values */
	public function test_unknown_values_fail_closed_to_proposals( $value ): void {
		update_option( WriteMode::OPTION, $value );
		$id = $this->ai_id();

		$this->assertSame( 'proposals', ( new WriteMode() )->current() );
		$this->assertFalse( user_can( $id, 'publish_pages' ) );
		$this->assertFalse( user_can( $id, 'edit_published_pages' ) );
	}

	public static function unknown_values(): array {
		return array(
			'empty'      => array( '' ),
			'other word' => array( 'all' ),
			'case'       => array( 'DRAFTS' ),
			'padded'     => array( ' direct' ),
			'number'     => array( 0 ),
			'one'        => array( '1' ),
			'array'      => array( array( 'direct' ) ),
		);
	}

	public function test_set_stores_only_known_levels(): void {
		$mode = new WriteMode();

		foreach ( WriteMode::values() as $value ) {
			$this->assertTrue( $mode->set( $value ) );
			$this->assertSame( $value, get_option( WriteMode::OPTION ) );
			$this->assertSame( $value, $mode->current() );
		}
		$this->assertFalse( $mode->set( 'everything' ) );
		$this->assertFalse( $mode->set( '' ) );
		$this->assertSame( 'proposals', get_option( WriteMode::OPTION ), 'unchanged' );
	}

	private function caps( int $id ): array {
		$caps = array();
		foreach ( Role::capabilities() as $cap ) {
			$caps[ $cap ] = user_can( $id, $cap );
		}
		return $caps;
	}

	public function test_direct_keeps_every_capability_of_the_role(): void {
		update_option( WriteMode::OPTION, 'direct' );
		$id = $this->ai_id();

		$this->assertSame( array( true ), array_values( array_unique( $this->caps( $id ) ) ) );
		$published = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_author' => $id ) );
		$this->assertTrue( user_can( $id, 'edit_post', $published ) );
	}

	public function test_drafts_removes_exactly_the_publishing_capabilities(): void {
		update_option( WriteMode::OPTION, 'drafts' );
		$id        = $this->ai_id();
		$published = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_author' => $id ) );
		$draft     = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_author' => $id ) );

		$removed = array_keys( array_filter( $this->caps( $id ), static fn( $has ) => ! $has ) );
		sort( $removed );
		$expected = Role::draft_only_removed_capabilities();
		sort( $expected );
		$this->assertSame( $expected, $removed );
		$this->assertFalse( user_can( $id, 'edit_post', $published ) );
		$this->assertFalse( user_can( $id, 'delete_post', $published ) );
		$this->assertTrue( user_can( $id, 'edit_post', $draft ) );
	}

	public function test_proposals_is_as_strict_as_drafts_through_wordpress(): void {
		$id = $this->ai_id();
		update_option( WriteMode::OPTION, 'drafts' );
		$drafts = $this->caps( $id );
		update_option( WriteMode::OPTION, 'proposals' );
		$proposals = $this->caps( $id );
		$published = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_author' => $id ) );
		$post_pub  = self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => $id ) );

		$this->assertSame( $drafts, $proposals );
		$this->assertFalse( user_can( $id, 'publish_pages' ) );
		$this->assertFalse( user_can( $id, 'publish_posts' ) );
		$this->assertFalse( user_can( $id, 'edit_post', $published ) );
		$this->assertFalse( user_can( $id, 'delete_post', $published ) );
		$this->assertFalse( user_can( $id, 'edit_post', $post_pub ) );
		$this->assertTrue( user_can( $id, 'upload_files' ) );
		$this->assertTrue( user_can( $id, 'edit_pages' ), 'it can still prepare proposals' );
	}

	public function test_access_off_still_removes_everything_in_every_mode(): void {
		$id = $this->ai_id();
		update_option( AiUser::ACCESS_OPTION, '0' );
		foreach ( WriteMode::values() as $value ) {
			update_option( WriteMode::OPTION, $value );
			$this->assertSame( array( false ), array_values( array_unique( $this->caps( $id ) ) ), $value );
		}
	}

	public function test_the_mode_never_limits_other_users(): void {
		update_option( WriteMode::OPTION, 'proposals' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->ai_id();

		$this->assertTrue( user_can( $admin, 'publish_pages' ) );
		$this->assertTrue( user_can( $admin, 'manage_options' ) );
	}

	public function test_proposals_are_active_only_for_the_ai_user_in_proposals_mode(): void {
		$ai    = $this->ai_id();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$mode  = new WriteMode();

		foreach ( array( 'direct', 'drafts' ) as $value ) {
			update_option( WriteMode::OPTION, $value );
			wp_set_current_user( $ai );
			$this->assertFalse( $mode->proposals_active(), $value );
		}
		update_option( WriteMode::OPTION, 'proposals' );
		wp_set_current_user( $ai );
		$this->assertTrue( $mode->proposals_active() );
		wp_set_current_user( $admin );
		$this->assertFalse( $mode->proposals_active() );
		wp_set_current_user( 0 );
		$this->assertFalse( $mode->proposals_active() );
	}
}
