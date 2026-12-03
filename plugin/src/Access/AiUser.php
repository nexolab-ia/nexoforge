<?php

namespace NexoForge\Access;

/**
 * The dedicated AI user and the switches that limit what it can do.
 */
final class AiUser {

	public const LOGIN         = 'nexoforge-ai';
	public const USER_OPTION   = 'nexoforge_ai_user_id';
	public const ACCESS_OPTION = 'nexoforge_ai_access';
	public const DRAFT_OPTION  = 'nexoforge_require_draft';

	public function register(): void {
		add_filter( 'user_has_cap', array( $this, 'filter_capabilities' ), 99, 4 );
	}

	public function get_ai_user_id(): int {
		return (int) get_option( self::USER_OPTION, 0 );
	}

	public function is_ai_user( int $user_id ): bool {
		$stored = $this->get_ai_user_id();
		return $stored > 0 && $stored === $user_id;
	}

	/**
	 * Creates the AI user, or returns the existing one. Returns 0 on failure.
	 */
	public function create_ai_user(): int {
		( new Role() )->ensure();

		$existing = $this->get_ai_user_id();
		if ( $existing > 0 && get_userdata( $existing ) ) {
			return $existing;
		}

		$user = get_user_by( 'login', self::LOGIN );
		if ( $user ) {
			$user->set_role( Role::SLUG );
			update_option( self::USER_OPTION, $user->ID );
			return $user->ID;
		}

		$id = wp_insert_user(
			array(
				'user_login'   => self::LOGIN,
				'user_pass'    => wp_generate_password( 32, true, true ),
				'display_name' => __( 'NexoForge AI', 'nexoforge' ),
				'role'         => Role::SLUG,
			)
		);
		if ( is_wp_error( $id ) ) {
			return 0;
		}

		update_option( self::USER_OPTION, $id );
		return $id;
	}

	public function delete_ai_user(): void {
		$id = $this->get_ai_user_id();
		delete_option( self::USER_OPTION );
		if ( $id > 0 ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $id );
		}
	}

	/**
	 * Restricts the AI user to its role's capabilities, whatever else it was granted.
	 *
	 * Known limitation: "require draft" only removes publish_*. Editing an
	 * already-published post keeps it published (edit_published_* is kept on
	 * purpose). The future "proposal mode" must handle that case.
	 *
	 * @param array<string,bool> $allcaps Capabilities of the user.
	 * @param array              $caps    Required primitive capabilities.
	 * @param array              $args    Request arguments.
	 * @param \WP_User           $user    The user being checked.
	 * @return array<string,bool>
	 */
	public function filter_capabilities( $allcaps, $caps = array(), $args = array(), $user = null ) {
		if ( ! $user instanceof \WP_User || ! $this->is_ai_user( (int) $user->ID ) ) {
			return $allcaps;
		}

		if ( '0' === (string) get_option( self::ACCESS_OPTION, '1' ) ) {
			return array();
		}

		$allowed = Role::capabilities();
		if ( '1' === (string) get_option( self::DRAFT_OPTION, '0' ) ) {
			$allowed = array_diff( $allowed, Role::publish_capabilities() );
		}

		$result = array();
		foreach ( $allowed as $cap ) {
			if ( ! empty( $allcaps[ $cap ] ) ) {
				$result[ $cap ] = true;
			}
		}
		return $result;
	}
}
