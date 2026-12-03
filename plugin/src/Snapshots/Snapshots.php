<?php

namespace NexoForge\Snapshots;

use NexoForge\Access\AiUser;
use WP_Error;
use WP_Post;

/**
 * Snapshots of a post's title, content, status and Divi (_et_pb_*) meta, taken before every
 * AI change. They live in a private custom post type: no UI, no REST, not queryable, and
 * no capability grants editing it, so only this class reads or writes them.
 */
final class Snapshots {

	public const POST_TYPE   = 'nexoforge_snapshot';
	public const KEEP        = 20;
	public const STATUS_META = '_nexoforge_snapshot_status';
	public const ET_META     = '_nexoforge_et_pb_meta';
	public const REASON_META = '_nexoforge_snapshot_reason';
	public const PINNED_META = '_nexoforge_pinned';
	/** Set on the target post once its first snapshot exists, so the origin is pinned only once. */
	public const ORIGIN_META = '_nexoforge_origin_snapshotted';
	private const ET_PREFIX  = '_et_pb_';

	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'before_delete_post', array( $this, 'delete_for_post' ), 10, 2 );
		( new Abilities() )->register();
	}

	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'               => __( 'NexoForge snapshots', 'nexoforge' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'query_var'           => false,
				'rewrite'             => false,
				'has_archive'         => false,
				'can_export'          => false,
				'supports'            => array( 'title', 'editor', 'author' ),
				'capabilities'        => array_fill_keys(
					array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'delete_posts', 'publish_posts', 'read_private_posts', 'create_posts' ),
					'do_not_allow'
				),
			)
		);
	}

	/**
	 * Stores a snapshot of the post as it is now (author: the acting user) and prunes old ones.
	 *
	 * @param int $protect_id Snapshot that pruning must keep (the one a rollback is about to restore).
	 * @return int|WP_Error Snapshot ID.
	 */
	public function take( int $post_id, string $reason, int $protect_id = 0 ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'nexoforge_snapshot_failed', __( 'The content to snapshot does not exist.', 'nexoforge' ) );
		}

		$id = self::without_kses(
			static fn() => wp_insert_post(
				wp_slash(
					array(
						'post_type'    => self::POST_TYPE,
						'post_status'  => 'publish',
						'post_parent'  => $post->ID,
						'post_author'  => get_current_user_id(),
						'post_title'   => $post->post_title,
						'post_content' => $post->post_content,
					)
				),
				true
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		update_post_meta( $id, self::STATUS_META, $post->post_status );
		update_post_meta( $id, self::REASON_META, $reason );
		update_post_meta( $id, self::ET_META, wp_slash( self::et_meta( $post->ID ) ) );
		// The first snapshot of a post that was not written by the AI is the human original:
		// pinned, so it is never pruned and never counts toward KEEP.
		if ( '1' !== (string) get_post_meta( $post->ID, self::ORIGIN_META, true ) ) {
			update_post_meta( $post->ID, self::ORIGIN_META, '1' );
			if ( ! ( new AiUser() )->is_ai_user( (int) $post->post_author ) ) {
				update_post_meta( $id, self::PINNED_META, '1' );
			}
		}
		$this->prune( $post->ID, $protect_id );
		return (int) $id;
	}

	public function is_pinned( int $snapshot_id ): bool {
		return '1' === (string) get_post_meta( $snapshot_id, self::PINNED_META, true );
	}

	/**
	 * Newest first: at most KEEP regular snapshots plus the pinned origin (the oldest).
	 *
	 * @return list<WP_Post>
	 */
	public function for_post( int $post_id ): array {
		return get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_parent'      => $post_id,
				'post_status'      => 'any',
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'suppress_filters' => true,
			)
		);
	}

	public function get( int $snapshot_id ): ?WP_Post {
		$post = $snapshot_id > 0 ? get_post( $snapshot_id ) : null;
		return $post && self::POST_TYPE === $post->post_type ? $post : null;
	}

	/**
	 * The full rollback sequence shared by the MCP ability and the admin screen: pick the status
	 * the current user may set, snapshot the current state (so the rollback can be undone), then
	 * restore.
	 *
	 * @return array{id:int,downgraded:string}|WP_Error `downgraded` is the original status when
	 *         the content had to be restored as a draft, otherwise ''.
	 */
	public function rollback_to( WP_Post $snapshot ) {
		$status     = (string) get_post_meta( $snapshot->ID, self::STATUS_META, true );
		$downgraded = '';
		if ( ! in_array( $status, array( 'draft', 'pending' ), true ) ) {
			$type        = get_post_type_object( (string) get_post_type( $snapshot->post_parent ) );
			$can_publish = $type && current_user_can( $type->cap->publish_posts );
			if ( ! $can_publish || ! in_array( $status, array( 'publish', 'private' ), true ) ) {
				$downgraded = '' !== $status ? $status : 'unknown';
				$status     = 'draft';
			}
		}

		$taken = $this->take( $snapshot->post_parent, 'rollback', $snapshot->ID );
		if ( is_wp_error( $taken ) ) {
			return $taken;
		}
		$restored = $this->restore( $snapshot, $status );
		if ( is_wp_error( $restored ) ) {
			return $restored;
		}
		return array(
			'id'         => $restored,
			'downgraded' => $downgraded,
		);
	}

	/**
	 * Explains why rollback_to() restored a draft; '' when nothing was downgraded.
	 */
	public static function downgrade_note( string $downgraded ): string {
		if ( '' === $downgraded ) {
			return '';
		}
		if ( in_array( $downgraded, array( 'publish', 'private', 'future' ), true ) ) {
			return __( 'The snapshot was published but the AI user can only save drafts on this site, so the content was restored as a draft.', 'nexoforge' );
		}
		if ( 'trash' === $downgraded ) {
			return __( 'The snapshot was in the trash, so the content was restored as a draft.', 'nexoforge' );
		}
		return __( 'The snapshot has no usable status, so the content was restored as a draft.', 'nexoforge' );
	}

	/**
	 * Puts the parent post back as the snapshot recorded it. Content is written without kses
	 * on purpose: it is a byte-exact copy of content that was already on the site, and the AI
	 * cannot write snapshots itself.
	 *
	 * @param string $status Status to restore (already adjusted to what the user may set).
	 * @return int|WP_Error Parent ID.
	 */
	public function restore( WP_Post $snapshot, string $status ) {
		$parent = (int) $snapshot->post_parent;
		if ( 'trash' === get_post_status( $parent ) ) {
			wp_untrash_post( $parent );
		}

		$result = self::without_kses(
			static fn() => wp_update_post(
				wp_slash(
					array(
						'ID'           => $parent,
						'post_title'   => $snapshot->post_title,
						'post_content' => $snapshot->post_content,
						'post_status'  => $status,
					)
				),
				true
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		foreach ( array_keys( self::et_meta( $parent ) ) as $key ) {
			delete_post_meta( $parent, $key );
		}
		foreach ( (array) get_post_meta( $snapshot->ID, self::ET_META, true ) as $key => $values ) {
			foreach ( (array) $values as $value ) {
				add_post_meta( $parent, $key, wp_slash( $value ) );
			}
		}
		return $parent;
	}

	/**
	 * Permanently deleting a post also deletes its snapshots.
	 */
	public function delete_for_post( int $post_id, ?WP_Post $post = null ): void {
		if ( $post && self::POST_TYPE === $post->post_type ) {
			return;
		}
		foreach ( get_posts( array( 'post_type' => self::POST_TYPE, 'post_parent' => $post_id, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true ) ) as $id ) {
			wp_delete_post( $id, true );
		}
	}

	private function prune( int $post_id, int $protect_id = 0 ): void {
		$old = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_parent'      => $post_id,
				'post_status'      => 'any',
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		// Newest first; everything past KEEP goes (WP_Query ignores offset when unpaged).
		// The protected snapshot never counts and is never deleted.
		$old = array_values(
			array_filter(
				array_diff( array_map( 'intval', $old ), array( $protect_id ) ),
				fn( int $id ) => ! $this->is_pinned( $id )
			)
		);
		// Only a regular protected snapshot takes one of the KEEP places; the pinned original never does.
		$keep = $protect_id > 0 && ! $this->is_pinned( $protect_id ) ? self::KEEP - 1 : self::KEEP;
		foreach ( array_slice( $old, $keep ) as $id ) {
			wp_delete_post( $id, true );
		}
	}

	/**
	 * @return array<string,list<mixed>> Every _et_pb_* meta key with its values.
	 */
	private static function et_meta( int $post_id ): array {
		$meta = array();
		foreach ( array_keys( (array) get_post_meta( $post_id ) ) as $key ) {
			if ( str_starts_with( (string) $key, self::ET_PREFIX ) ) {
				$meta[ $key ] = get_post_meta( $post_id, $key, false );
			}
		}
		return $meta;
	}

	/**
	 * Runs a callback with the kses content filters off (they are on for users without unfiltered_html).
	 *
	 * @return mixed
	 */
	private static function without_kses( callable $callback ) {
		$had = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $had ) {
			kses_remove_filters();
		}
		try {
			return $callback();
		} finally {
			if ( $had ) {
				kses_init_filters();
			}
		}
	}
}
