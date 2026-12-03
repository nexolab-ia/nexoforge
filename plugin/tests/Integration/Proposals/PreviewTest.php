<?php

namespace NexoForge\Tests\Integration\Proposals;

use NexoForge\Access\AiUser;
use NexoForge\Content\ContentPipeline;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Preview;
use NexoForge\Proposals\Proposals;
use NexoForge\Snapshots\Snapshots;
use WP_UnitTestCase;

/** Thrown by the wp_redirect filter so a handler that ends with exit can be tested. */
final class PreviewRedirect extends \Exception {}

/**
 * S5.4 / S7 (and S2): previewing a proposal without applying it. Existing pages go through core's
 * `the_preview` filter (nothing is written); a new page goes through a hidden draft clone.
 */
final class PreviewTest extends WP_UnitTestCase {

	private const LIVE     = '<!-- wp:paragraph --><p>LIVE-MARK</p><!-- /wp:paragraph -->';
	private const PROPOSED = '<!-- wp:paragraph --><p>PROPOSED-MARK</p><!-- /wp:paragraph -->';

	private int $ai       = 0;
	private int $admin    = 0;
	private int $editor   = 0;
	private int $editor2  = 0;
	private int $author   = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( AiUser::ACCESS_OPTION );
		$this->ai      = ( new AiUser() )->create_ai_user();
		$this->admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->editor2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->author  = self::factory()->user->create( array( 'role' => 'author' ) );
		// A front-end request makes Divi's AI app ask api.wordpress.org for the language list (when its transient is not cached): not in tests.
		add_filter( 'translations_api', static fn() => array( 'translations' => array() ) );
	}

	public function test_register_wires_every_preview_hook(): void {
		$preview = new \NexoForge\Proposals\Preview();
		$preview->register();

		$this->assertSame( 1, has_action( 'template_redirect', array( $preview, 'handle_closed' ) ), 'closed page answers before WordPress renders its 404' );
		$this->assertSame( 20, has_filter( 'the_preview', array( $preview, 'filter_preview' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_' . \NexoForge\Proposals\Preview::ACTION, array( $preview, 'handle_open' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_nopriv_' . \NexoForge\Proposals\Preview::ACTION, array( $preview, 'handle_open' ) ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'wp_redirect' );
		remove_all_filters( 'nonce_life' );
		remove_all_filters( 'translations_api' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST = array();
		wp_set_current_user( 0 );
		$_GET = array();
		parent::tear_down();
	}

	private function page( string $status = 'publish', string $content = self::LIVE, string $title = 'Live title' ): \WP_Post {
		wp_set_current_user( $this->admin );
		$id = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_title' => $title, 'post_status' => $status, 'post_content' => $content ) ) );
		return get_post( $id );
	}

	/** A proposal written by the AI user. @param array<string,mixed> $args */
	private function proposal( array $args ): int {
		wp_set_current_user( $this->ai );
		if ( ! array_key_exists( 'prepared', $args ) && in_array( $args['operation'], array( 'create', 'update' ), true ) && ! isset( $args['no_body'] ) ) {
			$args['prepared'] = new PreparedContent( self::PROPOSED );
		}
		unset( $args['no_body'] );
		$id = ( new Proposals() )->create( $args );
		$this->assertIsInt( $id );
		return $id;
	}

	private function update_proposal( \WP_Post $page, array $extra = array() ): int {
		return $this->proposal( array( 'operation' => 'update', 'target' => $page ) + $extra );
	}

	/** What a visitor gets: the title and content of the main post, '404', or 'DIED <code>: message' when WordPress stops. */
	private function visit( string $url, int $user ): string {
		wp_set_current_user( $user );
		try {
			$this->go_to( $url );
		} catch ( \WPDieException $e ) {
			return 'DIED: ' . $e->getMessage();
		}
		if ( is_404() ) {
			return '404';
		}
		ob_start();
		while ( have_posts() ) {
			the_post();
			echo get_the_title(), ' | ';
			the_content();
		}
		return (string) ob_get_clean();
	}

	/** The whole page as the theme prints it (the template loader, like a real request). */
	private function full_page( string $url, int $user ): string {
		wp_set_current_user( $user );
		$this->go_to( $url );
		add_filter( 'wp_using_themes', '__return_true' );
		add_filter( 'redirect_canonical', '__return_false' ); // the test URLs are not the pretty permalinks
		$level = ob_get_level();
		ob_start();
		try {
			include ABSPATH . WPINC . '/template-loader.php';
		} finally {
			while ( ob_get_level() > $level + 1 ) { // buffers the theme opened and left open
				ob_end_flush();
			}
			$html = (string) ob_get_clean();
			remove_filter( 'wp_using_themes', '__return_true' );
			remove_filter( 'redirect_canonical', '__return_false' );
		}
		return $html;
	}

	private function url_for( int $proposal, int $user ): string {
		wp_set_current_user( $user );
		$url = ( new Preview() )->url( $proposal );
		$this->assertIsString( $url );
		return $url;
	}

	/** @return array<string,string> */
	private function query( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		return $q;
	}

	private function nonce_url( \WP_Post $page, int $proposal, string $nonce ): string {
		return (string) get_preview_post_link( $page, array( Preview::PARAM => $proposal, Preview::NONCE_PARAM => $nonce ) );
	}

	/** Everything a preview must not change: posts, postmeta and options. */
	private function fingerprint(): array {
		global $wpdb;
		$rows = static fn( string $sql ): string => md5( (string) wp_json_encode( $wpdb->get_results( $sql, ARRAY_A ) ) );
		return array(
			'posts'    => $rows( "SELECT * FROM {$wpdb->posts} ORDER BY ID" ),
			'postmeta' => $rows( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id" ),
			'options'  => array_map( 'md5', wp_list_pluck( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' ORDER BY option_name", OBJECT_K ), 'option_value' ) ),
		);
	}

	/**
	 * Divi writes a few one-time options on the first front-end request of a site, any request (a plain visit
	 * of the live page does it too). Done first, so the fingerprint isolates what a preview itself writes.
	 */
	private function warm_up( \WP_Post $page ): void {
		$this->visit( get_permalink( $page->ID ), 0 );
		$this->assertStringContainsString( 'LIVE', $this->visit( get_permalink( $page->ID ), 0 ) );
	}

	/* ---------- the URL ---------- */

	public function test_the_url_is_the_targets_preview_link_plus_the_proposal_and_a_nonce_bound_to_the_user(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );

		$url = $this->url_for( $id, $this->editor );

		$expected = (string) get_preview_post_link( $page, array( Preview::PARAM => $id, Preview::NONCE_PARAM => wp_create_nonce( 'nexoforge_preview_' . $id ) ) );
		$this->assertSame( $expected, $url );
		$query = $this->query( $url );
		$this->assertSame( 'true', $query['preview'] );
		$this->assertSame( (string) $id, $query[ Preview::PARAM ] );
		$this->assertNotSame( $url, $this->url_for( $id, $this->editor2 ), 'the nonce depends on the user' );
		$this->assertSame( 'nexoforge_proposal', Preview::PARAM );
		$this->assertSame( 'nexoforge_nonce', Preview::NONCE_PARAM );
	}

	public function test_no_direct_url_for_a_new_page_nor_for_someone_who_cannot_edit_the_target_nor_for_a_missing_proposal(): void {
		$page   = $this->page();
		$update = $this->update_proposal( $page );
		$create = $this->proposal( array( 'operation' => 'create', 'type' => 'page', 'title' => 'N', 'status' => 'draft' ) );

		wp_set_current_user( $this->editor );
		$this->assertNull( ( new Preview() )->url( $create ), 'a new page needs launch() to build its clone' );
		$this->assertNull( ( new Preview() )->url( 999999 ) );
		$this->assertNull( ( new Preview() )->url( $page->ID ), 'a page id is not a proposal' );
		wp_set_current_user( $this->author );
		$this->assertNull( ( new Preview() )->url( $update ) );
		wp_set_current_user( 0 );
		$this->assertNull( ( new Preview() )->url( $update ) );
	}

	/* ---------- who sees what ---------- */

	public function test_an_approver_who_can_edit_the_page_sees_the_proposed_content_and_title(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page, array( 'title' => 'Proposed title' ) );

		foreach ( array( $this->editor, $this->admin ) as $user ) {
			$html = $this->visit( $this->url_for( $id, $user ), $user );
			$this->assertStringContainsString( 'PROPOSED-MARK', $html );
			$this->assertStringNotContainsString( 'LIVE-MARK', $html );
			$this->assertStringStartsWith( 'Proposed title |', $html );
		}
	}

	public function test_a_title_only_update_previews_the_live_content_with_the_new_title(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page, array( 'title' => 'Only title', 'no_body' => true ) );

		$html = $this->visit( $this->url_for( $id, $this->editor ), $this->editor );

		$this->assertStringStartsWith( 'Only title | ', $html );
		$this->assertStringContainsString( 'LIVE-MARK', $html );
	}

	public function test_any_status_of_a_proposal_can_be_previewed_as_history(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );

		foreach ( array( Proposals::PENDING, Proposals::STALE, Proposals::APPROVED, Proposals::REJECTED ) as $status ) {
			( new Proposals() )->set_status( $id, $status );
			$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $this->url_for( $id, $this->editor ), $this->editor ), $status );
		}
	}

	public function test_a_rollback_previews_the_snapshot_content_and_title(): void {
		$page = $this->page( 'publish', 'OLD-CONTENT', 'Old title' );
		wp_set_current_user( $this->admin );
		$snapshot = ( new Snapshots() )->take( $page->ID, 'before' );
		$this->assertIsInt( $snapshot );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => self::LIVE, 'post_title' => 'Live title' ) ) );
		$id = $this->proposal( array( 'operation' => 'rollback', 'target' => get_post( $page->ID ), 'snapshot_id' => $snapshot ) );

		$html = $this->visit( $this->url_for( $id, $this->editor ), $this->editor );

		$this->assertStringContainsString( 'OLD-CONTENT', $html );
		$this->assertStringNotContainsString( 'LIVE-MARK', $html );
		$this->assertStringStartsWith( 'Old title |', $html );
	}

	public function test_a_deletion_shows_a_clear_notice_and_not_the_page(): void {
		$page = $this->page();
		$id   = $this->proposal( array( 'operation' => 'delete', 'target' => $page ) );

		$result = $this->visit( $this->url_for( $id, $this->editor ), $this->editor );

		$this->assertStringStartsWith( 'DIED:', $result );
		$this->assertStringContainsString( 'This page would be moved to the trash', $result );
		$this->assertStringContainsString( 'Nothing was deleted', $result );
		$this->assertStringContainsString( 'Live title', $result );
		$this->assertStringNotContainsString( 'LIVE-MARK', $result );
		$this->assertSame( 'publish', get_post_status( $page->ID ), 'nothing was trashed' );
	}

	public function test_users_who_cannot_edit_the_page_and_anonymous_get_the_normal_page_with_no_proposal_content(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page, array( 'title' => 'Proposed title' ) );
		$url  = $this->url_for( $id, $this->editor ); // a valid link, handed to the wrong person

		foreach ( array( $this->author, 0 ) as $user ) {
			$html = $this->visit( $url, $user );
			$this->assertStringContainsString( 'LIVE-MARK', $html, 'user ' . $user );
			$this->assertStringNotContainsString( 'PROPOSED-MARK', $html, 'user ' . $user );
			$this->assertStringNotContainsString( 'Proposed title', $html, 'user ' . $user );
		}
	}

	public function test_an_unpublished_target_is_not_found_for_those_users(): void {
		$page = $this->page( 'draft' );
		$id   = $this->update_proposal( $page );
		$url  = $this->url_for( $id, $this->editor );

		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $url, $this->editor ) );
		$this->assertSame( '404', $this->visit( $url, $this->author ) );
		$this->assertSame( '404', $this->visit( $url, 0 ) );
	}

	public function test_a_wrong_missing_foreign_or_expired_nonce_is_refused_for_a_user_who_can_edit(): void {
		$page  = $this->page();
		$id    = $this->update_proposal( $page );
		$other = $this->update_proposal( $page );
		wp_set_current_user( $this->editor );
		$mine  = wp_create_nonce( 'nexoforge_preview_' . $id );
		$cases = array(
			'garbage'              => $this->nonce_url( $page, $id, 'abc1234567' ),
			'empty'                => $this->nonce_url( $page, $id, '' ),
			'another proposal'     => $this->nonce_url( $page, $id, wp_create_nonce( 'nexoforge_preview_' . $other ) ),
			'another action'       => $this->nonce_url( $page, $id, wp_create_nonce( 'post_preview_' . $page->ID ) ),
			'another user'         => $this->url_for( $id, $this->editor2 ),
		);
		foreach ( $cases as $name => $url ) {
			$result = $this->visit( $url, $this->editor );
			$this->assertStringStartsWith( 'DIED:', $result, $name );
			$this->assertStringContainsString( 'This preview link is not valid', $result, $name );
			$this->assertStringNotContainsString( 'PROPOSED-MARK', $result, $name );
		}

		$valid = $this->nonce_url( $page, $id, $mine );
		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $valid, $this->editor ) );
		add_filter( 'nonce_life', static fn() => 1 ); // the nonce made above is now from another tick: expired
		$result = $this->visit( $valid, $this->editor );
		remove_all_filters( 'nonce_life' );
		$this->assertStringContainsString( 'This preview link is not valid', $result );
	}

	public function test_a_proposal_cannot_be_previewed_on_another_page_or_when_it_does_not_exist(): void {
		$page  = $this->page();
		$other = $this->page( 'publish', self::LIVE, 'Other page' );
		$id    = $this->update_proposal( $page );
		wp_set_current_user( $this->editor );

		$result = $this->visit( $this->nonce_url( $other, $id, wp_create_nonce( 'nexoforge_preview_' . $id ) ), $this->editor );
		$this->assertStringContainsString( 'This preview link is not valid', $result );
		$this->assertStringNotContainsString( 'PROPOSED-MARK', $result );

		wp_set_current_user( $this->editor );
		$missing = $this->visit( $this->nonce_url( $page, 999999, wp_create_nonce( 'nexoforge_preview_999999' ) ), $this->editor );
		$this->assertStringContainsString( 'This preview link is not valid', $missing );
		$notprop = $this->visit( $this->nonce_url( $page, $other->ID, wp_create_nonce( 'nexoforge_preview_' . $other->ID ) ), $this->editor );
		$this->assertStringContainsString( 'This preview link is not valid', $notprop, 'a page id is not a proposal' );
	}

	public function test_without_preview_true_the_live_page_is_served_whoever_asks(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );
		$url  = remove_query_arg( 'preview', $this->url_for( $id, $this->editor ) );

		foreach ( array( $this->editor, $this->admin, 0 ) as $user ) {
			$html = $this->visit( $url, $user );
			$this->assertStringContainsString( 'LIVE-MARK', $html );
			$this->assertStringNotContainsString( 'PROPOSED-MARK', $html );
		}
	}

	/* ---------- it writes nothing ---------- */

	public function test_previewing_writes_no_post_meta_or_option(): void {
		$page     = $this->page();
		$update   = $this->update_proposal( $page, array( 'title' => 'Proposed title' ) );
		$delete   = $this->proposal( array( 'operation' => 'delete', 'target' => $page ) );
		$url      = $this->url_for( $update, $this->editor );
		$del_url  = $this->url_for( $delete, $this->editor );
		$live     = get_post( $page->ID );
		$this->warm_up( $page );
		$before = $this->fingerprint();

		$this->visit( $url, $this->editor );
		$this->visit( $del_url, $this->editor );
		$this->visit( $url, $this->author );
		$this->visit( $url, 0 );
		$this->visit( $this->nonce_url( $page, $update, 'bad' ), $this->editor );

		$this->assertSame( $before, $this->fingerprint() );
		$after = get_post( $page->ID );
		$this->assertSame( array( $live->post_content, $live->post_title, $live->post_modified_gmt ), array( $after->post_content, $after->post_title, $after->post_modified_gmt ) );
		$this->assertSame( array(), get_children( array( 'post_parent' => $page->ID, 'post_type' => 'revision' ) ), 'no autosave or revision' );
	}

	/** @group divi */
	public function test_previewing_a_divi_page_renders_the_proposal_and_writes_nothing_including_divi_caches(): void {
		wp_set_current_user( $this->admin );
		$tree     = static fn( string $html ) => array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array(
			array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) ),
		) ) ) ) ) ) );
		$live     = ( new ContentPipeline() )->prepare( $tree( '<p>DIVI-LIVE</p>' ) );
		$proposed = ( new ContentPipeline() )->prepare( $tree( '<p>DIVI-PROPOSED</p>' ) );
		$this->assertNotWPError( $live );
		$this->assertNotWPError( $proposed );
		$page = $this->page( 'publish', $live->markup );
		$id   = $this->update_proposal( $page, array( 'prepared' => $proposed ) );
		$url  = $this->url_for( $id, $this->editor );
		$cache_files = static function (): array {
			$out = array();
			$dir = WP_CONTENT_DIR . '/et-cache';
			if ( is_dir( $dir ) ) {
				foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
					$out[ $file->getPathname() ] = md5_file( $file->getPathname() );
				}
			}
			ksort( $out );
			return $out;
		};
		$this->warm_up( $page );
		$this->full_page( get_permalink( $page->ID ), 0 );
		$before = array( $this->fingerprint(), $cache_files() );
		$this->assertNotSame( array(), $before[1], 'the live render did fill Divi\'s cache, so the comparison below can see a write' );

		$html = $this->visit( $url, $this->editor );
		$full = $this->full_page( $url, $this->editor ); // theme, Theme Builder and Divi styles: where Divi would write its caches

		$this->assertStringContainsString( 'DIVI-PROPOSED', $html );
		$this->assertStringNotContainsString( 'DIVI-LIVE', $html );
		$this->assertStringContainsString( 'DIVI-PROPOSED', $full );
		$this->assertStringNotContainsString( 'DIVI-LIVE', $full );
		$this->assertSame( $before, array( $this->fingerprint(), $cache_files() ), 'posts, postmeta, options and Divi cache files unchanged' );
		$this->assertStringContainsString( 'DIVI-LIVE', $this->visit( get_permalink( $page->ID ), 0 ), 'the live page still shows its own content' );
	}

	/* ---------- headers ---------- */

	public function test_a_preview_request_is_not_cached_and_not_indexed(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );
		$url  = $this->url_for( $id, $this->editor );

		foreach ( array( $this->editor, $this->author, 0 ) as $user ) { // whoever asks: the URL itself must never be cached
			$this->visit( $url, $user );
			$headers = apply_filters( 'wp_headers', array( 'X-Pingback' => 'kept' ), $GLOBALS['wp'] );
			$this->assertStringContainsString( 'no-store', $headers['Cache-Control'], 'user ' . $user );
			$this->assertStringContainsString( 'no-cache', $headers['Cache-Control'] );
			$this->assertSame( 'noindex, nofollow', $headers['X-Robots-Tag'] );
			$this->assertSame( 'kept', $headers['X-Pingback'] );
			$this->assertArrayHasKey( 'Expires', $headers, 'the same headers nocache_headers() sends' );
			$robots = apply_filters( 'wp_robots', array() );
			$this->assertTrue( $robots['noindex'] );
			$this->assertTrue( $robots['nofollow'] );
		}

		$this->visit( get_permalink( $page->ID ), $this->editor );
		$headers = apply_filters( 'wp_headers', array( 'X-Pingback' => 'kept' ), $GLOBALS['wp'] );
		$this->assertArrayNotHasKey( 'X-Robots-Tag', $headers, 'ordinary pages are untouched' );
		$this->assertArrayNotHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );
	}

	/* ---------- the link for the AI and the reviewer ---------- */

	public function test_the_open_url_is_the_same_for_everybody_and_needs_no_nonce(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );

		$url = Preview::open_url( $id );

		$this->assertSame( admin_url( 'admin-post.php' ) . '?action=nexoforge_preview&proposal=' . $id, $url );
		$this->assertSame( $url, Preview::open_url( $id ) );
		$this->assertNull( Preview::open_url( 999999 ), 'not a proposal' );
		$this->assertNull( Preview::open_url( $page->ID ), 'a page id is not a proposal' );
	}

	public function test_opening_the_link_sends_the_reviewer_to_a_preview_with_their_own_nonce(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );
		add_filter( 'wp_redirect', static function ( $location ) {
			throw new PreviewRedirect( $location );
		} );

		foreach ( array( $this->editor, $this->editor2 ) as $user ) {
			wp_set_current_user( $user );
			$_GET = array( 'action' => Preview::ACTION, 'proposal' => (string) $id );
			try {
				( new Preview() )->handle_open();
				$this->fail( 'it must redirect' );
			} catch ( PreviewRedirect $redirect ) {
				$this->assertSame( ( new Preview() )->url( $id ), $redirect->getMessage() );
				$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $redirect->getMessage(), $user ) );
			}
		}
	}

	public function test_opening_the_link_logged_out_goes_to_the_login_and_without_edit_rights_is_refused(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );
		add_filter( 'wp_redirect', static function ( $location ) {
			throw new PreviewRedirect( $location );
		} );
		$_GET = array( 'action' => Preview::ACTION, 'proposal' => (string) $id );

		wp_set_current_user( 0 );
		try {
			( new Preview() )->handle_open();
			$this->fail( 'it must redirect to the login' );
		} catch ( PreviewRedirect $redirect ) {
			$this->assertStringContainsString( 'wp-login.php', $redirect->getMessage() );
		}

		wp_set_current_user( $this->author );
		$this->expectException( \WPDieException::class );
		$this->expectExceptionMessage( 'You are not allowed to preview this proposal.' );
		( new Preview() )->handle_open();
	}

	public function test_launch_refuses_a_missing_proposal_and_a_missing_target(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );
		wp_set_current_user( $this->editor );

		$this->assertSame( 'nexoforge_proposal_not_found', ( new Preview() )->launch( 999999 )->get_error_code() );
		$this->assertSame( 'nexoforge_proposal_not_found', ( new Preview() )->launch( $page->ID )->get_error_code() );
		wp_delete_post( $page->ID, true );
		$this->assertSame( 'nexoforge_preview_unavailable', ( new Preview() )->launch( $id )->get_error_code() );
	}

	/* ---------- a new page: the hidden draft clone ---------- */

	/** @return list<\WP_Post> */
	private function clones(): array {
		return get_posts( array( 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => Preview::CLONE_META, 'suppress_filters' => true ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	}

	private function create_proposal( string $type = 'page' ): int {
		return $this->proposal( array( 'operation' => 'create', 'type' => $type, 'title' => 'New landing', 'status' => 'publish' ) );
	}

	public function test_launching_a_new_page_makes_a_hidden_draft_with_divi_meta_that_the_approver_can_preview(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );

		$url = ( new Preview() )->create_clone( $id );

		$this->assertIsString( $url );
		$clones = $this->clones();
		$this->assertCount( 1, $clones );
		$clone = $clones[0];
		$this->assertSame( array( 'draft', 'page', 'New landing', self::PROPOSED, '' ), array( $clone->post_status, $clone->post_type, $clone->post_title, $clone->post_content, $clone->post_name ), 'a draft has no slug and is never private or public' );
		$this->assertSame( (string) $id, get_post_meta( $clone->ID, Preview::CLONE_META, true ) );
		$this->assertSame( array( 'on', 'on', 'off' ), array( get_post_meta( $clone->ID, '_et_pb_use_builder', true ), get_post_meta( $clone->ID, '_et_pb_use_divi_5', true ), get_post_meta( $clone->ID, '_et_pb_show_page_creation', true ) ), 'the same Divi meta as create-content' );
		$this->assertGreaterThan( time() + 60, (int) get_post_meta( $clone->ID, Preview::EXPIRES_META, true ) );
		$this->assertLessThanOrEqual( time() + Preview::TTL, (int) get_post_meta( $clone->ID, Preview::EXPIRES_META, true ) );
		$query = $this->query( $url );
		$this->assertSame( array( 'true', (string) $id ), array( $query['preview'], $query[ Preview::PARAM ] ) );
		$this->assertSame( (string) $clone->ID, $query['page_id'] ?? (string) $clone->ID );
		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $url, $this->editor ) );
	}

	public function test_the_clone_is_removed_after_its_preview_response(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		$url = ( new Preview() )->create_clone( $id );
		$this->assertCount( 1, $this->clones() );

		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $url, $this->editor ) );
		Preview::discard_served(); // what the shutdown hook runs at the end of that request

		$this->assertSame( array(), $this->clones() );
		$this->assertNotNull( ( new Proposals() )->find( $id ), 'the proposal stays' );
		Preview::discard_served(); // idempotent
	}

	public function test_a_clone_that_was_never_served_is_not_removed_by_the_shutdown_hook(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		( new Preview() )->create_clone( $id );

		Preview::discard_served();

		$this->assertCount( 1, $this->clones() );
	}

	public function test_launching_again_replaces_the_previous_clone_so_they_do_not_pile_up(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		( new Preview() )->create_clone( $id );
		( new Preview() )->create_clone( $id );
		$third = ( new Preview() )->create_clone( $id );

		$this->assertCount( 1, $this->clones() );
		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $third, $this->editor ) );
	}

	public function test_the_cleanup_removes_expired_clones_only(): void {
		$old = $this->create_proposal();
		$new = $this->create_proposal();
		wp_set_current_user( $this->editor );
		( new Preview() )->create_clone( $old );
		wp_set_current_user( $this->editor2 );
		( new Preview() )->create_clone( $new );
		$clones = $this->clones();
		$this->assertCount( 2, $clones );
		foreach ( $clones as $clone ) {
			if ( (string) $old === get_post_meta( $clone->ID, Preview::CLONE_META, true ) ) {
				update_post_meta( $clone->ID, Preview::EXPIRES_META, time() - 1 );
				$expired = $clone->ID;
			}
		}
		$plain = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$human = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		update_post_meta( $human, Preview::EXPIRES_META, time() - 1 ); // looks expired but is not a clone

		$this->assertSame( 1, Preview::sweep() );

		$this->assertNull( get_post( $expired ) );
		$this->assertCount( 1, $this->clones() );
		$this->assertNotNull( get_post( $plain ) );
		$this->assertNotNull( get_post( $human ), 'only posts that carry the clone marker are ever deleted' );
	}

	public function test_a_clone_that_somebody_published_is_never_deleted(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		( new Preview() )->create_clone( $id );
		$clone = $this->clones()[0];
		wp_update_post( array( 'ID' => $clone->ID, 'post_status' => 'publish' ) );
		update_post_meta( $clone->ID, Preview::EXPIRES_META, time() - 1 );

		$this->assertSame( 0, Preview::sweep() );
		$this->assertSame( 0, Preview::discard_for_proposal( $id ) );
		$this->assertNotNull( get_post( $clone->ID ) );
	}

	public function test_discard_for_proposal_removes_its_clones(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		( new Preview() )->create_clone( $id );

		$this->assertSame( 1, Preview::discard_for_proposal( $id ) );
		$this->assertSame( array(), $this->clones() );
	}

	public function test_only_the_approver_who_launched_it_sees_the_clone_and_it_is_not_public(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		$url = ( new Preview() )->create_clone( $id );

		$this->assertSame( '404', $this->visit( $url, 0 ) );
		$this->assertStringContainsString( 'This preview link is not valid', $this->visit( $url, $this->editor2 ), 'the nonce belongs to the first editor' );
		$this->assertSame( '404', $this->visit( $url, $this->author ) );
		$this->assertCount( 1, $this->clones(), 'refused requests do not delete it' );
		Preview::discard_served();
		$this->assertCount( 1, $this->clones() );
		$this->assertSame( array(), get_posts( array( 's' => 'PROPOSED-MARK', 'post_type' => 'page', 'post_status' => 'publish', 'suppress_filters' => false ) ) );
	}

	public function test_a_clone_page_is_not_served_for_another_proposal(): void {
		$one = $this->create_proposal();
		$two = $this->create_proposal();
		wp_set_current_user( $this->editor );
		( new Preview() )->create_clone( $one );
		$clone = $this->clones()[0];

		$result = $this->visit( $this->nonce_url( $clone, $two, wp_create_nonce( 'nexoforge_preview_' . $two ) ), $this->editor );

		$this->assertStringContainsString( 'This preview link is not valid', $result );
	}

	public function test_creating_a_page_needs_the_capability_to_create_that_type(): void {
		$page = $this->create_proposal( 'page' );
		$post = $this->create_proposal( 'post' );

		wp_set_current_user( $this->author ); // authors create posts, not pages
		$denied = ( new Preview() )->create_clone( $page );
		$this->assertSame( 'nexoforge_preview_forbidden', $denied->get_error_code() );
		$this->assertSame( 'You are not allowed to preview this proposal.', $denied->get_error_message() );
		$this->assertSame( array(), $this->clones() );

		$url = ( new Preview() )->create_clone( $post );
		$this->assertIsString( $url );
		$clone = $this->clones()[0];
		$this->assertSame( array( 'post', 'draft', $this->author ), array( $clone->post_type, $clone->post_status, (int) $clone->post_author ) );
		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $url, $this->author ), 'the approver can view the clone they are allowed to create' );

		wp_set_current_user( 0 );
		$this->assertSame( 'nexoforge_preview_forbidden', ( new Preview() )->create_clone( $post )->get_error_code() );
	}

	public function test_only_a_pending_or_stale_new_page_can_be_previewed(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );

		foreach ( array( Proposals::APPROVED, Proposals::REJECTED ) as $status ) {
			( new Proposals() )->set_status( $id, $status );
			$this->assertNull( Preview::open_url( $id ), $status );
			$this->assertSame( 'nexoforge_preview_unavailable', ( new Preview() )->create_clone( $id )->get_error_code(), $status );
		}
		( new Proposals() )->set_status( $id, Proposals::STALE );
		$this->assertNotNull( Preview::open_url( $id ) );
		$this->assertIsString( ( new Preview() )->create_clone( $id ) );
		$this->assertSame( array(), array_filter( $this->clones(), static fn( $c ) => 'draft' !== $c->post_status ), 'always a draft' );
	}

	/* ---------- the shared link never writes on a GET ---------- */

	/** @return array<string,int> */
	private function counts(): array {
		global $wpdb;
		return array(
			'posts'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ),
			'postmeta' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" ),
		);
	}

	/** Runs the admin-post handler; returns ['die' => message] or ['redirect' => location]. @return array<string,string> */
	private function open( int $proposal, int $user, bool $post = false, ?string $nonce = null ): array {
		wp_set_current_user( $user );
		$_GET  = $post ? array() : array( 'action' => Preview::ACTION, 'proposal' => (string) $proposal );
		$_POST = $post ? array( 'action' => Preview::ACTION, 'proposal' => (string) $proposal ) + ( null === $nonce ? array() : array( '_wpnonce' => $nonce ) ) : array();
		$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
		add_filter( 'wp_redirect', static function ( $location ) {
			throw new PreviewRedirect( $location );
		} );
		try {
			( new Preview() )->handle_open();
			return array( 'none' => '' );
		} catch ( \WPDieException $e ) {
			return array( 'die' => $e->getMessage() );
		} catch ( PreviewRedirect $e ) {
			return array( 'redirect' => $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}
	}

	public function test_opening_the_link_for_a_new_page_writes_nothing_and_asks_for_confirmation(): void {
		$id = $this->create_proposal();
		$this->warm_up( $this->page() );
		$before = $this->counts();
		$fp     = $this->fingerprint();

		$result = $this->open( $id, $this->editor );

		$this->assertSame( array( 'die' ), array_keys( $result ), 'a page, not a redirect' );
		$html = $result['die'];
		$this->assertStringContainsString( 'New landing', $html );
		$this->assertStringContainsString( '(Page)', $html );
		$this->assertStringContainsString( 'View preview', $html );
		$this->assertStringContainsString( 'method="post"', $html );
		$this->assertStringContainsString( 'name="action" value="nexoforge_preview"', $html );
		$this->assertStringContainsString( 'name="proposal" value="' . $id . '"', $html );
		$this->assertStringNotContainsString( 'PROPOSED-MARK', $html, 'no proposal content on the page' );
		$this->assertSame( 1, preg_match( '/name="_wpnonce" value="([^"]+)"/', $html, $m ) );
		$this->assertSame( 1, wp_verify_nonce( $m[1], 'nexoforge_open_' . $id ) );
		$this->assertSame( $before, $this->counts() );
		$this->assertSame( $fp, $this->fingerprint() );
		$this->assertSame( array(), $this->clones() );
	}

	public function test_the_confirmation_page_is_not_cached_not_indexed_and_not_framed(): void {
		$headers = Preview::confirmation_headers();

		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertSame( 'noindex, nofollow', $headers['X-Robots-Tag'] );
		$this->assertSame( 'DENY', $headers['X-Frame-Options'] );
		$this->assertArrayHasKey( 'Expires', $headers );
	}

	public function test_a_post_with_a_valid_nonce_creates_the_clone_and_redirects_to_its_preview(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		$nonce = wp_create_nonce( 'nexoforge_open_' . $id );

		$result = $this->open( $id, $this->editor, true, $nonce );

		$this->assertSame( array( 'redirect' ), array_keys( $result ) );
		$this->assertCount( 1, $this->clones() );
		$this->assertSame( 'draft', $this->clones()[0]->post_status );
		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $result['redirect'], $this->editor ) );
		$again = $this->open( $id, $this->editor, true, $nonce ); // refreshed, not piled up
		$this->assertSame( array( 'redirect' ), array_keys( $again ) );
		$this->assertCount( 1, $this->clones() );
	}

	public function test_a_post_with_a_missing_wrong_or_foreign_nonce_is_refused_and_creates_nothing(): void {
		$id    = $this->create_proposal();
		$other = $this->create_proposal();
		wp_set_current_user( $this->editor2 );
		$foreign = wp_create_nonce( 'nexoforge_open_' . $id );
		wp_set_current_user( $this->editor );
		$cases = array(
			'missing'          => null,
			'garbage'          => 'abc1234567',
			'another user'     => $foreign,
			'another proposal' => wp_create_nonce( 'nexoforge_open_' . $other ),
			'preview nonce'    => wp_create_nonce( 'nexoforge_preview_' . $id ),
		);
		$before = $this->counts();

		foreach ( $cases as $name => $nonce ) {
			$result = $this->open( $id, $this->editor, true, $nonce );
			$this->assertSame( array( 'die' ), array_keys( $result ), $name );
			$this->assertStringContainsString( 'This confirmation has expired', $result['die'], $name );
		}

		$this->assertSame( $before, $this->counts() );
		$this->assertSame( array(), $this->clones() );
	}

	public function test_unauthorised_users_get_the_same_refusal_on_get_and_post_and_nothing_is_created(): void {
		$id = $this->create_proposal( 'page' );
		wp_set_current_user( $this->author ); // authors cannot create pages
		$nonce  = wp_create_nonce( 'nexoforge_open_' . $id );
		$before = $this->counts();

		foreach ( array( false, true ) as $post ) {
			$result = $this->open( $id, $this->author, $post, $nonce );
			$this->assertSame( array( 'die' ), array_keys( $result ) );
			$this->assertStringContainsString( 'You are not allowed to preview this proposal.', $result['die'] );
			$this->assertStringNotContainsString( 'New landing', $result['die'] );
			$this->assertStringNotContainsString( 'View preview', $result['die'] );
		}
		$this->assertSame( $before, $this->counts() );
	}

	public function test_a_closed_new_page_proposal_has_no_confirmation_and_no_clone(): void {
		$id = $this->create_proposal();
		( new Proposals() )->set_status( $id, Proposals::REJECTED );
		wp_set_current_user( $this->editor );
		$nonce  = wp_create_nonce( 'nexoforge_open_' . $id );
		$before = $this->counts();

		foreach ( array( false, true ) as $post ) {
			$result = $this->open( $id, $this->editor, $post, $nonce );
			$this->assertStringContainsString( 'nothing to preview', $result['die'] );
		}
		$this->assertSame( $before, $this->counts() );
	}

	public function test_an_existing_page_still_redirects_on_a_get_without_writing(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );
		$this->warm_up( $page );
		$fp = $this->fingerprint();

		$result = $this->open( $id, $this->editor );

		$this->assertSame( array( 'redirect' ), array_keys( $result ) );
		wp_set_current_user( $this->editor );
		$this->assertSame( ( new Preview() )->url( $id ), $result['redirect'] );
		$this->assertSame( $fp, $this->fingerprint() );
	}

	public function test_launch_alone_creates_nothing_for_a_new_page(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		$before = $this->counts();

		$result = ( new Preview() )->launch( $id );

		$this->assertSame( Preview::CONFIRM, $result->get_error_code() );
		$this->assertSame( $before, $this->counts() );
	}

	public function test_the_cleanup_is_scheduled(): void {
		Preview::schedule();
		$this->assertNotFalse( wp_next_scheduled( Preview::CLEANUP_HOOK ) );
		$this->assertTrue( has_action( Preview::CLEANUP_HOOK ) !== false );
	}

	/* ---------- S2 (amended): a new page is previewed only by whoever can publish that type ---------- */

	public function test_a_contributor_who_can_create_but_not_publish_cannot_preview_a_new_page(): void {
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$id          = $this->create_proposal( 'post' );
		wp_set_current_user( $contributor );
		$type = get_post_type_object( 'post' );
		$this->assertTrue( current_user_can( $type->cap->create_posts ), 'the premise: contributors can create posts' );
		$this->assertFalse( current_user_can( $type->cap->publish_posts ) );
		$before = $this->counts();

		$this->assertSame( 'nexoforge_preview_forbidden', ( new Preview() )->launch( $id )->get_error_code() );
		$this->assertSame( 'nexoforge_preview_forbidden', ( new Preview() )->create_clone( $id )->get_error_code() );
		foreach ( array( false, true ) as $post ) {
			$result = $this->open( $id, $contributor, $post, wp_create_nonce( 'nexoforge_open_' . $id ) );
			$this->assertSame( array( 'die' ), array_keys( $result ) );
			$this->assertStringContainsString( 'You are not allowed to preview this proposal.', $result['die'] );
			$this->assertStringNotContainsString( 'New landing', $result['die'] );
			$this->assertStringNotContainsString( 'PROPOSED-MARK', $result['die'] );
		}
		$this->assertSame( $before, $this->counts() );
		$this->assertSame( array(), $this->clones() );
	}

	public function test_losing_the_publish_capability_invalidates_an_already_issued_clone_link(): void {
		$id = $this->create_proposal( 'post' );
		wp_set_current_user( $this->author );
		$url = ( new Preview() )->create_clone( $id );
		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $url, $this->author ) );
		$clone = $this->clones();
		$this->assertCount( 1, $clone );

		get_userdata( $this->author )->add_cap( 'publish_posts', false );
		wp_set_current_user( 0 ); // so the next visit loads the user again with the new capability
		$result = $this->visit( $url, $this->author );

		$this->assertStringContainsString( 'This preview link is not valid', $result );
		$this->assertStringNotContainsString( 'PROPOSED-MARK', $result );
	}

	public function test_a_publisher_still_previews_a_new_page_and_an_existing_page_still_needs_only_edit_post(): void {
		$page = $this->page();
		$edit = $this->update_proposal( $page );
		$new  = $this->create_proposal( 'post' );

		wp_set_current_user( $this->author ); // authors publish posts
		$this->assertIsString( ( new Preview() )->create_clone( $new ) );
		wp_set_current_user( $this->editor );
		$this->assertIsString( ( new Preview() )->launch( $edit ) );
	}

	/* ---------- R1-001/R1-002: proposal markup is already sanitised by the pipeline ---------- */

	/** @return array<int,array<string,mixed>> */
	private static function tree_with( string $html, array $extra = array() ): array {
		$text = array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) + $extra );
		return array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array( $text ) ) ) ) ) ) );
	}

	/** @group divi */
	public function test_active_content_is_removed_by_the_pipeline_and_neither_preview_nor_clone_renders_it(): void {
		$payload = '<p>SAFE-TEXT</p><script>window.PWNED_1=1</script><img src="x" onerror="PWNED_2()"><a href="javascript:PWNED_3()">go</a>';
		$page    = $this->page();
		wp_set_current_user( $this->ai );
		$this->assertFalse( current_user_can( 'unfiltered_html' ), 'the AI user has no unfiltered_html' );

		$prepared = ( new ContentPipeline() )->prepare( self::tree_with( $payload ) );

		$this->assertNotWPError( $prepared );
		foreach ( array( '<script', 'onerror', 'javascript:', 'PWNED_2' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $prepared->markup, $needle );
		}
		$this->assertStringContainsString( 'SAFE-TEXT', $prepared->markup );

		$update = $this->proposal( array( 'operation' => 'update', 'target' => $page, 'prepared' => $prepared ) );
		$create = $this->proposal( array( 'operation' => 'create', 'type' => 'page', 'title' => 'N', 'status' => 'draft', 'prepared' => $prepared ) );
		$this->assertSame( $prepared->markup, ( new Proposals() )->find( $update )->post_content, 'stored byte for byte' );

		$html = $this->full_page( $this->url_for( $update, $this->editor ), $this->editor );
		wp_set_current_user( $this->editor );
		$clone_url = ( new Preview() )->create_clone( $create );
		$this->assertSame( $prepared->markup, $this->clones()[0]->post_content, 'cloned byte for byte' );
		$clone_html = $this->full_page( $clone_url, $this->editor );

		foreach ( array( 'preview' => $html, 'clone' => $clone_html ) as $name => $output ) {
			$this->assertStringContainsString( 'SAFE-TEXT', $output, $name );
			foreach ( array( '<script>window.PWNED_1', 'onerror="PWNED_2', 'PWNED_2()', 'javascript:PWNED_3' ) as $needle ) {
				$this->assertStringNotContainsString( $needle, $output, $name . ': ' . $needle );
			}
		}
	}

	/** @group divi */
	public function test_an_unsafe_url_is_refused_by_the_pipeline_so_no_proposal_can_carry_it(): void {
		wp_set_current_user( $this->ai );
		$tree = self::tree_with( '<p>x</p>', array( 'link' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'url' => 'javascript:PWNED_4()' ) ) ) ) ) );

		$result = ( new ContentPipeline() )->prepare( $tree );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_unsafe_url', $result->get_error_code() );
	}

	/* ---------- R3-003: a consumed new-page preview link ends in an explanation, not a bare 404 ---------- */

	/** @return array{die:?string,404:bool} */
	private function revisit( string $url, int $user, ?Preview $preview = null ): array {
		wp_set_current_user( $user );
		$this->go_to( $url );
		$is_404 = is_404();
		try {
			( $preview ?? new Preview() )->handle_closed();
			return array( 'die' => null, '404' => $is_404 );
		} catch ( \WPDieException $e ) {
			return array( 'die' => $e->getMessage(), '404' => $is_404 );
		}
	}

	private function consumed_url( int $id, int $user ): string {
		wp_set_current_user( $user );
		$url = ( new Preview() )->create_clone( $id );
		$this->assertStringContainsString( 'PROPOSED-MARK', $this->visit( $url, $user ) );
		Preview::discard_served();
		$this->assertSame( array(), $this->clones() );
		return $url;
	}

	public function test_revisiting_a_consumed_preview_link_explains_it_and_links_back_to_the_shared_link(): void {
		$id  = $this->create_proposal();
		$url = $this->consumed_url( $id, $this->editor );

		$seen = array();
		$view = $this->revisit( $url, $this->editor, new Preview( static function ( string $n, ?string $v ) use ( &$seen ): void {
			$seen[ $n ] = $v;
		} ) );

		$this->assertTrue( $view['404'], 'the premise: the clone is gone' );
		$this->assertNotNull( $view['die'], 'a page, not a bare 404' );
		$this->assertStringContainsString( 'This preview was closed', $view['die'] );
		$this->assertStringContainsString( 'href="' . esc_url( (string) Preview::open_url( $id ) ) . '"', $view['die'] );
		$this->assertStringNotContainsString( 'PROPOSED-MARK', $view['die'] );
		$this->assertStringContainsString( 'no-store', $seen['Cache-Control'] );
		$this->assertSame( 'noindex, nofollow', $seen['X-Robots-Tag'] );
		$this->assertSame( 'DENY', $seen['X-Frame-Options'] );
		$this->assertSame( array(), $this->clones(), 'revisiting creates nothing' );
	}

	public function test_a_closed_proposal_explains_without_a_link_and_strangers_still_get_the_plain_404(): void {
		$id  = $this->create_proposal();
		$url = $this->consumed_url( $id, $this->editor );

		$stranger = $this->revisit( $url, $this->editor2 ); // the nonce is the first editor's
		$this->assertSame( array( null, true ), array( $stranger['die'], $stranger['404'] ) );
		$anonymous = $this->revisit( $url, 0 );
		$this->assertSame( array( null, true ), array( $anonymous['die'], $anonymous['404'] ) );

		( new Proposals() )->set_status( $id, Proposals::APPROVED );
		$closed = $this->revisit( $url, $this->editor );
		$this->assertStringContainsString( 'This preview was closed', (string) $closed['die'] );
		$this->assertStringNotContainsString( 'admin-post.php', (string) $closed['die'] );
	}

	public function test_a_missing_page_without_a_preview_request_is_untouched_by_the_closed_page(): void {
		$result = $this->revisit( home_url( '/?page_id=999999' ), $this->editor );

		$this->assertSame( array( null, true ), array( $result['die'], $result['404'] ) );
	}

	public function test_the_clone_is_still_deleted_after_its_single_use(): void {
		$id = $this->create_proposal();
		$this->consumed_url( $id, $this->editor );

		$this->assertSame( array(), $this->clones() );
	}

	/* ---------- R3-004: every refusal path ends there, even when die or redirect return ---------- */

	/** @var list<string> */
	private array $died = array();

	/** A wp_die handler that returns instead of exiting, like a plugin's or a request that survives. */
	private function returning_die(): void {
		$this->died = array();
		add_filter( 'wp_die_handler', fn() => function ( $message ) {
			$this->died[] = (string) $message;
		}, 99 );
	}

	/** Like open() but with handlers that return. @return array<string,mixed> */
	private function open_surviving( int $proposal, int $user, bool $post, ?string $nonce, bool $veto_redirect = false ): array {
		wp_set_current_user( $user );
		$_GET  = $post ? array() : array( 'action' => Preview::ACTION, 'proposal' => (string) $proposal );
		$_POST = $post ? array( 'action' => Preview::ACTION, 'proposal' => (string) $proposal ) + ( null === $nonce ? array() : array( '_wpnonce' => $nonce ) ) : array();
		$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
		$redirects = array();
		add_filter( 'wp_redirect', static function ( $location ) use ( &$redirects, $veto_redirect ) {
			$redirects[] = $location;
			if ( $veto_redirect ) {
				return false;
			}
			throw new PreviewRedirect( $location );
		} );
		$this->returning_die();
		try {
			( new Preview() )->handle_open();
		} catch ( PreviewRedirect $e ) {
			$redirects[] = 'thrown';
		} finally {
			remove_all_filters( 'wp_redirect' );
		}
		return array( 'died' => $this->died, 'redirects' => $redirects );
	}

	public function test_a_refusal_that_returns_never_falls_through_to_creating_a_clone(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );
		$valid = wp_create_nonce( 'nexoforge_open_' . $id );
		$bad   = array( 'missing' => null, 'garbage' => 'abc1234567' );

		foreach ( $bad as $name => $nonce ) {
			$result = $this->open_surviving( $id, $this->editor, true, $nonce );
			$this->assertCount( 1, $result['died'], $name );
			$this->assertStringContainsString( 'This confirmation has expired', $result['died'][0], $name );
			$this->assertSame( array(), $result['redirects'], $name );
			$this->assertSame( array(), $this->clones(), $name );
		}
		$unauthorised = $this->open_surviving( $id, $this->author, true, wp_create_nonce( 'nexoforge_open_' . $id ) );
		$this->assertCount( 1, $unauthorised['died'] );
		$this->assertSame( array(), $unauthorised['redirects'] );
		$this->assertSame( array(), $this->clones() );
		$missing = $this->open_surviving( 999999, $this->editor, false, null );
		$this->assertCount( 1, $missing['died'] );
		$this->assertSame( array(), $missing['redirects'] );
		$this->assertNotSame( '', $valid );
	}

	public function test_a_vetoed_redirect_ends_in_a_refusal_and_not_in_a_blank_response(): void {
		$page = $this->page();
		$id   = $this->update_proposal( $page );

		$result = $this->open_surviving( $id, $this->editor, false, null, true );

		$this->assertCount( 1, $result['redirects'] );
		$this->assertCount( 1, $result['died'], 'a refusal is shown' );
		$this->assertStringContainsString( 'could not be opened', $result['died'][0] );
	}

	public function test_a_vetoed_redirect_after_the_clone_is_made_leaves_no_clone_behind(): void {
		$id = $this->create_proposal();
		wp_set_current_user( $this->editor );

		$result = $this->open_surviving( $id, $this->editor, true, wp_create_nonce( 'nexoforge_open_' . $id ), true );

		$this->assertCount( 1, $result['died'] );
		$this->assertStringContainsString( 'could not be opened', $result['died'][0] );
		$this->assertSame( array(), $this->clones(), 'the user never got the link, so the clone is not kept' );
	}

	public function test_the_login_redirect_for_a_visitor_ends_there(): void {
		$id = $this->create_proposal();
		$this->returning_die();
		$_GET = array( 'action' => Preview::ACTION, 'proposal' => (string) $id );
		wp_set_current_user( 0 );
		add_filter( 'wp_redirect', static function () {
			throw new PreviewRedirect( 'login' );
		} );

		try {
			( new Preview() )->handle_open();
			$this->fail( 'auth_redirect must end the request' );
		} catch ( PreviewRedirect $e ) {
			$this->assertSame( array(), $this->clones() );
		}
	}

	/* ---------- R3-001: the response headers of the pages we answer ---------- */

	/** @return array{seen:array<string,?string>,core:array<string,mixed>,html:string} */
	private function die_headers( callable $run ): array {
		$seen = array();
		$core = array();
		// What core's own wp_die handler would send through nocache_headers(), and what another plugin could make of it.
		add_filter( 'nocache_headers', static fn( $h ) => array( 'Cache-Control' => 'public, max-age=600' ) + (array) $h, 5 );
		add_filter( 'wp_die_handler', static function () use ( &$core ) {
			return static function ( $message ) use ( &$core ) {
				$core = wp_get_nocache_headers();
				throw new \WPDieException( (string) $message );
			};
		}, 99 );
		try {
			$run( static function ( string $n, ?string $v ) use ( &$seen ): void {
				$seen[ $n ] = $v;
			} );
		} catch ( \WPDieException $e ) {
			return array( 'seen' => $seen, 'core' => $core, 'html' => $e->getMessage() );
		} finally {
			remove_all_filters( 'nocache_headers' );
		}
		$this->fail( 'the page should have ended with wp_die' );
	}

	public function test_the_confirmation_page_headers_reach_the_response_even_after_core_sends_its_own(): void {
		$id = $this->create_proposal();
		$_GET = array( 'action' => Preview::ACTION, 'proposal' => (string) $id );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		wp_set_current_user( $this->editor );

		$out = $this->die_headers( static fn( callable $seam ) => ( new Preview( $seam ) )->handle_open() );

		$this->assertStringContainsString( 'View preview', $out['html'] );
		foreach ( array( 'seen' => $out['seen'], 'core nocache_headers()' => $out['core'] ) as $where => $headers ) {
			$this->assertStringContainsString( 'no-store', (string) $headers['Cache-Control'], $where );
			$this->assertSame( 'noindex, nofollow', $headers['X-Robots-Tag'], $where );
			$this->assertSame( 'DENY', $headers['X-Frame-Options'], $where );
		}
	}

	public function test_refusal_pages_carry_the_same_headers(): void {
		$id = $this->create_proposal();
		$_GET = array( 'action' => Preview::ACTION, 'proposal' => (string) $id );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		wp_set_current_user( $this->author );

		$out = $this->die_headers( static fn( callable $seam ) => ( new Preview( $seam ) )->handle_open() );

		$this->assertStringContainsString( 'not allowed', $out['html'] );
		$this->assertStringContainsString( 'no-store', (string) $out['core']['Cache-Control'] );
		$this->assertSame( 'DENY', $out['seen']['X-Frame-Options'] );
		$this->assertSame( 'noindex, nofollow', $out['seen']['X-Robots-Tag'] );
	}
}
