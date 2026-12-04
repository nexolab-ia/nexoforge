<?php

namespace NexoForge\Proposals;

use NexoForge\Access\AiUser;
use NexoForge\Admin\ProposalsScreen;
use NexoForge\Content\Posts;
use NexoForge\Content\TreeSerializer;
use NexoForge\Divi\Gateway;
use NexoForge\Mcp\Server;
use WP_Error;

/**
 * list-proposals and get-proposal: the AI reads the status of its own proposals and the comments of
 * the people who reviewed them. Only the AI user may use them, and only on proposals it wrote.
 */
final class Abilities {

	/** Most proposals list-proposals returns. */
	private const LIMIT = 50;

	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_abilities(): void {
		wp_register_ability(
			'nexoforge/list-proposals',
			array(
				'label'               => __( 'List proposals', 'nexoforge' ),
				'description'         => __( 'Lists the proposals you made (newest first, up to 50) with their status (pending: waiting for a person; applying: an approval started but did not finish, so the change may be partly or fully on the page, and approving it again settles it from what the page shows; approved; rejected; or stale: the page changed before it was reviewed), what each one does, the reviewer\'s comment and review_url, the link where a person decides it. Use it to learn whether a proposal was approved and to read why one was rejected, then send a corrected proposal.', 'nexoforge' ),
				'category'            => Server::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'status' => array( 'type' => 'string', 'enum' => Proposals::STATUSES, 'description' => __( 'Only proposals with this status.', 'nexoforge' ) ),
						'target' => array( 'type' => 'integer', 'description' => __( 'Only proposals about this page, post or project ID.', 'nexoforge' ) ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'list_proposals' ),
				'permission_callback' => array( $this, 'can_list' ),
				'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
			)
		);
		wp_register_ability(
			'nexoforge/get-proposal',
			array(
				'label'               => __( 'Get proposal', 'nexoforge' ),
				'description'         => __( 'Returns one of your proposals: status, what it does, your reason, the reviewer and their comment, and the content tree you proposed (to correct it and send again). It also returns review_url (the Proposals screen, where a person approves or rejects it: give it to the user when the proposal is pending, applying or stale) and preview_url, the link where a person previews the proposal rendered with Divi without applying anything (give it to the user so they can review it), and summary, the list of what the proposal changes against the current page: added, removed, changed and moved modules, each with its path and, for a change, the attribute with its before and after.', 'nexoforge' ),
				'category'            => Server::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'id' => array( 'type' => 'integer', 'description' => __( 'Proposal ID.', 'nexoforge' ) ) ),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'get_proposal' ),
				'permission_callback' => array( $this, 'can_get' ),
				'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
			)
		);
	}

	/**
	 * @return true|WP_Error
	 */
	public function can_list() {
		$allowed = ( new AiUser() )->is_ai_user( get_current_user_id() ) && current_user_can( 'read' );
		return $allowed ? true : new WP_Error( 'nexoforge_forbidden', __( 'Only the AI user can read proposals.', 'nexoforge' ) );
	}

	/**
	 * Someone else's proposal is reported as missing, so its ID is not confirmed.
	 *
	 * @param array<string,mixed>|null $input
	 * @return true|WP_Error
	 */
	public function can_get( $input = null ) {
		$allowed = $this->can_list();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$id = (int) ( $input['id'] ?? 0 );
		return $this->own( $id ) ? true : Proposals::not_found( $id );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{proposals:list<array<string,mixed>>}
	 */
	public function list_proposals( $input = array() ): array {
		$filters = array( 'author' => get_current_user_id(), 'limit' => self::LIMIT );
		if ( isset( $input['status'] ) ) {
			$filters['status'] = (string) $input['status'];
		}
		if ( isset( $input['target'] ) ) {
			$filters['target'] = (int) $input['target'];
		}
		$repo = new Proposals();
		return array( 'proposals' => array_map( fn( $post ) => $this->present( $repo->data( $post ) ), $repo->list( $filters ) ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>|WP_Error
	 */
	public function get_proposal( $input = array() ) {
		$id   = (int) ( $input['id'] ?? 0 );
		$post = $this->own( $id );
		if ( ! $post ) {
			return Proposals::not_found( $id );
		}
		$result = $this->present( ( new Proposals() )->data( $post ) );
		if ( str_contains( $post->post_content, Posts::DIVI5_MARKER ) ) {
			$result['tree'] = TreeSerializer::to_tree( $post->post_content, ( new Gateway() )->version() );
		}
		$result['preview_url'] = Preview::open_url( $post->ID );
		$result['review_url']  = ProposalsScreen::review_url( $post->ID );
		$result['summary']     = Diff::for_proposal( $post );
		return $result;
	}

	/** The proposal when it exists and the current user wrote it. */
	private function own( int $id ): ?\WP_Post {
		$post = ( new Proposals() )->find( $id );
		return $post && (int) $post->post_author === get_current_user_id() ? $post : null;
	}

	/**
	 * What the AI sees of a proposal.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function present( array $data ): array {
		$reviewer = $data['reviewer'] > 0 ? get_userdata( (int) $data['reviewer'] ) : false;
		$out      = array(
			'proposal_id'      => $data['id'],
			'status'           => $data['status'],
			'operation'        => $data['operation'],
			'target'           => $data['target'],
			'type'             => $data['type'],
			'title'            => $data['title'],
			'proposed_status'  => $data['proposed_status'],
			'has_content'      => $data['has_content'],
			'reason'           => $data['reason'],
			'created'          => $data['created'],
			'reviewer'         => $reviewer ? $reviewer->display_name : '',
			'reviewed_at'      => $data['reviewed_at'],
			'reviewer_comment' => $data['comment'],
			'review_url'       => ProposalsScreen::review_url( (int) $data['id'] ),
		);
		if ( Proposals::ROLLBACK === $data['operation'] ) {
			$out['snapshot_id'] = $data['snapshot_id'];
		}
		return $out;
	}
}
