<?php

namespace NexoForge\Admin;

use NexoForge\Content\Posts;
use NexoForge\Proposals\Diff;
use NexoForge\Proposals\Preview;
use NexoForge\Proposals\Proposals;
use NexoForge\Proposals\Review;
use WP_Post;

/**
 * The "Proposals" admin screen (S4 counter, S5.4): the changes the AI proposed, for the people who may
 * decide them. Reachable by reviewers who are not administrators: a submenu of NexoForge for admins, a
 * top-level item (capability edit_posts) for everyone else. Each proposal is listed only to users who may
 * decide it (Review::can_decide, S2); the actions re-check that, and the nonces are bound to the proposal.
 *
 * Everything that comes from the AI (reason, proposed title, summary text) or from another person (the
 * reviewer's comment, page titles) is escaped on output.
 */
final class ProposalsScreen {

	public const SLUG  = 'nexoforge-proposals';
	public const LIMIT = 50;

	private const TABS = array( 'pending', 'stale', 'decided' );

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 11 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public static function url( string $tab = '' ): string {
		$args = array( 'page' => self::SLUG );
		if ( in_array( $tab, self::TABS, true ) && 'pending' !== $tab ) {
			$args['status'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/** The tab a proposal with this effective status is listed in (a stuck `applying` one needs a person, so it is listed as pending). */
	private static function tab_for( string $effective ): string {
		return match ( $effective ) {
			Proposals::STALE                          => 'stale',
			Proposals::APPROVED, Proposals::REJECTED  => 'decided',
			default                                   => 'pending',
		};
	}

	/**
	 * The link to one proposal's row, on the tab it is listed in (the AI gives it in the chat, the email carries it).
	 *
	 * @param WP_Post|null $post The proposal, when the caller already has it (saves a lookup).
	 */
	public static function review_url( int $id, ?WP_Post $post = null ): string {
		$post ??= ( new Proposals() )->find( $id );
		$tab    = $post ? self::tab_for( Review::effective_status( $post ) ) : 'pending';
		return self::url( $tab ) . '#nexoforge-proposal-' . $id;
	}

	/** The count bubble for the current user's menu item ('' when there is nothing to decide), like WordPress' comments counter. */
	public static function bubble(): string {
		$count = Review::pending_count();
		if ( $count <= 0 ) {
			return '';
		}
		// When the scan stopped at its limit the number is "at least": say so instead of under-reporting.
		$text = Review::pending_capped() ? $count . '+' : ( $count > 99 ? '99+' : (string) $count );
		return ' <span class="awaiting-mod">' . esc_html( $text ) . '</span>';
	}

	public function add_menu(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$label = esc_html__( 'Proposals', 'nexoforge' ) . self::bubble(); // the label is escaped; the bubble is a number
		if ( current_user_can( 'manage_options' ) ) {
			add_submenu_page( Screen::SLUG, __( 'Proposals', 'nexoforge' ), $label, 'edit_posts', self::SLUG, array( $this, 'render' ) ); // Screen::add_menu already registered the first submenu
			return;
		}
		add_menu_page( __( 'Proposals', 'nexoforge' ), $label, 'edit_posts', self::SLUG, array( $this, 'render' ), 'dashicons-rest-api', 81 );
	}

	public function enqueue( string $hook ): void {
		if ( ! in_array( $hook, array( 'toplevel_page_' . self::SLUG, 'nexoforge_page_' . self::SLUG ), true ) ) {
			return;
		}
		wp_enqueue_style( 'nexoforge-admin', plugins_url( 'assets/admin/admin.css', NEXOFORGE_FILE ), array(), NEXOFORGE_VERSION );
	}

	/** @return array<string,string> Tab => label. */
	private function tabs(): array {
		return array(
			'pending' => __( 'Pending', 'nexoforge' ),
			'stale'   => __( 'Stale', 'nexoforge' ),
			'decided' => __( 'Decided', 'nexoforge' ),
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nexoforge' ), '', array( 'response' => 403 ) );
		}
		$tab = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'pending'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab choice.
		$tab = in_array( $tab, self::TABS, true ) ? $tab : 'pending';

		echo '<div class="wrap nexoforge-wrap"><h1>' . esc_html__( 'Proposals', 'nexoforge' ) . '</h1>';
		( new Screen() )->render_notice();
		echo '<p>' . esc_html__( 'Changes the AI prepared. Nothing reaches your site until you approve it. Preview a proposal to see it rendered with Divi.', 'nexoforge' ) . '</p>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $this->tabs() as $slug => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $slug ) ), $slug === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';

		$rows = $this->rows( $tab );
		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No proposals here.', 'nexoforge' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped nexoforge-proposals"><thead><tr>';
		foreach ( array( __( 'Page', 'nexoforge' ), __( 'Change', 'nexoforge' ), __( 'Reason', 'nexoforge' ), __( 'Created', 'nexoforge' ), __( 'Actions', 'nexoforge' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$this->render_row( $row['proposal'], $row['status'], $tab );
		}
		echo '</tbody></table></div>';
	}

	/**
	 * The proposals of a tab the current user may decide, newest first.
	 *
	 * @return list<array{proposal:WP_Post,status:string}> `status` is the effective one (a pending proposal whose page changed is stale).
	 */
	private function rows( string $tab ): array {
		$repo     = new Proposals();
		$review   = new Review();
		$statuses = array(
			'pending' => array( Proposals::PENDING, Proposals::APPLYING ),
			'stale'   => array( Proposals::PENDING, Proposals::STALE ),
			'decided' => array( Proposals::APPROVED, Proposals::REJECTED ),
		)[ $tab ];
		$found    = array();
		foreach ( $statuses as $status ) {
			foreach ( $repo->list( array( 'status' => $status, 'limit' => Review::scan_limit() ) ) as $proposal ) {
				$effective = Review::effective_status( $proposal );
				if ( $this->in_tab( $tab, $effective ) && $review->can_decide( $proposal ) ) {
					$found[ $proposal->ID ] = array( 'proposal' => $proposal, 'status' => $effective );
				}
			}
		}
		krsort( $found );
		return array_slice( array_values( $found ), 0, self::LIMIT );
	}

	/** Whether a proposal with this effective status belongs in the tab. */
	private function in_tab( string $tab, string $effective ): bool {
		return self::tab_for( $effective ) === $tab;
	}

	/** The title linked to the editor when the user may edit the post, otherwise the escaped plain title (HTML, escaped). */
	private function title_html( string $title, ?WP_Post $post ): string {
		$edit = $post && current_user_can( 'edit_post', $post->ID ) ? get_edit_post_link( $post->ID, 'raw' ) : null;
		return $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
	}

	private function render_row( WP_Post $proposal, string $status, string $tab ): void {
		$repo = new Proposals();
		$data = $repo->data( $proposal );
		$id   = $proposal->ID;

		echo '<tr id="nexoforge-proposal-' . esc_attr( (string) $id ) . '"><td>' . $this->target_cell( $data ) . '</td><td>';
		echo '<strong>' . esc_html( $this->operation_label( (string) $data['operation'] ) ) . '</strong><br />' . esc_html( $repo->summary( $data ) );
		if ( 'decided' !== $tab ) {
			$summary = Diff::for_proposal( $proposal );
			if ( $summary && array() !== $summary['changes'] ) {
				echo '<div class="nexoforge-summary">' . esc_html( Diff::render( $summary['changes'] ) ) . '</div>';
				if ( $summary['omitted'] > 0 ) {
					/* translators: %d: number of changes that are not listed. */
					echo '<p class="description">' . esc_html( sprintf( _n( '…and %d more change.', '…and %d more changes.', $summary['omitted'], 'nexoforge' ), $summary['omitted'] ) ) . '</p>';
				}
			}
		}
		if ( ! empty( $data['warnings'] ) ) {
			echo '<p class="description">' . esc_html__( 'The check found warnings from other plugins; the page still renders.', 'nexoforge' ) . '</p>';
		}
		echo '</td><td>' . nl2br( esc_html( (string) $data['reason'] ) ) . '</td>';
		echo '<td>' . esc_html( get_date_from_gmt( $proposal->post_date_gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</td><td>';

		if ( 'decided' === $tab ) {
			$this->render_decision( $data );
		} else {
			$this->render_actions( $proposal, $data, $status );
		}
		echo '</td></tr>';
	}

	/** @param array<string,mixed> $data */
	private function target_cell( array $data ): string {
		$type = get_post_type_object( (string) $data['type'] );
		$kind = $type ? $type->labels->singular_name : (string) $data['type'];
		if ( Proposals::CREATE === $data['operation'] ) {
			$title   = '' !== (string) $data['title'] ? (string) $data['title'] : __( '(no title)', 'nexoforge' );
			$applied = (int) $data['applied'] > 0 ? get_post( (int) $data['applied'] ) : null;
			return $this->title_html( $title, $applied ?: null ) . '<br /><span class="description">' . esc_html( sprintf( /* translators: %s: type of content, for example Page. */ __( 'New %s', 'nexoforge' ), $kind ) ) . '</span>';
		}
		$target = get_post( (int) $data['target'] );
		if ( ! $target ) {
			/* translators: %d: ID of a page that no longer exists. */
			return esc_html( sprintf( __( '#%d (no longer exists)', 'nexoforge' ), (int) $data['target'] ) );
		}
		$title = '' !== get_the_title( $target ) ? get_the_title( $target ) : __( '(no title)', 'nexoforge' );
		return $this->title_html( $title, $target ) . '<br /><span class="description">' . esc_html( $kind ) . '</span>';
	}

	private function operation_label( string $operation ): string {
		$labels = array(
			Proposals::CREATE   => __( 'Create', 'nexoforge' ),
			Proposals::UPDATE   => __( 'Update', 'nexoforge' ),
			Proposals::DELETE   => __( 'Move to the trash', 'nexoforge' ),
			Proposals::ROLLBACK => __( 'Restore', 'nexoforge' ),
		);
		return $labels[ $operation ] ?? $operation;
	}

	/** @param array<string,mixed> $data */
	private function render_decision( array $data ): void {
		$reviewer = (int) $data['reviewer'] > 0 ? get_userdata( (int) $data['reviewer'] ) : false;
		$name     = $reviewer ? $reviewer->display_name : __( '(unknown)', 'nexoforge' );
		$when     = '' !== (string) $data['reviewed_at'] ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $data['reviewed_at'] ) ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '';
		if ( Proposals::APPROVED === $data['status'] ) {
			/* translators: 1: name of the reviewer, 2: date. */
			echo '<p>' . esc_html( sprintf( __( 'Approved by %1$s on %2$s.', 'nexoforge' ), $name, $when ) ) . '</p>';
		} else {
			/* translators: 1: name of the reviewer, 2: date. */
			echo '<p>' . esc_html( sprintf( __( 'Rejected by %1$s on %2$s.', 'nexoforge' ), $name, $when ) ) . '</p>';
		}
		if ( '' !== (string) $data['comment'] ) {
			echo '<blockquote class="nexoforge-comment">' . nl2br( esc_html( (string) $data['comment'] ) ) . '</blockquote>';
		}
		$this->render_links( $data, false );
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function render_actions( WP_Post $proposal, array $data, string $status ): void {
		$id = $proposal->ID;
		$this->render_links( $data, true, $id );
		if ( Proposals::APPLYING === $status ) {
			echo '<p class="description">' . esc_html( Review::applying_message() ) . '</p>';
			$this->render_approve( $id, $data ); // settles it from what the page shows; never applies it twice (Review::resume)
		} elseif ( Proposals::STALE === $status ) {
			echo '<p class="description">' . esc_html__( 'The page changed after this proposal was made, so it cannot be approved. Reject it and ask the AI to prepare it again.', 'nexoforge' ) . '</p>';
		} else {
			$this->render_approve( $id, $data );
		}
		echo '<details class="nexoforge-reject"><summary>' . esc_html__( 'Reject…', 'nexoforge' ) . '</summary>';
		$this->form_open( 'reject_proposal', $id );
		echo '<p><label>' . esc_html__( 'Comment for the AI (optional)', 'nexoforge' ) . '<br />'
			. '<textarea name="comment" rows="3" maxlength="' . esc_attr( (string) Proposals::MAX_COMMENT ) . '" class="large-text"></textarea></label></p>'
			. '<button type="submit" class="button">' . esc_html__( 'Reject', 'nexoforge' ) . '</button></form></details>';
	}

	/** @param array<string,mixed> $data */
	private function render_approve( int $id, array $data ): void {
		$this->form_open( 'approve_proposal', $id );
		$confirm = Proposals::DELETE === $data['operation'] ? ' onclick="' . esc_attr( 'return confirm(' . wp_json_encode( __( 'Move this page to the trash?', 'nexoforge' ) ) . ');' ) . '"' : '';
		printf( '<button type="submit" class="button button-primary"%s>%s</button></form>', $confirm, esc_html__( 'Approve', 'nexoforge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the attribute is escaped above.
	}

	/**
	 * Preview and editor links.
	 *
	 * @param array<string,mixed> $data
	 */
	private function render_links( array $data, bool $with_preview, int $id = 0 ): void {
		$links = array();
		if ( $with_preview ) {
			$preview = Preview::open_url( $id );
			if ( null !== $preview ) {
				$links[] = '<a href="' . esc_url( $preview ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Preview', 'nexoforge' ) . '</a>';
			}
		}
		$target = Proposals::CREATE === $data['operation'] ? null : get_post( (int) $data['target'] );
		if ( $target && 'trash' !== $target->post_status && current_user_can( 'edit_post', $target->ID ) ) {
			$edit = get_edit_post_link( $target->ID, 'raw' );
			if ( $edit ) {
				$links[] = '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Open in editor', 'nexoforge' ) . '</a>';
			}
			$builder = $this->builder_url( $target );
			if ( null !== $builder ) {
				$links[] = '<a href="' . esc_url( $builder ) . '">' . esc_html__( 'Open in Divi builder', 'nexoforge' ) . '</a>';
			}
		}
		if ( array() !== $links ) {
			echo '<p>' . implode( ' | ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every link above is escaped.
		}
	}

	/** The Visual Builder link of a Divi page, when Divi provides one. */
	private function builder_url( WP_Post $target ): ?string {
		if ( ! function_exists( 'et_fb_get_vb_url' ) || ! Posts::is_divi5( $target ) ) {
			return null;
		}
		$url = et_fb_get_vb_url( (string) get_permalink( $target->ID ) );
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/** Opens the admin-post form of a decision; the nonce is bound to the action, the proposal and (by WordPress) the user. */
	private function form_open( string $name, int $id ): void {
		$action = Actions::action_name( $name );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />'
			. '<input type="hidden" name="proposal_id" value="' . esc_attr( (string) $id ) . '" />'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action . $id ) ) . '" />';
	}
}
