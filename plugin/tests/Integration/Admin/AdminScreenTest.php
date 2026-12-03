<?php

namespace NexoForge\Tests\Integration\Admin;

use NexoForge\Access\AiUser;
use NexoForge\Access\WriteMode;
use NexoForge\Admin\Actions;
use NexoForge\Admin\Screen;
use NexoForge\Mcp\ConnectorKey;
use NexoForge\Snapshots\Snapshots;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

final class AdminScreenTest extends WP_UnitTestCase {

	use McpClient;

	private int $admin_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
		delete_option( 'nexoforge_allow_query_key' );
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
	}

	public function tear_down(): void {
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$_POST = $_REQUEST = $_GET = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function catch_redirect( string $location ): string {
		throw new \RuntimeException( 'redirect:' . $location );
	}

	/**
	 * Runs an admin-post action as the current user with a valid nonce; returns the redirect location.
	 *
	 * @param array<string,string> $fields
	 */
	private function act( string $name, array $fields = array(), ?string $nonce_action = null, ?string $nonce = null ): string {
		$action = 'nexoforge_' . $name;
		$_POST  = $_REQUEST = array_merge(
			array( 'action' => $action, '_wpnonce' => $nonce ?? wp_create_nonce( $nonce_action ?? $action ) ),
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

	private function render( string $tab = 'connection' ): string {
		$_GET = array( 'page' => 'nexoforge', 'tab' => $tab );
		ob_start();
		try {
			( new Screen() )->render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function generate_key_via_form(): string {
		$this->act( 'generate_key' );
		$html = $this->render();
		$this->assertSame( 1, preg_match( '#<code class="nexoforge-key">([^<]+)</code>#', $html, $m ), 'key shown' );
		return $m[1];
	}

	public function test_menu_is_registered_for_manage_options(): void {
		global $menu, $submenu;
		wp_set_current_user( $this->admin_id );
		( new Screen() )->add_menu();

		$found = null;
		foreach ( $menu as $item ) {
			if ( 'nexoforge' === $item[2] ) {
				$found = $item;
			}
		}
		$this->assertNotNull( $found );
		$this->assertSame( 'manage_options', $found[1] );
		$this->assertSame( 'NexoForge', $found[3] );
		$this->assertStringStartsWith( 'dashicons-', $found[6] );
		$this->assertNotFalse( has_action( 'admin_post_nexoforge_generate_key' ) );
	}

	public function test_non_admin_cannot_render_or_run_actions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( 'generate_key', 'revoke_key', 'set_query_key', 'create_ai_user', 'set_ai_access', 'set_write_mode', 'delete_ai_user', 'restore_snapshot', 'disconnect_app', 'disconnect_all_apps' ) as $name ) {
			try {
				$this->act( $name, array( 'enabled' => '1', 'snapshot_id' => '1', 'client_id' => 'x' ) );
				$this->fail( $name . ' ran' );
			} catch ( \WPDieException $e ) {
				$this->assertNotSame( '', $e->getMessage(), $name );
			}
		}
		$this->assertFalse( ( new ConnectorKey() )->exists() );
		$this->expectException( \WPDieException::class );
		$this->render();
	}

	public function test_bad_or_missing_nonce_fails_and_changes_nothing(): void {
		foreach ( array( 'bad', '' ) as $nonce ) {
			try {
				$this->act( 'generate_key', array(), null, $nonce );
				$this->fail( 'ran with nonce "' . $nonce . '"' );
			} catch ( \WPDieException $e ) {
				$this->assertFalse( ( new ConnectorKey() )->exists() );
			}
		}
		// A nonce for another action does not work either.
		try {
			$this->act( 'revoke_key', array(), 'nexoforge_generate_key' );
			$this->fail( 'wrong-action nonce accepted' );
		} catch ( \WPDieException $e ) {
			$this->assertTrue( true );
		}
	}

	public function test_every_action_rejects_a_bad_nonce_and_changes_nothing(): void {
		$ai_user = ( new AiUser() )->create_ai_user();
		$this->assertIsInt( $ai_user );
		$key = ( new ConnectorKey() )->generate();

		foreach ( array( 'generate_key', 'revoke_key', 'set_query_key', 'create_ai_user', 'set_ai_access', 'set_write_mode', 'delete_ai_user', 'restore_snapshot', 'disconnect_app', 'disconnect_all_apps' ) as $name ) {
			try {
				$this->act( $name, array( 'enabled' => '1', 'snapshot_id' => '1', 'client_id' => 'x' ), null, 'bad' );
				$this->fail( $name . ' ran with a bad nonce' );
			} catch ( \WPDieException $e ) {
				$this->assertNotSame( '', $e->getMessage(), $name );
			}
		}

		$this->assertTrue( ( new ConnectorKey() )->verify( $key ), 'key unchanged' );
		$this->assertFalse( get_option( 'nexoforge_allow_query_key', false ) );
		$this->assertFalse( get_option( AiUser::DRAFT_OPTION, false ) );
		$this->assertFalse( get_option( WriteMode::OPTION, false ) );
		$this->assertSame( $ai_user, ( new AiUser() )->get_ai_user_id() );
		$this->assertNotFalse( get_userdata( $ai_user ) );
	}

	public function test_new_key_is_never_stored_in_plaintext_and_expires_quickly(): void {
		global $wpdb;
		$this->act( 'generate_key' );

		$name   = '_transient_nexoforge_new_key_' . $this->admin_id;
		$stored = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		$this->assertNotSame( '', $stored, 'pending key kept until displayed' );
		$this->assertFalse( ( new ConnectorKey() )->verify( $stored ), 'pending key is not stored in plaintext' );
		$timeout = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_timeout_nexoforge_new_key_' . $this->admin_id ) );
		$this->assertLessThanOrEqual( time() + 60, $timeout );

		$key = $this->generate_key_via_form_render();
		$this->assertTrue( ( new ConnectorKey() )->verify( $key ) );
		$this->assertStringNotContainsString( $key, $stored );
	}

	public function test_tampered_pending_key_is_not_displayed(): void {
		$this->act( 'generate_key' );
		set_transient( 'nexoforge_new_key_' . $this->admin_id, 'not-a-valid-box', 60 );

		$html = $this->render();

		$this->assertSame( 0, preg_match( '#<code class="nexoforge-key">#', $html ) );
		$this->assertStringContainsString( 'The new key could not be displayed', $html );
		$this->assertFalse( get_transient( 'nexoforge_new_key_' . $this->admin_id ) );
		$this->assertStringNotContainsString( 'could not be displayed', $this->render() );
	}

	public function test_downgrade_note_names_the_real_reason(): void {
		$this->assertSame( '', Snapshots::downgrade_note( '' ) );
		$this->assertStringContainsString( 'was published', Snapshots::downgrade_note( 'future' ) );
		$this->assertStringContainsString( 'in the trash', Snapshots::downgrade_note( 'trash' ) );
		$this->assertStringContainsString( 'no usable status', Snapshots::downgrade_note( 'unknown' ) );
	}

	private function generate_key_via_form_render(): string {
		$html = $this->render();
		$this->assertSame( 1, preg_match( '#<code class="nexoforge-key">([^<]+)</code>#', $html, $m ), 'key shown' );
		return $m[1];
	}

	public function test_all_three_tabs_render_in_a_tab_wrapper(): void {
		$connection = $this->render( 'connection' );
		$this->assertStringContainsString( 'nav-tab-wrapper', $connection );
		foreach ( array( 'Connection', 'AI access', 'Activity' ) as $label ) {
			$this->assertStringContainsString( $label . '</a>', $connection );
		}
		$this->assertStringContainsString( esc_html( rest_url( 'nexoforge/mcp' ) ), $connection );
		$this->assertStringContainsString( 'Status: no key configured.', $connection );
		$this->assertStringContainsString( 'Generate key', $connection );
		$this->assertStringContainsString( '<h2>AI access</h2>', $this->render( 'ai' ) );
		$this->assertStringContainsString( '<h2>Activity</h2>', $this->render( 'activity' ) );
		$this->assertStringContainsString( '<h2>Connection</h2>', $this->render( 'bogus' ) );
	}

	public function test_key_is_shown_once_then_never_again(): void {
		global $wpdb;
		$location = $this->act( 'generate_key' );
		$this->assertStringContainsString( 'page=nexoforge', $location );
		$this->assertStringContainsString( 'tab=connection', $location );

		$first = $this->render();
		$this->assertSame( 1, preg_match( '#<code class="nexoforge-key">([^<]+)</code>#', $first, $m ) );
		$key = $m[1];
		$this->assertTrue( ( new ConnectorKey() )->verify( $key ) );
		$this->assertStringContainsString( 'shown only once', $first );
		$this->assertStringContainsString( 'Regenerate key', $first );
		$this->assertStringContainsString( 'Revoke key', $first );
		// Guides embed the fresh key.
		$this->assertStringContainsString( 'Authorization: Bearer ' . $key, $first );

		$second = $this->render();
		$this->assertStringNotContainsString( $key, $second );
		$this->assertStringContainsString( '&lt;YOUR_KEY&gt;', $second );
		$this->assertStringContainsString( 'Status: a key is configured.', $second );
		// Not left in options or transients.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE %s", '%' . $wpdb->esc_like( $key ) . '%' ) ) );
	}

	public function test_regenerate_invalidates_old_key_and_revoke_works(): void {
		$old = $this->generate_key_via_form();
		$new = $this->generate_key_via_form();
		$this->assertNotSame( $old, $new );
		$connector = new ConnectorKey();
		$this->assertFalse( $connector->verify( $old ) );
		$this->assertTrue( $connector->verify( $new ) );

		$this->act( 'revoke_key' );
		$this->assertFalse( $connector->verify( $new ) );
		$this->assertFalse( $connector->exists() );
		$this->assertStringContainsString( 'Status: no key configured.', $this->render() );
	}

	public function test_revoked_key_is_rejected_by_the_endpoint(): void {
		$key = $this->generate_key_via_form();
		$this->assertSame( 200, $this->initialize( $this->bearer( $key ) )->get_status() );
		wp_set_current_user( $this->admin_id );
		$this->act( 'revoke_key' );
		$this->assertSame( 401, $this->initialize( $this->bearer( $key ) )->get_status() );
	}

	public function test_query_key_setting_stores_exact_values_and_defaults_off(): void {
		$connection = $this->render();
		$this->assertStringNotContainsString( 'name="enabled" value="1" checked', $connection );
		$this->assertStringContainsString( 'server and proxy logs', $connection );
		$this->assertStringContainsString( 'OAuth', $connection );

		$this->act( 'set_query_key', array( 'enabled' => '1' ) );
		$this->assertSame( '1', get_option( 'nexoforge_allow_query_key' ) );
		$this->assertStringContainsString( 'value="1" checked', $this->render() );
		$this->act( 'set_query_key', array( 'enabled' => 'yes' ) );
		$this->assertSame( '0', get_option( 'nexoforge_allow_query_key' ) );
		$this->act( 'set_query_key', array( 'enabled' => '1' ) );
		$this->act( 'set_query_key' );
		$this->assertSame( '0', get_option( 'nexoforge_allow_query_key' ) );
	}

	public function test_query_key_end_to_end_off_401_on_200(): void {
		$key = $this->generate_key_via_form();
		$this->assertSame( 401, $this->initialize( array(), array( 'key' => $key ) )->get_status() );
		wp_set_current_user( $this->admin_id );
		$this->act( 'set_query_key', array( 'enabled' => '1' ) );
		wp_set_current_user( 0 );
		$this->assertSame( 200, $this->initialize( array(), array( 'key' => $key ) )->get_status() );
	}

	public function test_guides_cover_every_client_and_flag_templates(): void {
		$html = $this->render();
		foreach ( array( 'claude mcp add --transport http', 'Claude Desktop / claude.ai', 'ChatGPT', 'mcp_servers.nexoforge', '&quot;mcpServers&quot;', '&quot;httpUrl&quot;', 'Gemini CLI', 'Cursor' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html );
		}
		$this->assertStringContainsString( '--header &quot;Authorization: Bearer &lt;YOUR_KEY&gt;&quot;', $html );
	}

	public function test_every_guide_leads_with_oauth_and_offers_the_key_as_the_alternative(): void {
		$endpoint = Screen::endpoint();
		foreach ( \NexoForge\Admin\Guides::all( $endpoint, 'SECRETKEY', false ) as $guide ) {
			$this->assertStringNotContainsString( 'SECRETKEY', $guide['code'], $guide['id'] . ': the main variant is OAuth, without the key' );
			if ( '' !== $guide['alt_code'] ) {
				$this->assertStringContainsString( 'SECRETKEY', $guide['alt_code'], $guide['id'] );
			}
		}
		$cursor = array_values( array_filter( \NexoForge\Admin\Guides::all( $endpoint, 'SECRETKEY', false ), static fn( $g ) => 'cursor' === $g['id'] ) )[0];
		$this->assertStringContainsString( 'OAuth', $cursor['intro'] );
		$this->assertStringContainsString( 'connector key', $cursor['alt_intro'] );
	}

	public function test_guides_use_oauth_and_never_say_coming(): void {
		$endpoint = Screen::endpoint();
		$guides   = array();
		foreach ( \NexoForge\Admin\Guides::all( $endpoint, '', false ) as $guide ) {
			$guides[ $guide['id'] ] = $guide;
			$text                   = strtolower( $guide['intro'] . $guide['code'] . $guide['alt_intro'] . $guide['alt_code'] . $guide['note'] );
			$this->assertStringNotContainsString( 'coming', $text, $guide['id'] );
			$this->assertStringNotContainsString( 'wait for oauth', $text, $guide['id'] );
		}
		$this->assertSame( array( 'claude-code', 'claude-desktop', 'chatgpt', 'codex', 'cursor', 'gemini' ), array_keys( $guides ) );

		$desktop = $guides['claude-desktop'];
		$all     = $desktop['intro'] . $desktop['code'] . $desktop['note'];
		$this->assertStringNotContainsString( 'X-NexoForge-Key', $all );
		$this->assertStringNotContainsString( 'No sign in', $all );
		$this->assertStringContainsString( 'Add custom connector', $desktop['intro'] );
		$this->assertStringContainsString( 'OAuth', $all );
		$this->assertSame( $endpoint, $desktop['code'] );
		$this->assertStringContainsString( 'https://claude.ai/api/mcp/auth_callback', $all );
		$this->assertTrue( $desktop['verified'] );
		$this->assertFalse( $guides['chatgpt']['verified'], 'S13.3: ChatGPT stays a template until tried in the real UI' );
		$this->assertSame( '', $desktop['alt_code'], 'S13.3: no key alternative while the key in the URL is off' );
		$this->assertSame( '', $desktop['alt_intro'] );
		$this->assertSame( '', $guides['chatgpt']['alt_code'] );

		$this->assertSame( 'claude mcp add --transport http nexoforge ' . $endpoint, $guides['claude-code']['code'] );
		$this->assertStringContainsString( '/mcp', $guides['claude-code']['intro'] . $guides['claude-code']['note'] );
		$this->assertStringContainsString( '--header "Authorization: Bearer <YOUR_KEY>"', $guides['claude-code']['alt_code'] );
		$this->assertStringContainsString( 'codex mcp login nexoforge', $guides['codex']['intro'] . $guides['codex']['note'] );
		$this->assertStringContainsString( 'http_headers', $guides['codex']['alt_code'] );
		$this->assertStringNotContainsString( 'http_headers', $guides['codex']['code'] );
		$this->assertStringContainsString( 'OAuth', $guides['chatgpt']['intro'] );
		$this->assertStringContainsString( '/mcp auth nexoforge', $guides['gemini']['intro'] . $guides['gemini']['note'] );
		foreach ( $guides as $guide ) {
			$this->assertStringStartsWith( 'https://', $guide['docs'] );
		}
	}

	/** S13.3 */
	public function test_claude_desktop_shows_the_key_url_as_the_alternative_only_when_the_url_key_is_on(): void {
		$endpoint = Screen::endpoint();
		$on       = array();
		foreach ( \NexoForge\Admin\Guides::all( $endpoint, 'SECRETKEY', true ) as $guide ) {
			$on[ $guide['id'] ] = $guide;
		}
		$desktop = $on['claude-desktop'];
		$this->assertSame( $endpoint, $desktop['code'] );
		$this->assertSame( add_query_arg( 'key', 'SECRETKEY', $endpoint ), $desktop['alt_code'] );
		$this->assertStringContainsString( 'OAuth', $desktop['alt_intro'] );
		$this->assertStringContainsString( 'server logs', $desktop['alt_intro'] );
		$this->assertStringNotContainsString( 'SECRETKEY', $desktop['code'] );
		$this->assertTrue( $desktop['verified'] );
		$this->assertFalse( $on['chatgpt']['verified'] );
		$this->assertSame( add_query_arg( 'key', 'SECRETKEY', $endpoint ), $on['chatgpt']['alt_code'] );

		foreach ( \NexoForge\Admin\Guides::all( $endpoint, 'SECRETKEY', false ) as $guide ) {
			if ( in_array( $guide['id'], array( 'claude-desktop', 'chatgpt' ), true ) ) {
				$this->assertSame( '', $guide['alt_code'], $guide['id'] );
				$this->assertSame( '', $guide['alt_intro'], $guide['id'] );
			}
		}
		$placeholder = \NexoForge\Admin\Guides::all( $endpoint, '', true )[1];
		$this->assertStringContainsString( \NexoForge\Admin\Guides::PLACEHOLDER, $placeholder['alt_code'] );
	}

	public function test_chatgpt_guide_is_flagged_as_a_template_in_the_connection_tab(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'template, not verified', $this->guide_html( $html, 'ChatGPT' ) );
		$this->assertStringNotContainsString( 'template, not verified', $this->guide_html( $html, 'Claude Desktop' ) );
	}

	public function test_connection_tab_explains_the_ai_user_and_warns_to_prefer_oauth(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'limited AI user', $html );
		$this->assertStringContainsString( esc_url( Screen::tab_url( 'ai' ) ), $html );
		$this->assertStringContainsString( 'Sign in with WordPress (OAuth)', $html );
		$this->assertStringNotContainsString( '(coming)', $html );
		$this->assertStringNotContainsString( 'X-NexoForge-Key', $this->guide_html( $html, 'Claude Desktop' ) );
		$this->assertStringContainsString( 'Prefer OAuth', $html );
	}

	private function guide_html( string $html, string $title ): string {
		return 1 === preg_match( '#<details class="nexoforge-guide"><summary>' . preg_quote( $title, '#' ) . '.*?</details>#s', $html, $m ) ? $m[0] : '';
	}

	public function test_ai_user_create_error_and_success_notice(): void {
		delete_option( AiUser::USER_OPTION );
		wp_delete_user( $this->ai_id );
		self::factory()->user->create( array( 'user_login' => AiUser::LOGIN ) );
		$this->act( 'create_ai_user' );
		$html = $this->render( 'ai' );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'already exists and was not created by NexoForge', $html );
		$this->assertStringContainsString( 'Status: there is no AI user yet.', $html );
		$this->assertStringNotContainsString( 'already exists and was not created', $this->render( 'ai' ), 'notice shown once' );
	}

	public function test_ai_user_create_and_delete_reassigns_content(): void {
		( new AiUser() )->delete_ai_user( $this->admin_id );
		$this->assertSame( 0, ( new AiUser() )->get_ai_user_id() );
		$this->act( 'create_ai_user' );
		$ai = ( new AiUser() )->get_ai_user_id();
		$this->assertGreaterThan( 0, $ai );
		$this->assertStringContainsString( 'Status: user &quot;nexoforge-ai&quot; exists.', $this->render( 'ai' ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_author' => $ai ) );

		$this->act( 'delete_ai_user' );

		$this->assertFalse( get_userdata( $ai ) );
		$this->assertSame( 0, ( new AiUser() )->get_ai_user_id() );
		$this->assertSame( $this->admin_id, (int) get_post( $page )->post_author );
		$this->assertStringContainsString( 'Create AI user', $this->render( 'ai' ) );
	}

	public function test_ai_access_toggle_stores_exact_values(): void {
		$this->act( 'set_ai_access', array( 'enabled' => '1' ) );
		$this->assertSame( '1', get_option( AiUser::ACCESS_OPTION ) );
		$this->act( 'set_ai_access' );
		$this->assertSame( '0', get_option( AiUser::ACCESS_OPTION ) );
		$this->act( 'set_ai_access', array( 'enabled' => 'on' ) );
		$this->assertSame( '0', get_option( AiUser::ACCESS_OPTION ) );
		$this->assertStringContainsString( 'AI access enabled', $this->render( 'ai' ) );
	}

	public function test_write_mode_is_a_three_level_radio_that_replaces_the_draft_checkbox(): void {
		$html = $this->render( 'ai' );

		$this->assertSame( 3, preg_match_all( '#<input type="radio" name="mode" value="(direct|drafts|proposals)"#', $html ) );
		$this->assertStringNotContainsString( 'name="enabled" value="1" /> The AI may only work on drafts', $html );
		$this->assertStringNotContainsString( 'Require drafts', $html );
		foreach ( array( 'What the AI may do', 'Apply changes directly', 'Drafts only', 'Everything as a proposal', 'cannot publish', 'already published', 'a person reviews' ) as $text ) {
			$this->assertStringContainsString( $text, $html, $text );
		}
		$this->assertStringContainsString( 'admin-post.php', $html );
		$this->assertStringContainsString( 'value="nexoforge_set_write_mode"', $html );
	}

	/** @dataProvider write_modes */
	public function test_the_radio_stores_the_level_and_shows_it_checked( string $mode ): void {
		$location = $this->act( 'set_write_mode', array( 'mode' => $mode ) );

		$this->assertSame( $mode, get_option( WriteMode::OPTION ) );
		$this->assertStringContainsString( 'tab=ai', $location );
		$html = $this->render( 'ai' );
		$this->assertSame( 1, preg_match_all( '#<input type="radio" name="mode" value="[a-z]+"[^>]* checked=\'checked\'#', $html ), 'exactly one level is checked' );
		$this->assertMatchesRegularExpression( '#value="' . $mode . '"[^>]* checked=\'checked\'#', $html );
	}

	public static function write_modes(): array {
		return array( 'direct' => array( 'direct' ), 'drafts' => array( 'drafts' ), 'proposals' => array( 'proposals' ) );
	}

	/** @dataProvider bad_modes */
	public function test_an_unknown_level_is_refused_and_changes_nothing( array $fields ): void {
		update_option( WriteMode::OPTION, 'drafts' );

		$this->act( 'set_write_mode', $fields );

		$this->assertSame( 'drafts', get_option( WriteMode::OPTION ) );
		$notice = get_transient( Actions::NOTICE_TRANSIENT . $this->admin_id );
		$this->assertSame( 'error', $notice[0] );
	}

	public static function bad_modes(): array {
		return array( 'unknown' => array( array( 'mode' => 'everything' ) ), 'empty' => array( array( 'mode' => '' ) ), 'missing' => array( array() ), 'old checkbox' => array( array( 'enabled' => '1' ) ), 'array' => array( array( 'mode' => array( 'direct' ) ) ) );
	}

	public function test_the_screen_shows_the_migrated_old_setting_and_fails_closed_on_odd_values(): void {
		update_option( WriteMode::OPTION, 'drafts' );
		$this->assertMatchesRegularExpression( '#value="drafts"[^>]* checked=\'checked\'#', $this->render( 'ai' ) );

		update_option( WriteMode::OPTION, 'garbage' );
		$this->assertMatchesRegularExpression( '#value="proposals"[^>]* checked=\'checked\'#', $this->render( 'ai' ) );
	}

	public function test_activity_lists_snapshots_and_restore_restores_content(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Original <b>', 'post_status' => 'publish', 'post_content' => 'Contenido original' ) );
		$snapshots = new Snapshots();
		$snap      = $snapshots->take( $page, 'before update' );
		$this->assertIsInt( $snap );
		wp_update_post( array( 'ID' => $page, 'post_content' => 'Contenido de la IA', 'post_title' => 'Cambiado <i>' ) );

		$html = $this->render( 'activity' );
		$this->assertStringContainsString( 'Cambiado &lt;i&gt;', $html );
		$this->assertStringContainsString( 'before update', $html );
		$this->assertStringContainsString( 'Pinned', $html );
		$this->assertStringContainsString( esc_url( get_edit_post_link( $page, 'raw' ) ), $html );
		$this->assertStringContainsString( 'Restore', $html );

		$location = $this->act( 'restore_snapshot', array( 'snapshot_id' => (string) $snap ), 'nexoforge_restore_snapshot' . $snap );

		$this->assertStringContainsString( 'tab=activity', $location );
		$restored = get_post( $page );
		$this->assertSame( 'Contenido original', $restored->post_content );
		$this->assertSame( 'Original <b>', $restored->post_title );
		$this->assertSame( 'publish', $restored->post_status );
		$reasons = array_map( static fn( $s ) => get_post_meta( $s->ID, Snapshots::REASON_META, true ), $snapshots->for_post( $page ) );
		$this->assertContains( 'rollback', $reasons, 'current state saved before restoring' );
		$this->assertContains( 'before update', $reasons, 'restored snapshot protected' );
		$this->assertStringContainsString( 'Snapshot restored', $this->render( 'activity' ) );
	}

	public function test_admin_restore_and_ai_rollback_apply_the_same_status_rules(): void {
		$page      = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => 'A' ) );
		$snapshots = new Snapshots();
		$snap      = $snapshots->take( $page, 'update' );
		wp_update_post( array( 'ID' => $page, 'post_content' => 'B', 'post_status' => 'draft' ) );
		$count = static fn(): int => count(
			array_filter( $snapshots->for_post( $page ), static fn( $s ) => 'rollback' === get_post_meta( $s->ID, Snapshots::REASON_META, true ) )
		);

		$ai = ( new AiUser() )->create_ai_user();
		update_option( WriteMode::OPTION, 'drafts' );
		wp_set_current_user( $ai );
		$rolled = $snapshots->rollback_to( get_post( $snap ) );
		$this->assertIsArray( $rolled );
		$this->assertSame( 'publish', $rolled['downgraded'] );
		$this->assertSame( 'draft', get_post_status( $page ) );
		$this->assertSame( 'A', get_post( $page )->post_content );
		$this->assertSame( 1, $count() );

		wp_update_post( array( 'ID' => $page, 'post_content' => 'C' ) );
		wp_set_current_user( $this->admin_id );
		$this->act( 'restore_snapshot', array( 'snapshot_id' => (string) $snap ), 'nexoforge_restore_snapshot' . $snap );
		$this->assertSame( 'publish', get_post_status( $page ) );
		$this->assertSame( 'A', get_post( $page )->post_content );
		$this->assertSame( 2, $count() );
	}

	public function test_activity_translates_known_reasons(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$snapshots = new Snapshots();
		$snapshots->take( $page, 'update' );
		$snapshots->take( $page, 'delete' );
		$snapshots->take( $page, 'rollback' );

		$html = $this->render( 'activity' );

		foreach ( array( 'Before an AI update', 'Before an AI deletion', 'Before a restore' ) as $label ) {
			$this->assertStringContainsString( $label, $html );
		}
	}

	public function test_restore_with_nonce_for_another_snapshot_fails(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => 'A' ) );
		$snap = ( new Snapshots() )->take( $page, 'x' );
		wp_update_post( array( 'ID' => $page, 'post_content' => 'B' ) );
		$this->expectException( \WPDieException::class );
		try {
			$this->act( 'restore_snapshot', array( 'snapshot_id' => (string) $snap ), 'nexoforge_restore_snapshot' . ( $snap + 1 ) );
		} finally {
			$this->assertSame( 'B', get_post( $page )->post_content );
		}
	}

	public function test_restore_of_missing_snapshot_reports_error(): void {
		$this->act( 'restore_snapshot', array( 'snapshot_id' => '999999' ), 'nexoforge_restore_snapshot999999' );
		$this->assertStringContainsString( 'no longer exists', $this->render( 'activity' ) );
	}

	public function test_activity_shows_at_most_50_newest(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$ids  = array();
		for ( $i = 0; $i < 55; $i++ ) {
			$other = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'P' . $i ) );
			$ids[] = ( new Snapshots() )->take( $other, 'r' . $i );
		}
		$html = $this->render( 'activity' );
		$this->assertSame( 50, substr_count( $html, 'name="snapshot_id"' ) );
		$this->assertStringContainsString( '>r54<', str_replace( ' <span', '<', $html ) );
		$this->assertStringNotContainsString( '>r4<', str_replace( ' <span', '<', $html ) );
	}
}
