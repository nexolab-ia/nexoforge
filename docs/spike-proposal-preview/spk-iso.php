<?php
/**
 * THROWAWAY spike experiment (mu-plugin, never shipped): isolated render of a page with proposal
 * markup swapped in, without saving anything. Installed into the local container's
 * wp-content/mu-plugins for the experiment and removed afterwards.
 *
 * Markup comes from option spk_iso_markup_<ID>. Three ways to swap it in, selected by ?spk_mode=
 *
 *   swap           `the_posts` filter, nothing else (is_preview stays false)      -> POISONS Divi's CSS cache
 *   swap_preview   `the_posts` filter + WP_Query::is_preview forced true          -> isolated, but a hack
 *   the_preview    core's `the_preview` filter; the URL carries core's own ?preview=true, so WP sets
 *                  is_preview itself and only calls the filter for users with edit_post  -> recommended
 */
add_filter( 'the_posts', function ( $posts, $query ) {
	$mode = $_GET['spk_mode'] ?? '';
	if ( ! in_array( $mode, array( 'swap', 'swap_preview' ), true ) || ! $query->is_main_query() || empty( $_GET['spk_iso'] ) || ! $posts ) {
		return $posts;
	}
	$p = $posts[0];
	if ( ! wp_verify_nonce( $_GET['spk_iso'], 'spk_iso_' . $p->ID ) || ! current_user_can( 'edit_post', $p->ID ) ) {
		return $posts; // anonymous / no edit_post: live content, nothing swapped
	}
	$markup = get_option( 'spk_iso_markup_' . $p->ID );
	if ( ! is_string( $markup ) || '' === $markup ) {
		return $posts;
	}
	$p->post_content = $markup;
	if ( 'swap_preview' === $mode ) {
		$query->is_preview = true;
	}
	return $posts;
}, 5, 2 );

add_filter( 'the_preview', function ( $post ) {
	if ( 'the_preview' !== ( $_GET['spk_mode'] ?? '' ) || empty( $_GET['spk_iso'] ) || ! $post ) {
		return $post;
	}
	// WP already checked is_preview and edit_post before calling this filter; the nonce ties the URL to one proposal and one user.
	if ( ! wp_verify_nonce( $_GET['spk_iso'], 'spk_iso_' . $post->ID ) ) {
		wp_die( 'Invalid preview link.', 403 );
	}
	$markup = get_option( 'spk_iso_markup_' . $post->ID );
	if ( is_string( $markup ) && '' !== $markup ) {
		$post               = clone $post;
		$post->post_content = $markup;
	}
	return $post;
} );
