<?php

namespace NexoForge\Access;

/**
 * The limited `nexoforge_ai` role. Never grants administrative capabilities.
 */
final class Role {

	public const SLUG           = 'nexoforge_ai';
	public const VERSION_OPTION = 'nexoforge_ai_role_version';

	/**
	 * Capabilities the AI user may ever have.
	 *
	 * @return string[]
	 */
	public static function capabilities(): array {
		$caps = array( 'read', 'upload_files' );
		foreach ( array( 'pages', 'posts' ) as $type ) {
			foreach ( array( 'edit', 'edit_others', 'edit_published', 'publish', 'delete', 'delete_others', 'delete_published' ) as $action ) {
				$caps[] = $action . '_' . $type;
			}
		}
		return $caps;
	}

	/**
	 * Capabilities removed while "require draft" is enabled.
	 *
	 * @return string[]
	 */
	public static function publish_capabilities(): array {
		return array( 'publish_pages', 'publish_posts' );
	}

	/**
	 * Creates or repairs the role when missing or when its caps differ. Idempotent.
	 */
	public function ensure(): void {
		$caps = array_fill_keys( self::capabilities(), true );
		$role = get_role( self::SLUG );

		$current = $role ? array_keys( array_filter( $role->capabilities ) ) : array();
		$target  = array_keys( $caps );
		sort( $current );
		sort( $target );

		$version = md5( implode( ',', $target ) );
		if ( $role && $current === $target && get_option( self::VERSION_OPTION ) === $version ) {
			return;
		}

		remove_role( self::SLUG );
		add_role( self::SLUG, __( 'NexoForge AI', 'nexoforge' ), $caps );
		update_option( self::VERSION_OPTION, $version );
	}
}
