<?php

namespace NexoForge\Content;

use WP_Error;
use WP_Post;
use WP_Post_Type;

/**
 * Looks up the pages, posts and Divi projects the AI may work on, always through the
 * WordPress meta capabilities of the current user (never bypassed).
 */
final class Posts {

	public const TYPES = array( 'page', 'post', 'project' );

	/**
	 * Divi 5 stores a layout as WordPress blocks nested in a divi/placeholder wrapper, so this
	 * opening comment in post_content marks Divi 5 markup (verified in docs/spike-divi5.md);
	 * Divi 4 and classic content never contain it.
	 */
	public const DIVI5_MARKER = '<!-- wp:divi/placeholder';

	public static function type_object( string $type ): ?WP_Post_Type {
		return in_array( $type, self::TYPES, true ) && post_type_exists( $type ) ? get_post_type_object( $type ) : null;
	}

	/**
	 * Whether the post is built with Divi 5 (builder flag or Divi 5 block markup).
	 */
	public static function is_divi5( WP_Post $post ): bool {
		return 'on' === get_post_meta( $post->ID, '_et_pb_use_divi_5', true ) || str_contains( $post->post_content, self::DIVI5_MARKER );
	}

	/**
	 * @return WP_Post|WP_Error
	 */
	public static function find( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post ) {
			/* translators: %d: post ID. */
			return new WP_Error( 'nexoforge_not_found', sprintf( __( 'No content found with ID %d.', 'nexoforge' ), $id ) );
		}
		if ( null === self::type_object( $post->post_type ) ) {
			/* translators: %d: post ID. */
			return new WP_Error( 'nexoforge_wrong_type', sprintf( __( 'Content %d is not a page, post or project.', 'nexoforge' ), $id ) );
		}
		return $post;
	}

	/**
	 * @return WP_Post|WP_Error
	 */
	public static function readable( int $id ) {
		$post = self::find( $id );
		if ( ! is_wp_error( $post ) && ! current_user_can( 'read_post', $post->ID ) ) {
			/* translators: %d: post ID. */
			return new WP_Error( 'nexoforge_forbidden', sprintf( __( 'You are not allowed to read content %d.', 'nexoforge' ), $id ) );
		}
		return $post;
	}

	/**
	 * @return WP_Post|WP_Error
	 */
	public static function editable( int $id ) {
		$post = self::find( $id );
		if ( ! is_wp_error( $post ) && ! current_user_can( 'edit_post', $post->ID ) ) {
			/* translators: %d: post ID. */
			return new WP_Error( 'nexoforge_forbidden', sprintf( __( 'You are not allowed to edit content %d.', 'nexoforge' ), $id ) );
		}
		return $post;
	}

	/**
	 * @return WP_Post|WP_Error
	 */
	public static function deletable( int $id ) {
		$post = self::find( $id );
		if ( ! is_wp_error( $post ) && ! current_user_can( 'delete_post', $post->ID ) ) {
			/* translators: %d: post ID. */
			return new WP_Error( 'nexoforge_forbidden', sprintf( __( 'You are not allowed to delete content %d.', 'nexoforge' ), $id ) );
		}
		return $post;
	}
}
