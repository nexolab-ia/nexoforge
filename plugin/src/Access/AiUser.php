<?php

namespace NexoForge\Access;

/**
 * The dedicated AI user and the switches that limit what it can do.
 */
final class AiUser {

	public const LOGIN         = 'nexoforge-ai';
	public const USER_OPTION   = 'nexoforge_ai_user_id';
	public const ACCESS_OPTION = 'nexoforge_ai_access';
	/** The old drafts-only switch, superseded by WriteMode::OPTION; still read until WriteMode::migrate() has copied it. */
	public const DRAFT_OPTION  = 'nexoforge_require_draft';
	public const MARKER_META   = '_nexoforge_ai_user';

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
	 * Creates the AI user, or returns the existing one it created earlier.
	 *
	 * Never adopts an account it did not create.
	 *
	 * @return int|\WP_Error
	 */
	public function create_ai_user() {
		( new Role() )->ensure();

		$existing = $this->get_ai_user_id();
		if ( $existing > 0 && get_userdata( $existing ) ) {
			return $existing;
		}

		$user = get_user_by( 'login', self::LOGIN );
		if ( $user ) {
			if ( '1' !== (string) get_user_meta( $user->ID, self::MARKER_META, true ) ) {
				return new \WP_Error(
					'nexoforge_ai_login_taken',
					__( 'A user named "nexoforge-ai" already exists and was not created by NexoForge.', 'nexoforge' )
				);
			}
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
			return $id;
		}

		update_user_meta( $id, self::MARKER_META, '1' );
		update_option( self::USER_OPTION, $id );
		return $id;
	}

	/**
	 * Deletes the AI user, reassigning its content to another existing user.
	 *
	 * @return true|\WP_Error
	 */
	public function delete_ai_user( int $reassign_to ) {
		$id = $this->get_ai_user_id();
		if ( $id > 0 && ( $reassign_to === $id || $reassign_to <= 0 || ! get_userdata( $reassign_to ) ) ) {
			return new \WP_Error( 'nexoforge_invalid_reassign', __( 'Choose an existing user, other than the AI user, to receive its content.', 'nexoforge' ) );
		}

		if ( $id > 0 && get_userdata( $id ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			if ( ! wp_delete_user( $id, $reassign_to ) ) {
				return new \WP_Error( 'nexoforge_delete_failed', __( 'The AI user could not be deleted.', 'nexoforge' ) );
			}
		}

		delete_option( self::USER_OPTION );
		return true;
	}

	/**
	 * Restricts the AI user to its role's capabilities, whatever else it was granted.
	 *
	 * Fails closed: access is on only when the option is exactly '1' (default), and the AI keeps its
	 * publishing capabilities only in the `direct` write mode (an unknown mode is `proposals`).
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

		if ( '1' !== (string) get_option( self::ACCESS_OPTION, '1' ) ) {
			return array();
		}

		$allowed = Role::capabilities();
		// Drafts and proposals are equally strict through WordPress: proposals never write directly.
		if ( ( new WriteMode() )->restricts_publishing() ) {
			$allowed = array_diff( $allowed, Role::draft_only_removed_capabilities() );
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
