<?php

namespace NexoForge\Proposals;

use NexoForge\Admin\ProposalsScreen;
use NexoForge\Content\ContentPipeline;
use NexoForge\Content\Posts;
use NexoForge\Content\PreparedContent;
use NexoForge\Content\TreeValidator;
use WP_Error;
use WP_Post;

/**
 * Proposals: changes the AI prepared in proposals mode, waiting for a person (S5.2).
 *
 * They live in a private custom post type, like snapshots: no UI, no REST, not queryable, and no
 * capability grants editing it, so only this class reads or writes them. Storage:
 *
 *  - post_content   the prepared markup, byte for byte what ContentPipeline::prepare() returned
 *                   (written without kses, so previewing it and applying it later use the same bytes).
 *                   For a rollback it is the content of the snapshot that would be restored.
 *  - post_parent    the target post (0 for a new page); post_author the AI user; post_title the
 *                   proposed title (see HAS_TITLE_META); post_date_gmt the creation time.
 *  - meta           operation (create, update, delete or rollback), post type of the target,
 *                   proposed status, status (pending, approved, rejected, stale), the AI's reason,
 *                   the sha256 of the target's content when the proposal was made (the staleness
 *                   signal, compare with ContentWriter's strict mode), the snapshot to restore,
 *                   trial-render warnings and the review (reviewer, time, comment).
 */
final class Proposals {

	public const POST_TYPE = 'nexoforge_proposal';

	public const PENDING  = 'pending';
	public const APPROVED = 'approved';
	public const REJECTED = 'rejected';
	public const STALE    = 'stale';
	/**
	 * An approval started: written (under the lock) before anything is applied and replaced by `approved` once
	 * it is applied and recorded. A proposal found in this state may already have been applied (the request died
	 * or could not record it), so it is never applied blindly: approving it again settles it from what the page
	 * shows (Review::resume), and otherwise a person checks the page and rejects it.
	 */
	public const APPLYING = 'applying';
	/** @var list<string> */
	public const STATUSES = array( self::PENDING, self::APPLYING, self::APPROVED, self::REJECTED, self::STALE );

	/** Meta of a page a proposal created: the proposal's ID, written in the same insert (see Review::approve). */
	public const ORIGIN_META = '_nexoforge_proposal_origin';

	public const CREATE   = 'create';
	public const UPDATE   = 'update';
	public const DELETE   = 'delete';
	public const ROLLBACK = 'rollback';
	/** @var list<string> */
	public const OPERATIONS = array( self::CREATE, self::UPDATE, self::DELETE, self::ROLLBACK );

	/** Longest reason kept, in characters. */
	public const MAX_REASON  = 1000;
	public const MAX_COMMENT = 1000;

	private const META = '_nexoforge_proposal_';

	/** Post statuses a proposal may ask for. */
	private const PROPOSED_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		( new Abilities() )->register();
		( new Preview() )->register();
		( new Notifier() )->register();
	}

	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'               => __( 'NexoForge proposals', 'nexoforge' ),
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
	 * Stores a pending proposal authored by the current user. Nothing on the site changes.
	 *
	 * @param array{operation:string,target?:?WP_Post,type?:string,title?:?string,status?:?string,prepared?:?PreparedContent,reason?:string,snapshot_id?:int} $args
	 *        create: type, title, status and prepared. update: target and at least a title, a status or prepared.
	 *        delete: target. rollback: target and snapshot_id.
	 * @return int|WP_Error Proposal ID.
	 */
	public function create( array $args ) {
		$operation = (string) ( $args['operation'] ?? '' );
		$target    = $args['target'] ?? null;
		$prepared  = $args['prepared'] ?? null;
		$title     = isset( $args['title'] ) ? trim( wp_strip_all_tags( (string) $args['title'] ) ) : null;
		$status    = isset( $args['status'] ) ? (string) $args['status'] : null;
		$type      = (string) ( $args['type'] ?? ( $target ? $target->post_type : '' ) );
		$snapshot  = (int) ( $args['snapshot_id'] ?? 0 );

		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			return self::invalid( __( 'Unknown proposal operation.', 'nexoforge' ) );
		}
		if ( self::CREATE !== $operation && ! $target instanceof WP_Post ) {
			return self::invalid( __( 'This proposal needs an existing target page.', 'nexoforge' ) );
		}
		if ( null !== $status && ! in_array( $status, self::PROPOSED_STATUSES, true ) ) {
			return self::invalid( __( 'Unknown status for the proposal.', 'nexoforge' ) );
		}
		if ( self::CREATE === $operation && ( null === Posts::type_object( $type ) || ! $prepared || '' === (string) $title || null === $status ) ) {
			return self::invalid( __( 'A proposal to create content needs a type, a title, a status and prepared content.', 'nexoforge' ) );
		}
		if ( self::UPDATE === $operation && null === $title && null === $status && ! $prepared ) {
			return self::invalid( __( 'An update proposal needs a title, a status or content.', 'nexoforge' ) );
		}
		if ( self::ROLLBACK === $operation && $snapshot <= 0 ) {
			return self::invalid( __( 'A rollback proposal needs the snapshot to restore.', 'nexoforge' ) );
		}
		if ( $prepared && strlen( $prepared->markup ) > TreeValidator::MAX_BYTES ) {
			return ContentPipeline::too_large();
		}

		$content = '';
		if ( $prepared ) {
			$content = $prepared->markup;
		} elseif ( self::ROLLBACK === $operation ) {
			$source  = get_post( $snapshot );
			$content = $source ? (string) $source->post_content : '';
		}

		$id = self::without_kses(
			static fn() => wp_insert_post(
				wp_slash(
					array(
						'post_type'    => self::POST_TYPE,
						'post_status'  => 'publish',
						'post_parent'  => $target ? $target->ID : 0,
						'post_author'  => get_current_user_id(),
						'post_title'   => (string) $title,
						'post_content' => $content,
					)
				),
				true
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$meta = array(
			'operation' => $operation,
			'status'    => self::PENDING,
			'type'      => $type,
			'reason'    => self::reason( (string) ( $args['reason'] ?? '' ) ),
			'has_title' => null === $title ? '0' : '1',
			'has_body'  => $prepared ? '1' : '0',
			'snapshot'  => (string) $snapshot,
			'warnings'  => wp_json_encode( $prepared ? $prepared->warnings : array() ),
		);
		if ( null !== $status ) {
			$meta['proposed_status'] = $status;
		}
		// The staleness signal: what the target stored when this was made. Content is what an apply overwrites.
		if ( $target ) {
			$meta['base_sha256'] = PreparedContent::fingerprint( (string) $target->post_content );
			if ( null !== $title ) {
				$meta['base_title_sha256'] = hash( 'sha256', (string) $target->post_title );
			}
		}
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, self::META . $key, wp_slash( $value ) );
		}
		Review::flush_cache(); // the menu counter changed
		( new Notifier() )->queue( (int) $id ); // only a stored proposal reaches this line; sends nothing, never throws
		return (int) $id;
	}

	public function find( int $id ): ?WP_Post {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post && self::POST_TYPE === $post->post_type ? $post : null;
	}

	/**
	 * Newest first.
	 *
	 * @param array{status?:string,target?:int,author?:int,limit?:int} $filters
	 * @return list<WP_Post>
	 */
	public function list( array $filters = array() ): array {
		$query = array(
			'post_type'        => self::POST_TYPE,
			'post_status'      => 'any',
			'numberposts'      => isset( $filters['limit'] ) ? max( 1, (int) $filters['limit'] ) : -1,
			'orderby'          => 'ID',
			'order'            => 'DESC',
			'suppress_filters' => true,
		);
		if ( isset( $filters['target'] ) ) {
			$query['post_parent'] = (int) $filters['target'];
		}
		if ( isset( $filters['author'] ) ) {
			$query['author'] = (int) $filters['author'];
		}
		if ( isset( $filters['status'] ) ) {
			if ( ! in_array( $filters['status'], self::STATUSES, true ) ) {
				return array();
			}
			$query['meta_query'] = array( array( 'key' => self::META . 'status', 'value' => $filters['status'] ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}
		return array_values( get_posts( $query ) );
	}

	/**
	 * Records a decision; the review (reviewer, time, comment) is stored with it.
	 *
	 * @return true|WP_Error
	 */
	public function set_status( int $id, string $status, int $reviewer = 0, string $comment = '' ) {
		$post = $this->find( $id );
		if ( ! $post ) {
			return self::not_found( $id );
		}
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return self::invalid( __( 'Unknown proposal status.', 'nexoforge' ) );
		}
		$stored = $this->store( $id, 'status', $status );
		if ( true !== $stored ) {
			return $stored;
		}
		if ( self::PENDING === $status ) {
			// Back to pending after an attempt that wrote nothing: that attempt was not a decision.
			foreach ( array( 'reviewer', 'reviewed_at', 'comment' ) as $key ) {
				delete_post_meta( $id, self::META . $key );
			}
		} elseif ( $reviewer > 0 || '' !== $comment ) {
			update_post_meta( $id, self::META . 'reviewer', (string) max( 0, $reviewer ) );
			update_post_meta( $id, self::META . 'reviewed_at', gmdate( 'c' ) );
			update_post_meta( $id, self::META . 'comment', wp_slash( self::text( $comment, self::MAX_COMMENT ) ) );
		}
		Review::flush_cache();
		return true;
	}

	/**
	 * Records the post an approval created (or changed), so the decided list can link to it.
	 *
	 * @return true|WP_Error
	 */
	public function set_applied( int $id, int $post_id ) {
		return $this->store( $id, 'applied', (string) max( 0, $post_id ) );
	}

	/**
	 * Writes one meta value and reads it back: update_post_meta() also returns false when nothing changed,
	 * so only the stored value tells whether the write worked.
	 *
	 * @return true|WP_Error
	 */
	private function store( int $id, string $key, string $value ) {
		update_post_meta( $id, self::META . $key, wp_slash( $value ) );
		wp_cache_delete( $id, 'post_meta' );
		if ( (string) get_post_meta( $id, self::META . $key, true ) !== $value ) {
			return new WP_Error( 'nexoforge_proposal_not_recorded', __( 'The proposal could not be updated in the database. Check the page, then try again or reject the proposal.', 'nexoforge' ) );
		}
		return true;
	}

	/** The page this proposal created (found by the marker written in the same insert), or 0. */
	public function created_page( int $id ): int {
		$found = get_posts(
			array(
				'post_type'        => array_values( get_post_types() ), // not 'any': that skips types excluded from search
				'post_status'      => array_merge( array_keys( get_post_stati() ), array( 'trash' ) ),
				'numberposts'      => 1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => self::ORIGIN_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return array() === $found ? 0 : (int) $found[0];
	}

	/**
	 * A proposal as plain data (no markup: read post_content for that).
	 *
	 * @return array<string,mixed>
	 */
	public function data( WP_Post $post ): array {
		$meta     = fn( string $key ): string => (string) get_post_meta( $post->ID, self::META . $key, true );
		$has_meta = static fn( string $key ): bool => metadata_exists( 'post', $post->ID, self::META . $key );
		return array(
			'id'              => $post->ID,
			'status'          => $meta( 'status' ),
			'operation'       => $meta( 'operation' ),
			'target'          => (int) $post->post_parent,
			'type'            => $meta( 'type' ),
			'title'           => '1' === $meta( 'has_title' ) ? $post->post_title : null,
			'proposed_status' => $has_meta( 'proposed_status' ) ? $meta( 'proposed_status' ) : null,
			'has_content'     => '1' === $meta( 'has_body' ),
			'reason'          => $meta( 'reason' ),
			'warnings'        => (array) json_decode( $meta( 'warnings' ), true ),
			'author'          => (int) $post->post_author,
			'base_sha256'     => $has_meta( 'base_sha256' ) ? $meta( 'base_sha256' ) : null,
			'base_title_sha256' => $has_meta( 'base_title_sha256' ) ? $meta( 'base_title_sha256' ) : null,
			'applied'         => (int) $meta( 'applied' ),
			'snapshot_id'     => (int) $meta( 'snapshot' ),
			'created'         => (string) get_post_time( 'c', true, $post ),
			'reviewer'        => (int) $meta( 'reviewer' ),
			'reviewed_at'     => $meta( 'reviewed_at' ),
			'comment'         => $meta( 'comment' ),
		);
	}

	/**
	 * What the AI gets back after a proposal was stored.
	 *
	 * @return array<string,mixed>
	 */
	public function receipt( int $id ): array {
		$data    = $this->data( $this->find( $id ) );
		$result  = array(
			'proposal_id' => $id,
			'status'      => $data['status'],
			'target'      => $data['target'],
			'operation'   => $data['operation'],
			'type'        => $data['type'],
			'summary'     => $this->summary( $data ),
			'preview_url' => Preview::open_url( $id ),
			'review_url'  => ProposalsScreen::review_url( $id ),
			'message'     => sprintf(
				/* translators: %d: proposal ID. */
				__( 'Saved as proposal #%1$d. Nothing was changed on the site: a person must review and approve it first. Tell the user that proposal #%1$d is waiting for approval and give them review_url, where they approve or reject it (preview_url shows it rendered); list-proposals shows its status and any comment from the reviewer.', 'nexoforge' ),
				$id
			),
		);
		if ( array() !== $data['warnings'] ) {
			$result['warnings'] = $data['warnings'];
		}
		return $result;
	}

	/**
	 * One sentence saying what the proposal does (the receipt's summary, the admin list).
	 *
	 * @param array<string,mixed> $data As returned by data().
	 */
	public function summary( array $data ): string {
		switch ( $data['operation'] ) {
			case self::CREATE:
				/* translators: 1: content type, 2: title, 3: status. */
				return sprintf( __( 'Create %1$s "%2$s" (%3$s).', 'nexoforge' ), $data['type'], $data['title'], $data['proposed_status'] );
			case self::DELETE:
				/* translators: 1: content type, 2: ID. */
				return sprintf( __( 'Move %1$s #%2$d to the trash.', 'nexoforge' ), $data['type'], $data['target'] );
			case self::ROLLBACK:
				/* translators: 1: content type, 2: ID, 3: snapshot ID. */
				return sprintf( __( 'Restore %1$s #%2$d from snapshot #%3$d.', 'nexoforge' ), $data['type'], $data['target'], $data['snapshot_id'] );
		}
		$parts = array();
		if ( $data['has_content'] ) {
			$parts[] = __( 'content', 'nexoforge' );
		}
		if ( null !== $data['title'] ) {
			$parts[] = __( 'title', 'nexoforge' );
		}
		if ( null !== $data['proposed_status'] ) {
			$parts[] = __( 'status', 'nexoforge' );
		}
		/* translators: 1: content type, 2: ID, 3: list of what changes (content, title, status). */
		return sprintf( __( 'Update %1$s #%2$d: %3$s.', 'nexoforge' ), $data['type'], $data['target'], implode( ', ', $parts ) );
	}

	/** The AI's reason: plain text, line breaks kept, capped. */
	public static function reason( string $reason ): string {
		return self::text( $reason, self::MAX_REASON );
	}

	private static function text( string $text, int $max ): string {
		$text = trim( sanitize_textarea_field( wp_strip_all_tags( $text ) ) );
		return mb_substr( $text, 0, $max );
	}

	public static function not_found( int $id ): WP_Error {
		/* translators: %d: proposal ID. */
		return new WP_Error( 'nexoforge_proposal_not_found', sprintf( __( 'No proposal found with ID %d.', 'nexoforge' ), $id ) );
	}

	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'nexoforge_invalid_proposal', $message );
	}

	/**
	 * Runs a callback with the kses content filters off (they are on for users without unfiltered_html),
	 * so the stored markup is byte-exact. Safe because the markup is already sanitised pipeline output:
	 * ContentPipeline::prepare() validates the tree, refuses unsafe URLs and runs wp_kses_post() over every
	 * HTML attribute value as for a user without unfiltered_html (block attributes are JSON-escaped, so
	 * post_content kses would not see them anyway and would only alter the bytes the reviewer approves).
	 * The AI cannot write proposals itself, only through the pipeline; callers pass nothing else.
	 *
	 * @return mixed
	 */
	public static function without_kses( callable $callback ) {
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
