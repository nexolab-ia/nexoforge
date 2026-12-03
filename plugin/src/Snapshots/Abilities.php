<?php

namespace NexoForge\Snapshots;

use NexoForge\Content\Posts;
use NexoForge\Mcp\Server;
use WP_Error;

/**
 * list-snapshots and rollback tools.
 */
final class Abilities {

	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_abilities(): void {
		wp_register_ability(
			'nexoforge/list-snapshots',
			array(
				'label'               => __( 'List snapshots', 'nexoforge' ),
				'description'         => __( 'Lists the saved snapshots of a page, post or project, newest first (up to 20, plus the pinned original version from before the AI first changed it). A snapshot is taken automatically before every update, delete and rollback.', 'nexoforge' ),
				'category'            => Server::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'id' => array( 'type' => 'integer', 'description' => __( 'ID of the page, post or project.', 'nexoforge' ) ) ),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'list_snapshots' ),
				'permission_callback' => array( $this, 'can_list' ),
				'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
			)
		);
		wp_register_ability(
			'nexoforge/rollback',
			array(
				'label'               => __( 'Roll back to a snapshot', 'nexoforge' ),
				'description'         => __( 'Restores the title, content, status and Divi settings of a page, post or project from a snapshot. The current state is snapshotted first, so a rollback can be undone.', 'nexoforge' ),
				'category'            => Server::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'snapshot_id' => array( 'type' => 'integer', 'description' => __( 'Snapshot ID from list-snapshots.', 'nexoforge' ) ) ),
					'required'             => array( 'snapshot_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'rollback' ),
				'permission_callback' => array( $this, 'can_rollback' ),
				'meta'                => array( 'annotations' => array( 'readonly' => false, 'destructive' => true, 'idempotent' => false ) ),
			)
		);
	}

	/**
	 * @param array<string,mixed>|null $input
	 * @return true|WP_Error
	 */
	public function can_list( $input = null ) {
		$post = Posts::editable( (int) ( $input['id'] ?? 0 ) );
		return is_wp_error( $post ) ? $post : true;
	}

	/**
	 * @param array<string,mixed>|null $input
	 * @return true|WP_Error
	 */
	public function can_rollback( $input = null ) {
		$snapshot = $this->snapshot_for( (int) ( $input['snapshot_id'] ?? 0 ) );
		return is_wp_error( $snapshot ) ? $snapshot : true;
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{snapshots:list<array<string,mixed>>}|WP_Error
	 */
	public function list_snapshots( $input = array() ) {
		$post = Posts::editable( (int) ( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$list = array();
		$snapshots = new Snapshots();
		foreach ( $snapshots->for_post( $post->ID ) as $snapshot ) {
			$author = get_userdata( (int) $snapshot->post_author );
			$list[] = array(
				'snapshot_id' => $snapshot->ID,
				'created'     => get_post_time( 'c', true, $snapshot ),
				'author'      => $author ? $author->display_name : '',
				'title'       => $snapshot->post_title,
				'reason'      => (string) get_post_meta( $snapshot->ID, Snapshots::REASON_META, true ),
				'pinned'      => $snapshots->is_pinned( $snapshot->ID ),
			);
		}
		return array( 'snapshots' => $list );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|WP_Error
	 */
	public function rollback( $input = array() ) {
		$snapshot = $this->snapshot_for( (int) ( $input['snapshot_id'] ?? 0 ) );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		$status = (string) get_post_meta( $snapshot->ID, Snapshots::STATUS_META, true );
		$note   = '';
		if ( ! in_array( $status, array( 'draft', 'pending' ), true ) ) {
			$type = get_post_type_object( (string) get_post_type( $snapshot->post_parent ) );
			if ( 'publish' === $status && $type && current_user_can( $type->cap->publish_posts ) ) {
				$status = 'publish';
			} elseif ( 'private' === $status && $type && current_user_can( $type->cap->publish_posts ) ) {
				$status = 'private';
			} else {
				$note   = in_array( $status, array( 'publish', 'private', 'future' ), true )
					? __( 'The snapshot was published but the AI user can only save drafts on this site, so the content was restored as a draft.', 'nexoforge' )
					: __( 'The snapshot was in the trash, so the content was restored as a draft.', 'nexoforge' );
				$status = 'draft';
			}
		}

		$snapshots = new Snapshots();
		// Keep the current state so the rollback itself can be undone.
		$taken = $snapshots->take( $snapshot->post_parent, 'rollback', $snapshot->ID );
		if ( is_wp_error( $taken ) ) {
			return $taken;
		}
		$restored = $snapshots->restore( $snapshot, $status );
		if ( is_wp_error( $restored ) ) {
			return $restored;
		}

		$result = array(
			'id'            => $restored,
			'restored_from' => $snapshot->ID,
			'status'        => get_post_status( $restored ),
			'link'          => get_permalink( $restored ),
		);
		if ( '' !== $note ) {
			$result['note'] = $note;
		}
		return $result;
	}

	/**
	 * The snapshot, when its parent exists and the user may edit it.
	 *
	 * @return \WP_Post|WP_Error
	 */
	private function snapshot_for( int $snapshot_id ) {
		$snapshot = ( new Snapshots() )->get( $snapshot_id );
		if ( ! $snapshot ) {
			/* translators: %d: snapshot ID. */
			return new WP_Error( 'nexoforge_snapshot_not_found', sprintf( __( 'No snapshot found with ID %d.', 'nexoforge' ), $snapshot_id ) );
		}
		$post = Posts::editable( (int) $snapshot->post_parent );
		return is_wp_error( $post ) ? $post : $snapshot;
	}
}
