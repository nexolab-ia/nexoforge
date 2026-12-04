<?php

namespace NexoForge\Tests\Integration\Proposals;

use NexoForge\Access\AiUser;
use NexoForge\Access\WriteMode;
use NexoForge\Content\ContentPipeline;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Preview;
use NexoForge\Proposals\Proposals;
use NexoForge\Snapshots\Snapshots;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

/** S5.3: in proposals mode the content tools store proposals and change nothing on the site. */
final class ProposalModeToolsTest extends WP_UnitTestCase {

	use McpClient;

	// 1x1 transparent PNG.
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
		delete_option( WriteMode::OPTION );
		update_option( WriteMode::OPTION, WriteMode::PROPOSALS );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** @return array<int,array<string,mixed>> */
	private static function tree( string $html = '<h1>Proposed</h1>' ): array {
		return array( array( 'name' => 'divi/section', 'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => array(
			array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) ),
		) ) ) ) ) ) );
	}

	/** A published page written by a person, with a Divi 5 layout so it can be updated by tree. */
	private function human_page( string $status = 'publish' ): \WP_Post {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$prepared = ( new ContentPipeline() )->prepare( self::tree( '<p>Human text</p>' ) );
		$this->assertNotWPError( $prepared );
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Human page', 'post_status' => $status, 'post_content' => $prepared->markup ) );
		wp_set_current_user( 0 );
		return get_post( $id );
	}

	/** @return array<string,mixed> What must stay identical on the site. */
	private function site_state( ?\WP_Post $page = null ): array {
		$counts = array();
		foreach ( array( 'page', 'post', 'project', 'attachment', Snapshots::POST_TYPE ) as $type ) {
			$counts[ $type ] = array_sum( array_map( 'intval', (array) wp_count_posts( $type ) ) );
		}
		$state = array( 'counts' => $counts );
		if ( $page ) {
			$fresh          = get_post( $page->ID );
			$state['page']  = array( $fresh->post_content, $fresh->post_title, $fresh->post_status, $fresh->post_modified_gmt );
			$state['snaps'] = count( ( new Snapshots() )->for_post( $page->ID ) );
		}
		return $state;
	}

	private function proposals(): array {
		return array_map( static fn( $p ) => ( new Proposals() )->data( $p ), ( new Proposals() )->list() );
	}

	/** @group divi */
	public function test_create_content_stores_a_proposal_and_creates_no_page(): void {
		$before   = $this->site_state();
		$expected = ( new ContentPipeline() )->prepare( self::tree() );

		$result = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Landing', 'status' => 'draft', 'tree' => self::tree(), 'reason' => 'Asked by the client' ) );

		$this->assertSame( array( 'proposal_id', 'status', 'target', 'operation', 'type', 'summary', 'preview_url', 'review_url', 'message' ), array_keys( $result ) );
		$this->assertSame( \NexoForge\Proposals\Preview::open_url( $result['proposal_id'] ), $result['preview_url'] );
		$this->assertSame( \NexoForge\Admin\ProposalsScreen::review_url( $result['proposal_id'] ), $result['review_url'] );
		$this->assertStringContainsString( 'page=nexoforge-proposals', $result['review_url'] );
		$this->assertStringEndsWith( '#nexoforge-proposal-' . $result['proposal_id'], $result['review_url'] );
		$this->assertStringContainsString( 'review_url', $result['message'], 'the message tells the AI to give the link' );
		$this->assertSame( 'pending', $result['status'] );
		$this->assertSame( 'create', $result['operation'] );
		$this->assertSame( 0, $result['target'] );
		$this->assertSame( 'page', $result['type'] );
		$this->assertStringContainsString( 'proposal #' . $result['proposal_id'], $result['message'] );
		$this->assertStringContainsString( 'Nothing was changed on the site', $result['message'] );
		$this->assertSame( $before, $this->site_state(), 'the site is untouched' );

		$stored = ( new Proposals() )->find( $result['proposal_id'] );
		$this->assertSame( $expected->markup, $stored->post_content, 'the exact bytes of the pipeline' );
		$data = ( new Proposals() )->data( $stored );
		$this->assertSame( array( 'pending', 'create', 0, 'page', 'Landing', 'draft', 'Asked by the client', $this->ai_id ), array( $data['status'], $data['operation'], $data['target'], $data['type'], $data['title'], $data['proposed_status'], $data['reason'], $data['author'] ) );
	}

	/** @group divi */
	public function test_create_content_in_proposals_mode_may_propose_publishing_and_defaults_to_draft(): void {
		$publish = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'A', 'status' => 'publish', 'tree' => self::tree() ) );
		$default = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'post', 'title' => 'B', 'tree' => self::tree() ) );

		$this->assertSame( 'publish', ( new Proposals() )->data( ( new Proposals() )->find( $publish['proposal_id'] ) )['proposed_status'] );
		$data = ( new Proposals() )->data( ( new Proposals() )->find( $default['proposal_id'] ) );
		$this->assertSame( array( 'draft', 'post' ), array( $data['proposed_status'], $data['type'] ) );
	}

	/** @group divi */
	public function test_update_content_on_a_published_page_stores_a_proposal_and_changes_nothing(): void {
		$page   = $this->human_page();
		$before = $this->site_state( $page );

		$result = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'title' => 'New title', 'status' => 'draft', 'tree' => self::tree( '<h2>AI</h2>' ), 'reason' => 'Fresher copy' ) );

		$this->assertSame( 'pending', $result['status'] );
		$this->assertSame( 'update', $result['operation'] );
		$this->assertSame( $page->ID, $result['target'] );
		$this->assertSame( $before, $this->site_state( $page ), 'content, title, status, modified date and snapshots unchanged' );
		$data = ( new Proposals() )->data( ( new Proposals() )->find( $result['proposal_id'] ) );
		$this->assertSame( hash( 'sha256', $page->post_content ), $data['base_sha256'] );
		$this->assertSame( array( 'New title', 'draft', true, 'Fresher copy' ), array( $data['title'], $data['proposed_status'], $data['has_content'], $data['reason'] ) );
		$this->assertStringContainsString( '\u003ch2\u003eAI\u003c/h2\u003e', ( new Proposals() )->find( $result['proposal_id'] )->post_content );
	}

	/** @group divi */
	public function test_update_content_with_only_a_title_is_a_proposal_too(): void {
		$page   = $this->human_page();
		$before = $this->site_state( $page );

		$result = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'title' => 'Only title' ) );

		$this->assertSame( $before, $this->site_state( $page ) );
		$data = ( new Proposals() )->data( ( new Proposals() )->find( $result['proposal_id'] ) );
		$this->assertFalse( $data['has_content'] );
		$this->assertSame( 'Only title', $data['title'] );
	}

	/** @group divi */
	public function test_a_proposal_stays_pending_and_the_page_stays_live_whatever_the_page_status(): void {
		foreach ( array( 'publish', 'draft' ) as $status ) {
			$page   = $this->human_page( $status );
			$before = $this->site_state( $page );

			$this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'tree' => self::tree( 'x' . $status ) ) );

			$this->assertSame( $before, $this->site_state( $page ), $status );
		}
	}

	/** @group divi */
	public function test_validation_errors_come_back_immediately_and_store_no_proposal(): void {
		$page   = $this->human_page();
		$before = $this->site_state( $page );
		$unsafe = self::tree();
		$unsafe[0]['children'][0]['children'][0]['children'][0]['attrs']['title'] = 'javascript:alert(1)';

		$invalid_create = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'x', 'status' => 'draft', 'tree' => array( array( 'name' => 'divi/not-a-module' ) ) ) );
		$unsafe_update  = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $page->ID, 'tree' => $unsafe ) );
		$too_large      = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $page->ID, 'tree' => self::tree( str_repeat( 'a', \NexoForge\Content\TreeValidator::MAX_BYTES + 10 ) ) ) );
		$nothing        = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $page->ID ) );
		$bad_type       = $this->tool_failure( 'nexoforge-create-content', array( 'type' => 'attachment', 'title' => 'x', 'tree' => self::tree() ) );

		$this->assertStringContainsString( 'The content tree has 1 problem', $invalid_create );
		$this->assertStringContainsString( 'Nothing was saved', $unsafe_update );
		$this->assertSame( 'The content is larger than 2 MB. Split it into several pages.', $too_large );
		$this->assertStringContainsString( 'Nothing to update', $nothing );
		$this->assertNotSame( '', $bad_type );
		$this->assertSame( array(), $this->proposals() );
		$this->assertSame( $before, $this->site_state( $page ) );
	}

	/** @group divi */
	public function test_a_page_in_the_trash_cannot_get_an_update_proposal(): void {
		$page = $this->human_page();
		wp_trash_post( $page->ID );

		$error = $this->tool_failure( 'nexoforge-update-content', array( 'id' => $page->ID, 'title' => 'x' ) );

		$this->assertStringContainsString( 'in the trash', $error );
		$this->assertSame( array(), $this->proposals() );
	}

	/** @group divi */
	public function test_delete_content_becomes_a_proposal_and_the_page_stays(): void {
		$page   = $this->human_page();
		$before = $this->site_state( $page );

		$result = $this->tool_ok( 'nexoforge-delete-content', array( 'id' => $page->ID, 'reason' => 'Outdated' ) );

		$this->assertSame( array( 'pending', 'delete', $page->ID ), array( $result['status'], $result['operation'], $result['target'] ) );
		$this->assertSame( $before, $this->site_state( $page ), 'not trashed, no snapshot' );
		$this->assertSame( 'publish', get_post_status( $page->ID ) );
		$data = ( new Proposals() )->data( ( new Proposals() )->find( $result['proposal_id'] ) );
		$this->assertSame( array( 'delete', 'Outdated', false ), array( $data['operation'], $data['reason'], $data['has_content'] ) );
	}

	/** @group divi */
	public function test_delete_content_still_refuses_what_it_always_refused(): void {
		$page = $this->human_page();
		wp_trash_post( $page->ID );

		$this->assertStringContainsString( 'already in the trash', $this->tool_failure( 'nexoforge-delete-content', array( 'id' => $page->ID ) ) );
		$this->assertStringContainsString( 'No content found', $this->tool_failure( 'nexoforge-delete-content', array( 'id' => 999999 ) ) );
		$this->assertSame( array(), $this->proposals() );
	}

	/** @group divi */
	public function test_rollback_becomes_a_proposal_and_nothing_is_restored(): void {
		$page = $this->human_page();
		$snap = ( new Snapshots() )->take( $page->ID, 'update' );
		wp_update_post( wp_slash( array( 'ID' => $page->ID, 'post_content' => $page->post_content . '<!-- later edit -->', 'post_title' => 'Later title' ) ) );
		$before = $this->site_state( get_post( $page->ID ) );

		$result = $this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $snap, 'reason' => 'The old one was better' ) );

		$this->assertSame( array( 'pending', 'rollback', $page->ID ), array( $result['status'], $result['operation'], $result['target'] ) );
		$this->assertSame( $before, $this->site_state( get_post( $page->ID ) ), 'no snapshot taken, page not restored' );
		$data = ( new Proposals() )->data( ( new Proposals() )->find( $result['proposal_id'] ) );
		$this->assertSame( array( 'rollback', $snap, hash( 'sha256', get_post( $page->ID )->post_content ), 'The old one was better' ), array( $data['operation'], $data['snapshot_id'], $data['base_sha256'], $data['reason'] ) );
		$this->assertSame( get_post( $snap )->post_content, ( new Proposals() )->find( $result['proposal_id'] )->post_content, 'the content to be restored is stored for the preview' );
	}

	/** @group divi */
	public function test_rollback_with_an_unknown_snapshot_fails_and_stores_nothing(): void {
		$this->assertStringContainsString( 'No snapshot found', $this->tool_failure( 'nexoforge-rollback', array( 'snapshot_id' => 999999 ) ) );
		$this->assertSame( array(), $this->proposals() );
	}

	/** @group divi */
	public function test_list_snapshots_works_on_published_pages_in_proposals_mode_so_a_rollback_can_be_proposed(): void {
		$page = $this->human_page();
		( new Snapshots() )->take( $page->ID, 'update' );

		$this->assertCount( 1, $this->tool_ok( 'nexoforge-list-snapshots', array( 'id' => $page->ID ) )['snapshots'] );
	}

	/** @group divi */
	public function test_upload_media_stays_allowed_in_proposals_mode(): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) {
				file_put_contents( $args['filename'], base64_decode( self::PNG ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				return array( 'headers' => array( 'content-type' => 'image/png' ), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
			},
			10,
			2
		);

		$result = $this->tool_ok( 'nexoforge-upload-media', array( 'url' => 'https://93.184.216.34/pixel.png' ) );

		$this->assertArrayHasKey( 'id', $result );
		$this->assertSame( 'attachment', get_post_type( $result['id'] ) );
		$this->assertSame( array(), $this->proposals() );
	}

	/** @group divi */
	public function test_drafts_mode_still_writes_directly_and_stores_no_proposal(): void {
		update_option( WriteMode::OPTION, 'drafts' );

		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Direct', 'status' => 'draft', 'tree' => self::tree() ) );
		$updated = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $created['id'], 'title' => 'Direct 2' ) );

		$this->assertSame( array( 'id', 'status', 'link' ), array_keys( $created ) );
		$this->assertSame( 'Direct 2', get_the_title( $updated['id'] ) );
		$this->assertSame( array(), $this->proposals() );
	}

	/** @group divi */
	public function test_direct_mode_keeps_publishing(): void {
		update_option( WriteMode::OPTION, 'direct' );

		$created = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Direct', 'status' => 'publish', 'tree' => self::tree() ) );

		$this->assertSame( 'publish', $created['status'] );
		$this->assertSame( array(), $this->proposals() );
	}

	/** @group divi */
	public function test_the_reason_is_optional_sanitised_and_capped(): void {
		$page = $this->human_page();

		$result = $this->tool_ok( 'nexoforge-delete-content', array( 'id' => $page->ID, 'reason' => '<b>Cut</b> ' . str_repeat( 'x', 3000 ) ) );
		$plain  = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'title' => 'T' ) );

		$reason = ( new Proposals() )->data( ( new Proposals() )->find( $result['proposal_id'] ) )['reason'];
		$this->assertStringStartsWith( 'Cut xxx', $reason );
		$this->assertSame( Proposals::MAX_REASON, mb_strlen( $reason ) );
		$this->assertSame( '', ( new Proposals() )->data( ( new Proposals() )->find( $plain['proposal_id'] ) )['reason'] );
	}

	/** @group divi */
	public function test_list_proposals_returns_only_the_ai_users_with_status_and_reviewer_comment(): void {
		$page  = $this->human_page();
		$mine  = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'title' => 'One', 'tree' => self::tree( 'one' ) ) )['proposal_id'];
		$two   = $this->tool_ok( 'nexoforge-delete-content', array( 'id' => $page->ID ) )['proposal_id'];
		$admin = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Ana Reviewer' ) );
		wp_set_current_user( $admin );
		$theirs = ( new Proposals() )->create( array( 'operation' => 'delete', 'target' => $page ) );
		( new Proposals() )->set_status( $mine, 'rejected', $admin, 'Please keep the old title' );
		wp_set_current_user( 0 );

		$all = $this->tool_ok( 'nexoforge-list-proposals' )['proposals'];

		$this->assertSame( array( $two, $mine ), array_column( $all, 'proposal_id' ), 'newest first, never the admin one' );
		$this->assertNotContains( $theirs, array_column( $all, 'proposal_id' ) );
		$rejected = $all[1];
		$this->assertSame( 'rejected', $rejected['status'] );
		$this->assertSame( 'Please keep the old title', $rejected['reviewer_comment'] );
		$this->assertSame( 'Ana Reviewer', $rejected['reviewer'] );
		$this->assertNotSame( '', $rejected['reviewed_at'] );
		$this->assertSame( array( 'pending', '', '' ), array( $all[0]['status'], $all[0]['reviewer_comment'], $all[0]['reviewer'] ) );
		$this->assertArrayNotHasKey( 'tree', $rejected, 'the list stays small' );

		$this->assertSame( array( $mine ), array_column( $this->tool_ok( 'nexoforge-list-proposals', array( 'status' => 'rejected' ) )['proposals'], 'proposal_id' ) );
		$this->assertSame( array( $two ), array_column( $this->tool_ok( 'nexoforge-list-proposals', array( 'status' => 'pending' ) )['proposals'], 'proposal_id' ) );
		$this->assertSame( array(), $this->tool_ok( 'nexoforge-list-proposals', array( 'status' => 'approved' ) )['proposals'] );
		$this->assertSame( array( $two, $mine ), array_column( $this->tool_ok( 'nexoforge-list-proposals', array( 'target' => $page->ID ) )['proposals'], 'proposal_id' ) );
		$this->assertSame( array(), $this->tool_ok( 'nexoforge-list-proposals', array( 'target' => 999999 ) )['proposals'] );
	}

	/** @group divi */
	public function test_get_proposal_returns_one_with_its_tree_and_hides_other_peoples(): void {
		$page = $this->human_page();
		$id   = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'tree' => self::tree( '<h2>Mine</h2>' ), 'reason' => 'why' ) )['proposal_id'];
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$theirs = ( new Proposals() )->create( array( 'operation' => 'delete', 'target' => $page ) );
		wp_set_current_user( 0 );

		$one = $this->tool_ok( 'nexoforge-get-proposal', array( 'id' => $id ) );

		$this->assertSame( array( $id, 'pending', 'update', $page->ID, 'why' ), array( $one['proposal_id'], $one['status'], $one['operation'], $one['target'], $one['reason'] ) );
		$this->assertSame( '<h2>Mine</h2>', $one['tree'][0]['children'][0]['children'][0]['children'][0]['attrs']['content']['innerContent']['desktop']['value'] );
		$this->assertStringContainsString( 'No proposal found with ID ' . $theirs, $this->tool_failure( 'nexoforge-get-proposal', array( 'id' => $theirs ) ) );
		$this->assertStringContainsString( 'No proposal found with ID ' . $page->ID, $this->tool_failure( 'nexoforge-get-proposal', array( 'id' => $page->ID ) ), 'a page id is not a proposal' );
		$this->assertStringContainsString( 'No proposal found', $this->tool_failure( 'nexoforge-get-proposal', array( 'id' => 999999 ) ) );
	}

	public function test_the_proposal_tools_are_registered_read_only_and_private(): void {
		foreach ( array( 'list-proposals', 'get-proposal' ) as $slug ) {
			$ability = wp_get_ability( 'nexoforge/' . $slug );
			$this->assertNotNull( $ability, $slug );
			$this->assertSame( 'nexoforge', $ability->get_category() );
			$this->assertArrayNotHasKey( 'mcp', $ability->get_meta() );
			$a = $ability->get_meta()['annotations'];
			$this->assertSame( array( true, false, true ), array( $a['readonly'], $a['destructive'], $a['idempotent'] ), $slug );
		}
	}

	public function test_only_the_ai_user_may_use_the_proposal_tools(): void {
		$page  = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );
		wp_set_current_user( $this->ai_id );
		$id    = ( new Proposals() )->create( array( 'operation' => 'delete', 'target' => $page ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );

		foreach ( array( $admin, $other, 0 ) as $user ) {
			wp_set_current_user( $user );
			foreach ( array( 'list-proposals' => array(), 'get-proposal' => array( 'id' => $id ) ) as $slug => $input ) {
				$result = wp_get_ability( 'nexoforge/' . $slug )->check_permissions( $input );
				$this->assertWPError( $result, $slug . ' as user ' . $user );
				$this->assertSame( 'nexoforge_forbidden', $result->get_error_code(), $slug );
			}
		}
		wp_set_current_user( $this->ai_id );
		$this->assertTrue( wp_get_ability( 'nexoforge/list-proposals' )->check_permissions( array() ) );
		$this->assertTrue( wp_get_ability( 'nexoforge/get-proposal' )->check_permissions( array( 'id' => $id ) ) );
	}

	public function test_the_proposal_tools_are_refused_when_ai_access_is_off(): void {
		wp_set_current_user( $this->ai_id );
		( new Proposals() )->create( array( 'operation' => 'delete', 'target' => self::factory()->post->create_and_get( array( 'post_type' => 'page' ) ) ) );
		update_option( AiUser::ACCESS_OPTION, '0' );

		$result = wp_get_ability( 'nexoforge/list-proposals' )->check_permissions( array() );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_forbidden', $result->get_error_code() );
	}

	/** @group divi */
	public function test_proposals_never_show_up_in_list_content_or_get_content(): void {
		$page = $this->human_page();
		$id   = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'tree' => self::tree( 'zzz' ) ) )['proposal_id'];

		$list = $this->tool_ok( 'nexoforge-list-content', array( 'type' => 'page' ) );
		$this->assertNotContains( $id, array_column( $list['items'], 'id' ) );
		$this->assertNotSame( '', $this->tool_failure( 'nexoforge-get-content', array( 'id' => $id ) ) );
	}
	/** @group divi */
	public function test_every_proposal_result_carries_the_reviewer_link(): void {
		$page   = $this->human_page();
		$update = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'tree' => self::tree( '<p>AI</p>' ) ) );
		$delete = $this->tool_ok( 'nexoforge-delete-content', array( 'id' => $page->ID ) );

		foreach ( array( $update, $delete ) as $result ) {
			$this->assertSame( admin_url( 'admin-post.php' ) . '?action=nexoforge_preview&proposal=' . $result['proposal_id'], $result['preview_url'] );
			$this->assertSame( \NexoForge\Admin\ProposalsScreen::review_url( $result['proposal_id'] ), $result['review_url'] );
		}
	}

	/** @group divi */
	public function test_a_rollback_receipt_and_the_read_tools_carry_the_review_link_of_the_tab_the_proposal_is_in(): void {
		$page     = $this->human_page();
		$id       = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'tree' => self::tree( '<p>AI</p>' ) ) )['proposal_id'];
		$snapshot = ( new Snapshots() )->take( $page->ID, 'update' );
		$this->assertIsInt( $snapshot );
		$rollback = $this->tool_ok( 'nexoforge-rollback', array( 'snapshot_id' => $snapshot ) );
		$this->assertSame( \NexoForge\Admin\ProposalsScreen::review_url( $rollback['proposal_id'] ), $rollback['review_url'] );

		$this->assertSame( \NexoForge\Admin\ProposalsScreen::review_url( $id ), $this->tool_ok( 'nexoforge-get-proposal', array( 'id' => $id ) )['review_url'] );
		$listed = array_column( $this->tool_ok( 'nexoforge-list-proposals' )['proposals'], 'review_url', 'proposal_id' );
		$this->assertSame( \NexoForge\Admin\ProposalsScreen::review_url( $id ), $listed[ $id ] );

		( new Proposals() )->set_status( $id, 'rejected' );
		$this->assertStringContainsString( 'status=decided', $this->tool_ok( 'nexoforge-get-proposal', array( 'id' => $id ) )['review_url'] );
	}

	/** @group divi */
	public function test_get_proposal_returns_the_preview_link_and_the_structured_change_summary(): void {
		$page = $this->human_page();
		$id   = $this->tool_ok( 'nexoforge-update-content', array( 'id' => $page->ID, 'tree' => self::tree( '<p>Changed by the AI</p>' ) ) )['proposal_id'];
		$new  = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Brand new', 'tree' => self::tree( '<p>New</p>' ) ) )['proposal_id'];
		$del  = $this->tool_ok( 'nexoforge-delete-content', array( 'id' => $page->ID ) )['proposal_id'];

		$one = $this->tool_ok( 'nexoforge-get-proposal', array( 'id' => $id ) );

		$this->assertSame( Preview::open_url( $id ), $one['preview_url'] );
		$this->assertSame( array( 'added' => 0, 'removed' => 0, 'changed' => 1, 'moved' => 0 ), $one['summary']['counts'] );
		$this->assertSame( 0, $one['summary']['omitted'] );
		$this->assertFalse( $one['summary']['approximate'] );
		$change = $one['summary']['changes'][0];
		$this->assertSame( array( 'changed', 'divi/text' ), array( $change['kind'], $change['module'] ) );
		$this->assertSame( array( 'text', 'Changed by the AI' ), array( $change['changes'][0]['attribute'], $change['changes'][0]['after'] ) );
		$this->assertStringContainsString( 'Human text', $change['changes'][0]['before'] );
		$this->assertSame( 1, $this->tool_ok( 'nexoforge-get-proposal', array( 'id' => $new ) )['summary']['counts']['added'] );
		$this->assertNull( $this->tool_ok( 'nexoforge-get-proposal', array( 'id' => $del ) )['summary'] );
		( new Proposals() )->set_status( $new, 'rejected' );
		$this->assertNull( $this->tool_ok( 'nexoforge-get-proposal', array( 'id' => $new ) )['preview_url'], 'a rejected new page has nothing left to preview' );
		$this->assertArrayNotHasKey( 'summary', $this->tool_ok( 'nexoforge-list-proposals' )['proposals'][0], 'the list stays small' );
	}

}
