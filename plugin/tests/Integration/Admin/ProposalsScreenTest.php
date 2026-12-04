<?php

namespace NexoForge\Tests\Integration\Admin;

use NexoForge\Access\AiUser;
use NexoForge\Admin\ProposalsScreen;
use NexoForge\Content\ContentPipeline;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Diff;
use NexoForge\Proposals\Preview;
use NexoForge\Proposals\Proposals;
use NexoForge\Proposals\Review;
use NexoForge\Snapshots\Snapshots;
use WP_UnitTestCase;

/** S4 (menu counter), S5.4, S5.5, S2 (T5): the Proposals screen and its approve / reject actions. */
final class ProposalsScreenTest extends WP_UnitTestCase {

	private const LIVE     = '<!-- wp:paragraph --><p>LIVE-MARK</p><!-- /wp:paragraph -->';
	private const PROPOSED = '<!-- wp:paragraph --><p>PROPOSED-MARK</p><!-- /wp:paragraph -->';

	private int $ai          = 0;
	private int $admin       = 0;
	private int $editor      = 0;
	private int $editor2     = 0;
	private int $author      = 0;
	private int $contributor = 0;
	private int $subscriber  = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( AiUser::ACCESS_OPTION );
		$this->ai          = ( new AiUser() )->create_ai_user();
		$this->admin       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->editor2     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->author      = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->subscriber  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		Review::flush_cache();
	}

	public function tear_down(): void {
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$_POST = $_REQUEST = $_GET = array();
		Review::flush_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function catch_redirect( string $location ): string {
		throw new \RuntimeException( 'redirect:' . $location );
	}

	private function page( string $type = 'page', int $author = 0, string $title = 'Live title', string $content = self::LIVE ): \WP_Post {
		wp_set_current_user( $this->admin );
		return get_post( wp_insert_post( wp_slash( array( 'post_type' => $type, 'post_title' => $title, 'post_status' => 'publish', 'post_content' => $content, 'post_author' => $author ?: $this->admin ) ) ) );
	}

	/** @param array<string,mixed> $args */
	private function proposal( array $args ): int {
		wp_set_current_user( $this->ai );
		if ( ! array_key_exists( 'prepared', $args ) && in_array( $args['operation'], array( 'create', 'update' ), true ) ) {
			$args['prepared'] = new PreparedContent( self::PROPOSED );
		}
		$id = ( new Proposals() )->create( $args + array( 'reason' => 'A reason' ) );
		$this->assertIsInt( $id );
		Review::flush_cache();
		return $id;
	}

	private function update_for( \WP_Post $page, array $extra = array() ): int {
		return $this->proposal( array( 'operation' => 'update', 'target' => $page ) + $extra );
	}

	private function fresh( int $id ): \WP_Post {
		clean_post_cache( $id );
		return get_post( $id );
	}

	private function status( int $proposal ): string {
		clean_post_cache( $proposal );
		return ( new Proposals() )->data( ( new Proposals() )->find( $proposal ) )['status'];
	}

	/** @param array<string,string> $get */
	private function render( int $user, array $get = array() ): string {
		wp_set_current_user( $user );
		Review::flush_cache();
		$_GET = array( 'page' => ProposalsScreen::SLUG ) + $get;
		ob_start();
		try {
			( new ProposalsScreen() )->render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/** The admin-post action as the current user; returns the redirect location, or throws WPDieException. */
	private function act( string $name, int $proposal, array $fields = array(), ?string $nonce = null ): string {
		$action = 'nexoforge_' . $name;
		$_POST  = $_REQUEST = array_merge(
			array( 'action' => $action, 'proposal_id' => (string) $proposal, '_wpnonce' => $nonce ?? wp_create_nonce( $action . $proposal ) ),
			$fields
		);
		try {
			do_action( 'admin_post_' . $action );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'redirect:', $e->getMessage() );
			return substr( $e->getMessage(), 9 );
		}
		$this->fail( 'No redirect.' );
	}

	/** The row of one proposal, or ''. */
	private function row( string $html, int $proposal ): string {
		return 1 === preg_match( '#<tr id="nexoforge-proposal-' . $proposal . '".*?</tr>#s', $html, $m ) ? $m[0] : '';
	}

	/* ---------- registration and menu ---------- */

	public function test_the_hooks_are_registered_for_logged_in_users_only(): void {
		( new \NexoForge\Admin\Screen() )->register();
		$this->assertNotFalse( has_action( 'admin_post_nexoforge_approve_proposal' ) );
		$this->assertNotFalse( has_action( 'admin_post_nexoforge_reject_proposal' ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_nexoforge_approve_proposal' ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_nexoforge_reject_proposal' ) );
		$this->assertNotFalse( has_action( 'admin_menu' ) );
	}

	/** @return array{menu:list<array>,submenu:array<string,list<array>>} */
	private function menus_for( int $user ): array {
		global $menu, $submenu, $_wp_submenu_nopriv, $_registered_pages;
		$menu = $submenu = array();
		wp_set_current_user( $user );
		Review::flush_cache();
		$screen = new \NexoForge\Admin\Screen();
		$screen->add_menu();
		( new ProposalsScreen() )->add_menu();
		return array( 'menu' => $menu, 'submenu' => $submenu );
	}

	public function test_an_admin_gets_a_submenu_under_nexoforge_with_the_counter_bubble(): void {
		$this->update_for( $this->page() );
		$this->update_for( $this->page( 'page', 0, 'Two' ) );

		$menus = $this->menus_for( $this->admin );

		$entries = array_filter( $menus['submenu']['nexoforge'] ?? array(), static fn( $i ) => ProposalsScreen::SLUG === $i[2] );
		$this->assertCount( 1, $entries );
		$entry = array_values( $entries )[0];
		$this->assertSame( 'edit_posts', $entry[1] );
		$this->assertStringContainsString( 'Proposals', $entry[0] );
		$this->assertStringContainsString( '<span class="awaiting-mod">2</span>', $entry[0] );
		$top = array_values( array_filter( $menus['menu'], static fn( $i ) => 'nexoforge' === $i[2] ) )[0];
		$this->assertStringContainsString( '<span class="awaiting-mod">2</span>', $top[0], 'the top-level item shows it too' );
		$this->assertSame( 'manage_options', $top[1] );
	}

	public function test_an_editor_gets_a_top_level_item_they_can_open_with_the_counter_bubble(): void {
		$this->update_for( $this->page() );

		$menus = $this->menus_for( $this->editor );

		$items = array_values( array_filter( $menus['menu'], static fn( $i ) => ProposalsScreen::SLUG === $i[2] ) );
		$this->assertCount( 1, $items );
		$this->assertSame( 'edit_posts', $items[0][1] );
		$this->assertStringContainsString( '<span class="awaiting-mod">1</span>', $items[0][0] );
		$this->assertSame( array(), array_filter( $menus['menu'], static fn( $i ) => 'nexoforge' === $i[2] ), 'the admin screen stays hidden from them' );
	}

	public function test_no_bubble_when_nothing_is_pending_for_the_user(): void {
		$this->update_for( $this->page() );

		$menus = $this->menus_for( $this->contributor );

		$items = array_values( array_filter( $menus['menu'], static fn( $i ) => ProposalsScreen::SLUG === $i[2] ) );
		$this->assertCount( 1, $items );
		$this->assertStringNotContainsString( 'awaiting-mod', $items[0][0] );
		$this->assertCount( 0, $this->menus_for( $this->subscriber )['menu'] ? array_filter( $this->menus_for( $this->subscriber )['menu'], static fn( $i ) => 'nexoforge' === $i[2] ) : array() );
	}

	/* ---------- listing ---------- */

	public function test_each_user_sees_only_the_proposals_they_may_decide(): void {
		$page  = $this->page( 'page', 0, 'Admins page' );
		$post  = $this->page( 'post', $this->author, 'Authors post' );
		$on_page = $this->update_for( $page );
		$on_post = $this->update_for( $post );
		$new_page = $this->proposal( array( 'operation' => 'create', 'type' => 'page', 'title' => 'New page', 'status' => 'draft' ) );
		$new_post = $this->proposal( array( 'operation' => 'create', 'type' => 'post', 'title' => 'New post', 'status' => 'draft' ) );

		$expected = array(
			'admin'       => array( $on_page, $on_post, $new_page, $new_post ),
			'editor'      => array( $on_page, $on_post, $new_page, $new_post ),
			'author'      => array( $on_post, $new_post ),
			'contributor' => array(),
		);
		foreach ( $expected as $who => $ids ) {
			$html = $this->render( $this->$who );
			foreach ( array( $on_page, $on_post, $new_page, $new_post ) as $id ) {
				$this->assertSame( in_array( $id, $ids, true ), '' !== $this->row( $html, $id ), $who . ' / proposal ' . $id );
			}
		}
		$this->assertStringNotContainsString( 'Admins page', $this->render( $this->author ), 'no title of a page they cannot edit' );
		$this->assertStringContainsString( 'No proposals', $this->render( $this->contributor ) );
	}

	public function test_a_user_without_edit_posts_cannot_open_the_screen(): void {
		$this->expectException( \WPDieException::class );
		$this->render( $this->subscriber );
	}

	public function test_tabs_pending_stale_and_decided(): void {
		$pending  = $this->update_for( $this->page( 'page', 0, 'P-page' ) );
		$changed  = $this->update_for( $this->page( 'page', 0, 'C-page' ) );
		wp_update_post( wp_slash( array( 'ID' => ( new Proposals() )->data( ( new Proposals() )->find( $changed ) )['target'], 'post_content' => 'edited' ) ) );
		$stored   = $this->update_for( $this->page( 'page', 0, 'S-page' ) );
		( new Proposals() )->set_status( $stored, Proposals::STALE );
		$approved = $this->update_for( $this->page( 'page', 0, 'A-page' ) );
		( new Proposals() )->set_status( $approved, Proposals::APPROVED, $this->editor2 );
		$rejected = $this->update_for( $this->page( 'page', 0, 'R-page' ) );
		( new Proposals() )->set_status( $rejected, Proposals::REJECTED, $this->editor2, 'Not the brand blue' );

		$default = $this->render( $this->editor );
		$this->assertSame( $default, $this->render( $this->editor, array( 'status' => 'pending' ) ), 'pending is the default' );
		$this->assertSame( array( true, false, false, false, false ), $this->present( $default, array( $pending, $changed, $stored, $approved, $rejected ) ) );

		$stale = $this->render( $this->editor, array( 'status' => 'stale' ) );
		$this->assertSame( array( false, true, true, false, false ), $this->present( $stale, array( $pending, $changed, $stored, $approved, $rejected ) ), 'stored and computed' );

		$decided = $this->render( $this->editor, array( 'status' => 'decided' ) );
		$this->assertSame( array( false, false, false, true, true ), $this->present( $decided, array( $pending, $changed, $stored, $approved, $rejected ) ) );
		$this->assertStringContainsString( 'Not the brand blue', $this->row( $decided, $rejected ) );
		$this->assertStringContainsString( esc_html( get_userdata( $this->editor2 )->display_name ), $this->row( $decided, $rejected ) );
		$this->assertStringNotContainsString( 'name="action" value="nexoforge_approve_proposal"', $decided, 'no actions on decided ones' );

		$this->assertSame( $default, $this->render( $this->editor, array( 'status' => 'bogus' ) ), 'an unknown tab is the default' );
		foreach ( array( 'pending', 'stale', 'decided' ) as $tab ) {
			$this->assertStringContainsString( ProposalsScreen::url( $tab ) === '' ? 'x' : esc_url( ProposalsScreen::url( $tab ) ), $default );
		}
	}

	/** @param list<int> $ids @return list<bool> */
	private function present( string $html, array $ids ): array {
		return array_map( fn( int $id ) => '' !== $this->row( $html, $id ), $ids );
	}

	public function test_a_row_shows_target_operation_reason_time_summary_preview_and_actions(): void {
		$page = $this->page( 'page', 0, 'The target' );
		$id   = $this->update_for( $page, array( 'reason' => 'Because the client asked.' ) );

		$row = $this->row( $this->render( $this->editor ), $id );

		$this->assertStringContainsString( 'The target', $row );
		$this->assertStringContainsString( esc_url( get_edit_post_link( $page->ID, 'raw' ) ), $row, 'link to the target' );
		$this->assertStringContainsString( 'Update', $row );
		$this->assertStringContainsString( 'Because the client asked.', $row );
		$this->assertStringContainsString( esc_html( get_date_from_gmt( ( new Proposals() )->find( $id )->post_date_gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ), $row );
		$this->assertStringContainsString( 'Update page #' . $page->ID . ': content.', $row, 'what changes, when there is no module summary' );
		$this->assertStringContainsString( esc_url( Preview::open_url( $id ) ), $row, 'preview link' );
		$this->assertStringContainsString( 'value="nexoforge_approve_proposal"', $row );
		$this->assertStringContainsString( 'value="nexoforge_reject_proposal"', $row );
		$this->assertStringContainsString( 'name="comment"', $row );
		$this->assertStringContainsString( 'name="proposal_id" value="' . $id . '"', $row );
		$this->assertStringContainsString( 'Open in editor', $row );
	}

	public function test_the_nonces_in_a_row_are_bound_to_the_proposal_and_the_user(): void {
		$id    = $this->update_for( $this->page() );
		$other = $this->update_for( $this->page( 'page', 0, 'Other' ) );

		$row = $this->row( $this->render( $this->editor ), $id );

		$this->assertSame( 2, preg_match_all( '#name="_wpnonce" value="([^"]+)"#', $row, $m ) );
		wp_set_current_user( $this->editor );
		$this->assertSame( 1, wp_verify_nonce( $m[1][0], 'nexoforge_approve_proposal' . $id ) );
		$this->assertSame( 1, wp_verify_nonce( $m[1][1], 'nexoforge_reject_proposal' . $id ) );
		$this->assertFalse( wp_verify_nonce( $m[1][0], 'nexoforge_approve_proposal' . $other ) );
		wp_set_current_user( $this->editor2 );
		$this->assertFalse( wp_verify_nonce( $m[1][0], 'nexoforge_approve_proposal' . $id ), 'another user\'s nonce' );
	}

	public function test_rows_per_operation_have_their_own_wording_and_no_editor_link_for_a_new_page(): void {
		$page     = $this->page( 'page', 0, 'To delete' );
		$create   = $this->proposal( array( 'operation' => 'create', 'type' => 'page', 'title' => 'Fresh page', 'status' => 'draft' ) );
		wp_set_current_user( $this->admin );
		$snapshot = ( new Snapshots() )->take( $page->ID, 'update' );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => 'v2' ) ) );
		$delete   = $this->proposal( array( 'operation' => 'delete', 'target' => $this->fresh( $page->ID ) ) );
		$rollback = $this->proposal( array( 'operation' => 'rollback', 'target' => $this->fresh( $page->ID ), 'snapshot_id' => $snapshot ) );
		$html     = $this->render( $this->editor );

		$this->assertStringContainsString( 'Move page #' . $page->ID . ' to the trash.', $this->row( $html, $delete ) );
		$this->assertStringContainsString( 'Restore page #' . $page->ID . ' from snapshot #' . $snapshot . '.', $this->row( $html, $rollback ) );
		$this->assertStringContainsString( 'Fresh page', $this->row( $html, $create ) );
		$this->assertStringNotContainsString( 'Open in editor', $this->row( $html, $create ) );
		$this->assertStringContainsString( 'Create page', $this->row( $html, $create ) );
	}

	public function test_a_row_in_the_applying_state_explains_it_and_can_be_approved_again_or_rejected(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );

		$row = $this->row( $this->render( $this->editor ), $id );

		$this->assertNotSame( '', $row, 'listed under Pending: it needs a person' );
		$this->assertStringContainsString( 'did not finish', $row );
		$this->assertStringContainsString( 'check the page', strtolower( $row ) );
		$this->assertStringContainsString( 'nexoforge_approve_proposal', $row, 'approving again records it, or applies it once when the page was not touched' );
		$this->assertStringContainsString( 'nexoforge_reject_proposal', $row );
		$this->assertSame( '', $this->row( $this->render( $this->editor, array( 'status' => 'stale' ) ), $id ) );
	}

	public function test_a_new_page_in_the_applying_state_can_be_approved_again_to_finalize(): void {
		$id = $this->proposal( array( 'operation' => 'create', 'type' => 'page', 'title' => 'Fin', 'status' => 'draft' ) );
		( new Proposals() )->set_status( $id, Proposals::APPLYING, $this->editor );

		$row = $this->row( $this->render( $this->editor ), $id );

		$this->assertStringContainsString( 'nexoforge_approve_proposal', $row, 'the retry looks for the page it made and finalizes' );
	}

	public function test_the_bubble_says_500_plus_when_the_scan_limit_was_hit(): void {
		$page = $this->page();
		$this->update_for( $page );
		$this->update_for( $page );
		$this->update_for( $page );
		add_filter( 'nexoforge_proposal_scan_limit', static fn() => 2 );
		Review::flush_cache();
		wp_set_current_user( $this->editor );

		$this->assertStringContainsString( '<span class="awaiting-mod">2+</span>', ProposalsScreen::bubble() );
	}

	public function test_the_first_submenu_of_nexoforge_is_plain_and_the_bubble_only_sits_on_the_parent_and_proposals(): void {
		$this->update_for( $this->page() );

		$items = $this->menus_for( $this->admin )['submenu']['nexoforge'];

		$this->assertSame( 'NexoForge', $items[0][0], 'no bubble copied from the parent' );
		$this->assertSame( 'nexoforge', $items[0][2] );
		$this->assertSame( ProposalsScreen::SLUG, $items[1][2] );
		$this->assertStringContainsString( 'awaiting-mod', $items[1][0] );
		$this->assertCount( 2, $items );
	}

	public function test_a_stale_row_can_only_be_rejected(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => 'edited' ) ) );

		$row = $this->row( $this->render( $this->editor, array( 'status' => 'stale' ) ), $id );

		$this->assertStringNotContainsString( 'nexoforge_approve_proposal', $row );
		$this->assertStringContainsString( 'nexoforge_reject_proposal', $row );
		$this->assertStringContainsString( 'changed', strtolower( $row ), 'says why' );
	}

	public function test_ai_supplied_text_is_escaped_everywhere(): void {
		$page = $this->page( 'page', 0, 'Safe title' );
		$id   = $this->update_for( $page );
		$evil = '<img src=x onerror=alert(1)><script>alert(2)</script>';
		update_post_meta( $id, '_nexoforge_proposal_reason', wp_slash( $evil ) );
		$new  = $this->proposal( array( 'operation' => 'create', 'type' => 'page', 'title' => 'x', 'status' => 'draft' ) );
		wp_update_post( array( 'ID' => $new, 'post_title' => $evil ) );
		$done = $this->update_for( $this->page( 'page', 0, 'Done' ) );
		( new Proposals() )->set_status( $done, Proposals::REJECTED, $this->editor, 'x' );
		update_post_meta( $done, '_nexoforge_proposal_comment', wp_slash( $evil ) );

		foreach ( array( 'pending', 'decided' ) as $tab ) {
			$html = $this->render( $this->admin, array( 'status' => $tab ) );
			$this->assertStringNotContainsString( '<img src=x', $html, $tab );
			$this->assertStringNotContainsString( '<script>alert', $html, $tab );
		}
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $this->render( $this->admin ) );
	}

	/** @group divi */
	public function test_the_row_shows_the_escaped_change_summary_of_the_modules(): void {
		$tree = static fn( string $html ) => array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array(
			array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) ),
		) ) ) ) ) ) );
		wp_set_current_user( $this->admin );
		$old = ( new ContentPipeline() )->prepare( $tree( '<p>Old words</p>' ) );
		$new = ( new ContentPipeline() )->prepare( $tree( '<p>New words &amp; <b>bold</b></p>' ) );
		$this->assertNotWPError( $old );
		$this->assertNotWPError( $new );
		$page = $this->page( 'page', 0, 'Divi page', $old->markup );
		$id   = $this->update_for( $page, array( 'prepared' => new PreparedContent( $new->markup, array(), PreparedContent::fingerprint( $old->markup ) ) ) );

		$summary = Diff::for_proposal( ( new Proposals() )->find( $id ) );
		$this->assertNotNull( $summary );
		$this->assertNotSame( array(), $summary['changes'] );
		$row = $this->row( $this->render( $this->editor ), $id );

		$this->assertStringContainsString( esc_html( Diff::render( $summary['changes'] ) ), $row );
		$this->assertStringContainsString( 'New words', $row );
	}

	/* ---------- approve / reject actions ---------- */

	public function test_approve_applies_redirects_back_and_shows_a_notice(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		wp_set_current_user( $this->editor );

		$location = $this->act( 'approve_proposal', $id );

		$this->assertStringStartsWith( admin_url( 'admin.php' ), $location );
		$this->assertStringContainsString( 'page=' . ProposalsScreen::SLUG, $location );
		$this->assertSame( self::PROPOSED, $this->fresh( $page->ID )->post_content );
		$this->assertSame( 'approved', $this->status( $id ) );
		$html = $this->render( $this->editor );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'approved', $html );
		$this->assertStringNotContainsString( 'notice-success', $this->render( $this->editor ), 'shown once' );
	}

	public function test_approve_requires_the_right_nonce_and_capability_and_changes_nothing_otherwise(): void {
		$page  = $this->page();
		$id    = $this->update_for( $page );
		$other = $this->update_for( $this->page( 'page', 0, 'Other' ) );

		$attempts = array(
			'no nonce'              => array( $this->editor, '' ),
			'bad nonce'             => array( $this->editor, 'bad' ),
			'nonce of another proposal' => array( $this->editor, $this->nonce_of( $this->editor, 'nexoforge_approve_proposal' . $other ) ),
			'reject nonce'          => array( $this->editor, $this->nonce_of( $this->editor, 'nexoforge_reject_proposal' . $id ) ),
			'nonce of another user' => array( $this->editor, $this->nonce_of( $this->editor2, 'nexoforge_approve_proposal' . $id ) ),
			'author (cannot edit)'  => array( $this->author, null ),
			'contributor'           => array( $this->contributor, null ),
			'subscriber'            => array( $this->subscriber, null ),
			'anonymous'             => array( 0, null ),
		);
		foreach ( $attempts as $label => list( $user, $nonce ) ) {
			wp_set_current_user( $user );
			try {
				$this->act( 'approve_proposal', $id, array(), $nonce );
				$this->fail( $label . ' was accepted' );
			} catch ( \WPDieException $e ) {
				$this->assertNotSame( '', $e->getMessage(), $label );
			}
		}
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
		$this->assertSame( array( 'pending', 'pending' ), array( $this->status( $id ), $this->status( $other ) ) );
		$this->assertCount( 0, ( new Snapshots() )->for_post( $page->ID ) );
	}

	private function nonce_of( int $user, string $action ): string {
		wp_set_current_user( $user );
		return wp_create_nonce( $action );
	}

	public function test_a_double_submit_applies_once_and_the_second_shows_an_error(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		wp_set_current_user( $this->editor );

		$this->act( 'approve_proposal', $id );
		$this->act( 'approve_proposal', $id );

		$this->assertCount( 1, ( new Snapshots() )->for_post( $page->ID ) );
		$this->assertStringContainsString( 'notice-error', $this->render( $this->editor ) );
	}

	public function test_approving_a_stale_proposal_from_a_form_is_refused_with_a_notice(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => 'edited' ) ) );
		wp_set_current_user( $this->editor );

		$this->act( 'approve_proposal', $id );

		$this->assertSame( 'edited', $this->fresh( $page->ID )->post_content );
		$this->assertSame( 'stale', $this->status( $id ) );
		$this->assertStringContainsString( 'notice-error', $this->render( $this->editor ) );
	}

	public function test_a_new_page_approved_from_the_form_says_it_was_created_and_links_to_it(): void {
		$id = $this->proposal( array( 'operation' => 'create', 'type' => 'page', 'title' => 'From a form', 'status' => 'draft' ) );
		wp_set_current_user( $this->editor );
		$this->act( 'approve_proposal', $id );

		$created = ( new Proposals() )->data( $this->fresh( $id ) )['applied'];
		$this->assertSame( 'From a form', get_the_title( $created ) );
		$row = $this->row( $this->render( $this->editor, array( 'status' => 'decided' ) ), $id );
		$this->assertStringContainsString( esc_url( get_edit_post_link( $created, 'raw' ) ), $row );
	}

	public function test_reject_stores_the_comment_and_requires_its_own_nonce_and_capability(): void {
		$page = $this->page();
		$id   = $this->update_for( $page );

		foreach ( array( array( $this->editor, $this->nonce_of( $this->editor, 'nexoforge_approve_proposal' . $id ) ), array( $this->author, null ), array( $this->editor, 'bad' ) ) as list( $user, $nonce ) ) {
			wp_set_current_user( $user );
			try {
				$this->act( 'reject_proposal', $id, array( 'comment' => 'nope' ), $nonce );
				$this->fail( 'reject accepted' );
			} catch ( \WPDieException $e ) {
				$this->assertSame( 'pending', $this->status( $id ) );
			}
		}

		wp_set_current_user( $this->editor );
		$location = $this->act( 'reject_proposal', $id, array( 'comment' => "Please keep it short.\n<b>x</b>" ) );

		$this->assertStringContainsString( 'page=' . ProposalsScreen::SLUG, $location );
		$data = ( new Proposals() )->data( $this->fresh( $id ) );
		$this->assertSame( array( 'rejected', $this->editor, "Please keep it short.\nx" ), array( $data['status'], $data['reviewer'], $data['comment'] ) );
		$this->assertSame( self::LIVE, $this->fresh( $page->ID )->post_content );
		$this->assertStringContainsString( 'notice-success', $this->render( $this->editor ) );
	}

	public function test_a_missing_proposal_id_is_refused(): void {
		wp_set_current_user( $this->editor );
		$this->expectException( \WPDieException::class );
		$this->act( 'approve_proposal', 999999 );
	}

	/** The tab a review_url points to, as the `status` it carries (pending when it has none). */
	private function tab_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return (string) ( $query['status'] ?? 'pending' );
	}

	public function test_review_url_points_to_the_tab_that_renders_the_row_for_every_state(): void {
		$cases = array();

		$cases['pending'] = array( $this->update_for( $this->page( 'page', 0, 'P1' ) ), 'pending' );

		$stale_page = $this->page( 'page', 0, 'P2' );
		$stale      = $this->update_for( $stale_page );
		wp_update_post( wp_slash( array( 'ID' => $stale_page->ID, 'post_content' => '<!-- wp:paragraph --><p>Edited meanwhile</p><!-- /wp:paragraph -->' ) ) );
		$cases['stale'] = array( $stale, 'stale' );

		$approved = $this->update_for( $this->page( 'page', 0, 'P3' ) );
		( new Proposals() )->set_status( $approved, Proposals::APPROVED, $this->editor );
		$cases['approved'] = array( $approved, 'decided' );

		$rejected = $this->update_for( $this->page( 'page', 0, 'P4' ) );
		( new Proposals() )->set_status( $rejected, Proposals::REJECTED, $this->editor );
		$cases['rejected'] = array( $rejected, 'decided' );

		$applying = $this->update_for( $this->page( 'page', 0, 'P5' ) );
		( new Proposals() )->set_status( $applying, Proposals::APPLYING, $this->editor );
		$cases['applying'] = array( $applying, 'pending' );

		foreach ( $cases as $name => [ $id, $tab ] ) {
			clean_post_cache( $id );
			$url = ProposalsScreen::review_url( $id );
			$this->assertSame( $tab, $this->tab_of( $url ), $name . ': tab' );
			$this->assertStringEndsWith( '#nexoforge-proposal-' . $id, $url, $name . ': anchor' );
			$get  = 'pending' === $this->tab_of( $url ) ? array() : array( 'status' => $this->tab_of( $url ) );
			$html = $this->render( $this->editor, $get );
			$this->assertStringContainsString( 'id="nexoforge-proposal-' . $id . '"', $html, $name . ': the row is on the tab the link opens' );
		}
	}

	public function test_review_url_accepts_the_post_the_caller_already_has(): void {
		$id   = $this->update_for( $this->page() );
		$post = get_post( $id );
		$this->assertSame( ProposalsScreen::review_url( $id ), ProposalsScreen::review_url( $id, $post ) );
	}
}
