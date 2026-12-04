<?php

namespace NexoForge\Content;

use NexoForge\Proposals\Proposals;
use NexoForge\Snapshots\Snapshots;
use WP_Error;
use WP_Post;

/**
 * Writes already-prepared markup: the snapshot-then-save half of create-content / update-content.
 * It never validates: callers run ContentPipeline::prepare() first (and decide what a failure means).
 * It does refuse markup over the 2 MB limit, and an update always snapshots before it writes.
 */
final class ContentWriter {

	/**
	 * @param WP_Post|null                        $target New page when null. Otherwise the page to update (a snapshot of it is taken first).
	 * @param PreparedContent|null                $markup What ContentPipeline::prepare() returned, or null to leave the content untouched
	 *                                            (updates only). Raw strings are not accepted, so unvalidated markup cannot reach the site.
	 * @param array{type?:string,title?:string,status?:string,proposal?:int} $fields Create: type, title and status of the new post.
	 *                                            Update: the title and/or status to change. Create also takes `proposal`
	 *                                            (the ID of the proposal being approved), stored as meta in the same insert so a
	 *                                            retry can tell the page already exists (Review::approve).
	 * @param bool                                $strict Update only: refuse with `nexoforge_stale_content` when the content stored now no
	 *                                            longer matches PreparedContent::base_sha256 (the page changed after the markup was
	 *                                            prepared), or when the markup was not prepared against an existing page. Nothing is
	 *                                            snapshotted or written then. Proposals use it; the AI tools do not.
	 * @return array{id:int,status:string,link:string,warnings?:list<string>}|WP_Error
	 */
	public function apply( ?WP_Post $target, ?PreparedContent $markup, array $fields = array(), bool $strict = false ) {
		$content  = $markup?->markup;
		$warnings = $markup ? $markup->warnings : array();
		// Kept on purpose: PreparedContent has a public constructor, so only this check guarantees the limit.
		if ( null !== $content && strlen( $content ) > TreeValidator::MAX_BYTES ) {
			return ContentPipeline::too_large();
		}
		if ( $strict && $target && $markup ) {
			// Compared with what is stored now, not with the (possibly older) object the caller holds.
			$stored = (string) get_post_field( 'post_content', $target->ID, 'raw' );
			if ( null === $markup->base_sha256 || ! hash_equals( $markup->base_sha256, PreparedContent::fingerprint( $stored ) ) ) {
				return new WP_Error( 'nexoforge_stale_content', __( 'The page changed after this content was prepared, so it was not applied. Prepare it again from the current page.', 'nexoforge' ) );
			}
		}
		return $target ? $this->update( $target, $content, $fields, $warnings ) : $this->create( $content, $fields, $warnings );
	}

	/**
	 * @param array<string,string|int> $fields
	 * @param list<string>             $warnings
	 * @return array<string,mixed>|WP_Error
	 */
	private function create( ?string $content, array $fields, array $warnings ) {
		if ( null === $content || ! isset( $fields['type'], $fields['title'], $fields['status'] ) ) {
			return new WP_Error( 'nexoforge_invalid_apply', __( 'Creating content needs its markup, type, title and status.', 'nexoforge' ) );
		}
		$post = array(
			'post_type'    => $fields['type'],
			'post_title'   => $fields['title'],
			'post_status'  => $fields['status'],
			'post_content' => $content,
		);
		if ( ! empty( $fields['proposal'] ) ) {
			$post['meta_input'] = array( Proposals::ORIGIN_META => (string) (int) $fields['proposal'] );
		}
		$id = StepTimer::measure( 'save', static fn() => wp_insert_post( wp_slash( $post ), true ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		StepTimer::measure( 'save', fn() => $this->mark_as_divi5( (int) $id ) );

		return $this->saved( (int) $id, $warnings );
	}

	/**
	 * @param array<string,string> $fields
	 * @param list<string>         $warnings
	 * @return array<string,mixed>|WP_Error
	 */
	private function update( WP_Post $post, ?string $content, array $fields, array $warnings ) {
		$changes = array( 'ID' => $post->ID );
		if ( isset( $fields['title'] ) ) {
			$changes['post_title'] = $fields['title'];
		}
		if ( isset( $fields['status'] ) ) {
			$changes['post_status'] = $fields['status'];
		}
		if ( null !== $content ) {
			$changes['post_content'] = $content;
		}

		// Save the previous version, then change it.
		$snapshot = StepTimer::measure( 'snapshot', static fn() => ( new Snapshots() )->take( $post->ID, 'update' ) );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$result = StepTimer::measure( 'save', static fn() => wp_update_post( wp_slash( $changes ), true ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( null !== $content ) {
			StepTimer::measure( 'save', fn() => $this->mark_as_divi5( $post->ID ) );
		}

		return $this->saved( $post->ID, $warnings );
	}

	/**
	 * Meta that makes Divi treat the post as a Divi 5 layout (what Divi's own builder save writes).
	 *
	 * Findings (Divi 5.19.1, includes/builder-5/server/VisualBuilder/REST/SyncToServer/SyncToServerController.php
	 * and Framework/Portability): a save from the Visual Builder writes `_et_pb_use_divi_5` = on
	 * (marks the post as Divi 5 so the D5 Readiness migrator skips it and the page is rendered
	 * and edited as D5), `_et_pb_use_builder` = on (legacy flag D4 components still read) and
	 * `_et_pb_show_page_creation` = off (hides the "start building" screen). `_et_pb_built_for_post_type`
	 * belongs to library layouts only, `_et_pb_page_layout` is an optional sidebar choice and
	 * `_et_pb_old_content` is the Classic Editor backup: none are needed to render a page.
	 * Verified over HTTP on the local stack: the same block markup renders (et_pb_text, et_pb_button)
	 * with no meta, with only `_et_pb_use_builder` and with only `_et_pb_use_divi_5`; the meta is what
	 * lets the Visual Builder open the page as Divi 5 and keeps the D5 Readiness migrator away, so we
	 * always write all three, exactly like Divi's own save.
	 */
	private function mark_as_divi5( int $id ): void {
		update_post_meta( $id, '_et_pb_use_builder', 'on' );
		update_post_meta( $id, '_et_pb_use_divi_5', 'on' );
		update_post_meta( $id, '_et_pb_show_page_creation', 'off' );
	}

	/**
	 * @param list<string> $warnings
	 * @return array{id:int,status:string,link:string,warnings?:list<string>}
	 */
	private function saved( int $id, array $warnings = array() ): array {
		$result = array(
			'id'     => $id,
			'status' => (string) get_post_status( $id ),
			'link'   => (string) get_permalink( $id ),
		);
		if ( array() !== $warnings ) {
			$result['warnings'] = $warnings;
		}
		return $result;
	}
}
