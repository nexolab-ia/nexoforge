<?php

namespace NexoForge\Tests\Integration\Audit;

use NexoForge\Access\AiUser;
use NexoForge\Access\WriteMode;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Proposals;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

/** S1.1, S2: the read-only audit-content ability, its permissions and its two targets (content and proposal). */
final class AuditAbilityTest extends WP_UnitTestCase {

	use AuditFixtures;
	use McpClient;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
		wp_set_current_user( $this->ai_id );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function ability(): \WP_Ability {
		return wp_get_ability( 'nexoforge/audit-content' );
	}

	private function page( string $status = 'publish', ?array $tree = null ): \WP_Post {
		$tree = $tree ?? self::tree( self::heading( 'Title', 'h1' ), self::image( null ) );
		return self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_title' => 'My page', 'post_status' => $status, 'post_content' => wp_slash( self::markup( $tree ) ) ) );
	}

	private function propose( array $args ) {
		$id = ( new Proposals() )->create( $args );
		$this->assertIsInt( $id );
		return $id;
	}

	public function test_it_is_registered_read_only_private_and_listed_by_the_server(): void {
		$ability = $this->ability();
		$this->assertNotNull( $ability );
		$this->assertSame( 'nexoforge', $ability->get_category() );
		$this->assertArrayNotHasKey( 'mcp', $ability->get_meta() );
		$a = $ability->get_meta()['annotations'];
		$this->assertSame( array( true, false, true ), array( $a['readonly'], $a['destructive'], $a['idempotent'] ) );
		foreach ( array( 'findings', 'counts', 'truncated', 'target', 'checks', 'heading-h1', 'image-alt', 'link-text' ) as $word ) {
			$this->assertStringContainsString( $word, $ability->get_description() );
		}

		foreach ( \NexoForge\Audit\Engine::CHECKS as $check ) {
			$this->assertStringContainsString( $check, $ability->get_description() );
		}
		$this->assertStringContainsString( 'effective level', $ability->get_description() );
		$this->assertStringNotContainsString( 'only when their level is set', $ability->get_description() );

		$headers = $this->bearer( ( new \NexoForge\Mcp\ConnectorKey() )->generate() );
		$init    = $this->initialize( $headers );
		$headers['Mcp-Session-Id'] = $init->get_headers()['Mcp-Session-Id'] ?? '';
		$tools = $this->payload( $this->rpc( 'tools/list', array(), $headers, array(), 2 ) )['result']['tools'];
		$this->assertContains( 'nexoforge-audit-content', wp_list_pluck( $tools, 'name' ) );
	}

	public function test_a_tools_call_through_the_server_audits_a_page(): void {
		$page   = $this->page();
		$result = self::layer1( $this->tool_ok( 'nexoforge-audit-content', array( 'id' => $page->ID ) ) );

		$this->assertSame( array( 'type' => 'page', 'id' => $page->ID, 'title' => 'My page' ), $result['target'] );
		$this->assertSame( array( 'image-alt' ), array_column( $result['findings'], 'check' ) );
		$this->assertSame( 1, $result['counts']['error'] );
	}

	public function test_exactly_one_of_id_or_proposal_is_required(): void {
		$page = $this->page();
		foreach ( array( array(), array( 'id' => $page->ID, 'proposal' => 5 ) ) as $input ) {
			$result = $this->ability()->check_permissions( $input );
			$this->assertWPError( $result, (string) wp_json_encode( $input ) );
			$this->assertSame( 'nexoforge_invalid_input', $result->get_error_code() );
			$this->assertStringContainsString( 'exactly one', $result->get_error_message() );
		}
	}

	public function test_content_permission_is_the_one_of_get_content(): void {
		$private = $this->page( 'private' ); // author is user 0/admin of the factory: the AI user cannot read it
		$public  = $this->page();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$sub     = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		foreach ( array( $this->ai_id, $admin, $sub, 0 ) as $user ) {
			wp_set_current_user( $user );
			foreach ( array( $private->ID, $public->ID, 999999 ) as $id ) {
				$expected = wp_get_ability( 'nexoforge/get-content' )->check_permissions( array( 'id' => $id ) );
				$actual   = $this->ability()->check_permissions( array( 'id' => $id ) );
				$this->assertSame( is_wp_error( $expected ), is_wp_error( $actual ), "user $user, id $id" );
				if ( is_wp_error( $expected ) ) {
					$this->assertSame( $expected->get_error_code(), $actual->get_error_code(), "user $user, id $id" );
				}
			}
		}
		wp_set_current_user( $sub );
		$this->assertSame( 'nexoforge_forbidden', $this->ability()->check_permissions( array( 'id' => $private->ID ) )->get_error_code() );
		wp_set_current_user( $admin );
		$this->assertTrue( $this->ability()->check_permissions( array( 'id' => $private->ID ) ) );
	}

	public function test_a_post_of_another_type_is_refused_like_get_content(): void {
		$post = self::factory()->post->create( array( 'post_type' => 'attachment' ) );

		$this->assertSame( 'nexoforge_wrong_type', $this->ability()->check_permissions( array( 'id' => $post ) )->get_error_code() );
	}

	public function test_a_proposal_audits_the_proposed_tree_of_an_update(): void {
		$page = $this->page( 'publish', self::tree( self::heading( 'Title', 'h1' ) ) );
		$id   = $this->propose( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( self::markup( self::tree( self::heading( 'Title', 'h1' ), self::button( 'click here', '' ) ) ) ) ) );

		$result = $this->ability()->execute( array( 'proposal' => $id ) );

		$this->assertNotWPError( $result );
		$result = self::layer1( $result );
		$this->assertSame( array( 'type' => 'proposal', 'id' => $id, 'title' => 'My page', 'operation' => 'update', 'target_id' => $page->ID ), $result['target'] );
		$this->assertSame( array( 'link-text', 'button-url' ), array_column( $result['findings'], 'check' ) );
		$this->assertSame( array( 'warning', 'warning' ), array_column( $result['findings'], 'severity' ) );
		$this->assertSame( array( 'error' => 0, 'warning' => 2, 'notice' => 0 ), $result['counts'] );
	}

	public function test_a_proposal_that_creates_a_page_uses_the_proposed_title(): void {
		$id = $this->propose( array( 'operation' => 'create', 'type' => 'page', 'title' => 'New landing', 'status' => 'draft', 'prepared' => new PreparedContent( self::markup( self::tree( self::image( '' ) ) ) ) ) );

		$result = self::layer1( $this->tool_ok( 'nexoforge-audit-content', array( 'proposal' => $id ) ) );

		$this->assertSame( array( 'type' => 'proposal', 'id' => $id, 'title' => 'New landing', 'operation' => 'create', 'target_id' => 0 ), $result['target'] );
		$this->assertSame( array( 'heading-h1', 'image-alt' ), array_column( $result['findings'], 'check' ) );
	}

	public function test_a_create_proposal_lists_only_the_checks_that_ran(): void {
		$id = $this->propose( array( 'operation' => 'create', 'type' => 'page', 'title' => 'New landing', 'status' => 'draft', 'prepared' => new PreparedContent( self::markup( self::tree( self::heading( 'Title', 'h1' ) ) ) ) ) );

		$result = $this->tool_ok( 'nexoforge-audit-content', array( 'proposal' => $id ) );

		$this->assertSame( array( 'heading-h1', 'heading-skip', 'image-alt', 'link-text', 'button-url', 'long-text', 'image-weight', 'page-size', 'seo-title' ), $result['checks'] );
	}

	public function test_an_update_proposal_whose_page_was_deleted_gets_its_own_note(): void {
		$page = $this->page( 'publish', self::tree( self::heading( 'Title', 'h1' ) ) );
		$id   = $this->propose( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( self::markup( self::tree( self::heading( 'Title', 'h1' ) ) ) ) ) );
		wp_delete_post( $page->ID, true );

		$result = $this->ability()->execute( array( 'proposal' => $id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( $page->ID, $result['target']['target_id'] );
		$this->assertStringContainsString( 'no longer exists', $result['note'] );
		$this->assertStringNotContainsString( 'does not exist yet', $result['note'] );
	}

	public function test_a_delete_proposal_is_refused_with_a_clear_message(): void {
		$id = $this->propose( array( 'operation' => 'delete', 'target' => $this->page() ) );

		$result = $this->ability()->execute( array( 'proposal' => $id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_audit_nothing', $result->get_error_code() );
		$this->assertStringContainsString( 'deletes the content', $result->get_error_message() );
		$this->assertStringContainsString( 'nothing to audit', $this->tool_failure( 'nexoforge-audit-content', array( 'proposal' => $id ) ) );
	}

	public function test_a_proposal_without_content_is_refused_too(): void {
		$page = $this->page();
		$id   = $this->propose( array( 'operation' => 'update', 'target' => $page, 'title' => 'Only a new title' ) );

		$result = $this->ability()->execute( array( 'proposal' => $id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'nexoforge_audit_nothing', $result->get_error_code() );
	}

	public function test_proposals_are_for_the_ai_user_and_for_its_own_proposals_only(): void {
		$page  = $this->page();
		$mine  = $this->propose( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( self::markup( self::tree( self::image( null ) ) ) ) ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		foreach ( array( $admin, 0 ) as $user ) {
			wp_set_current_user( $user );
			$denied = $this->ability()->check_permissions( array( 'proposal' => $mine ) );
			$this->assertWPError( $denied, "user $user" );
			$this->assertSame( 'nexoforge_forbidden', $denied->get_error_code() );
		}

		// A second AI-flagged user cannot be created (one AI user), so someone else's proposal is one authored by another account.
		$other = self::factory()->post->create( array( 'post_type' => Proposals::POST_TYPE, 'post_status' => 'publish', 'post_author' => $admin ) );
		wp_set_current_user( $this->ai_id );
		foreach ( array( $other, $page->ID, 999999 ) as $id ) {
			$missing = $this->ability()->check_permissions( array( 'proposal' => $id ) );
			$this->assertWPError( $missing, (string) $id );
			$this->assertSame( 'nexoforge_proposal_not_found', $missing->get_error_code(), (string) $id );
			$this->assertStringContainsString( 'No proposal found with ID ' . $id, $this->tool_failure( 'nexoforge-audit-content', array( 'proposal' => $id ) ) );
		}
		$this->assertTrue( $this->ability()->check_permissions( array( 'proposal' => $mine ) ) );
	}

	public function test_it_is_refused_when_ai_access_is_off(): void {
		$page = $this->page();
		$id   = $this->propose( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( self::markup( self::tree( self::image( null ) ) ) ) ) );
		update_option( AiUser::ACCESS_OPTION, '0' );

		$this->assertWPError( $this->ability()->check_permissions( array( 'proposal' => $id ) ) );
	}

	public function test_auditing_changes_nothing_on_the_site(): void {
		update_option( WriteMode::OPTION, WriteMode::PROPOSALS );
		$page = $this->page();
		$id   = $this->propose( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( self::markup( self::tree( self::image( null ) ) ) ) ) );
		$snap = function () use ( $page, $id ): array {
			clean_post_cache( $page->ID );
			clean_post_cache( $id );
			$p = get_post( $page->ID );
			$q = get_post( $id );
			wp_cache_delete( 'alloptions', 'options' );
			$options = wp_load_alloptions();
			unset( $options['cron'] );
			return array(
				array( $p->post_content, $p->post_modified, $p->post_modified_gmt, $p->post_title, $p->post_status ),
				array( $q->post_content, $q->post_modified_gmt, $q->post_status ),
				get_post_meta( $page->ID ),
				get_post_meta( $id ),
				$options,
				array_sum( array_map( 'intval', (array) wp_count_posts( 'page' ) ) ),
				array_sum( array_map( 'intval', (array) wp_count_posts( Proposals::POST_TYPE ) ) ),
				array_sum( array_map( 'intval', (array) wp_count_posts( \NexoForge\Snapshots\Snapshots::POST_TYPE ) ) ),
			);
		};
		$before = $snap();

		$first  = $this->ability()->execute( array( 'id' => $page->ID ) );
		$second = $this->ability()->execute( array( 'proposal' => $id ) );
		$third  = $this->ability()->execute( array( 'id' => $page->ID ) );

		$this->assertNotWPError( $first );
		$this->assertNotWPError( $second );
		$this->assertSame( $first, $third, 'idempotent' );
		$this->assertSame( $before, $snap() );
	}

	public function test_an_audit_runs_no_write_query_and_no_http_request(): void {
		$page     = $this->page();
		$proposal = $this->propose( array( 'operation' => 'update', 'target' => $page, 'prepared' => new PreparedContent( self::markup( self::tree( self::image( null ) ) ) ) ) );
		$writes   = array();
		$http     = 0;
		$count_writes = static function ( $sql ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql ) ) {
				$writes[] = $sql;
			}
			return $sql;
		};
		$count_http   = static function () use ( &$http ) {
			++$http;
			return new \WP_Error( 'blocked', 'no requests' );
		};
		add_filter( 'query', $count_writes );
		add_filter( 'pre_http_request', $count_http );
		try {
			$this->assertNotWPError( $this->ability()->execute( array( 'id' => $page->ID ) ) );
			$this->assertNotWPError( $this->ability()->execute( array( 'proposal' => $proposal ) ) );
		} finally {
			remove_filter( 'query', $count_writes );
			remove_filter( 'pre_http_request', $count_http );
		}

		$this->assertSame( array(), $writes );
		$this->assertSame( 0, $http );
	}

	/** @group divi */
	public function test_divi_renders_the_titles_in_the_heading_tags_the_audit_assumes(): void {
		$tree   = self::tree(
			self::heading( 'Rendered heading', null ),
			self::titled( 'blurb', 'Rendered blurb', '<p>Body</p>' ),
			self::titled( 'cta', 'Rendered cta', '<p>Body</p>' )
		);
		$result = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Rendered', 'status' => 'draft', 'tree' => $tree ) );
		$post   = get_post( $result['id'] );
		$html   = apply_filters( 'the_content', $post->post_content );

		$stored = \NexoForge\Content\TreeSerializer::to_tree( $post->post_content );
		$this->assertSame( array( 'text' => 'Rendered blurb' ), $stored[0]['children'][0]['children'][0]['children'][1]['attrs']['title']['innerContent']['desktop']['value'], 'the object title survives validation and storage unchanged' );
		foreach ( array( 'Rendered heading' => 'h1', 'Rendered blurb' => 'h4', 'Rendered cta' => 'h2' ) as $title => $tag ) {
			$this->assertMatchesRegularExpression( '#<' . $tag . '\b[^>]*>(\s*<[^>]+>)*\s*' . $title . '#', $html, "$title renders in <$tag>" );
		}
		$audit = $this->ability()->execute( array( 'id' => $post->ID ) );
		$this->assertNotWPError( $audit );
		$audit = self::layer1( $audit );
		$this->assertSame( array( 'heading-skip' ), array_column( $audit['findings'], 'check' ), 'h1 then the blurb h4 skips; no second H1' );
		$this->assertStringContainsString( 'Blurb 1', $audit['findings'][0]['path'] );
	}

	/** @group divi */
	public function test_divi_renders_non_h1_h6_levels_as_non_headings(): void {
		$tree = self::tree( self::heading( 'Top', 'h1' ), self::heading( 'Hd h7', 'h7' ), self::heading( 'Hd P', 'p' ), self::titled( 'blurb', 'B p', '', 'p' ) );
		$r    = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => 'Levels', 'status' => 'draft', 'tree' => $tree ) );
		$html = apply_filters( 'the_content', get_post( $r['id'] )->post_content );

		$this->assertMatchesRegularExpression( '#<h7\b[^>]*>\s*Hd h7#', $html );
		$this->assertMatchesRegularExpression( '#<p\b[^>]*et_pb_module_header[^>]*>\s*Hd P#', $html );
		$this->assertSame( array(), array_column( self::layer1( $this->ability()->execute( array( 'id' => $r['id'] ) ) )['findings'], 'check' ), 'non-heading tags are not headings' );
	}

	/** @group divi */
	public function test_divi_renders_a_blurb_image_only_in_image_mode(): void {
		foreach ( array( 'off' => true, 'unset' => true, 'on' => false ) as $mode => $shows ) {
			$tree = self::tree( self::heading( 'Top', 'h1' ), self::blurb_image( null, 'unset' === $mode ? null : $mode ) );
			$r    = $this->tool_ok( 'nexoforge-create-content', array( 'type' => 'page', 'title' => "Blurb $mode", 'status' => 'draft', 'tree' => $tree ) );
			$html = apply_filters( 'the_content', get_post( $r['id'] )->post_content );
			$img  = preg_match( '#<img\b[^>]*b\.jpg[^>]*>#', $html, $m ) ? $m[0] : '';

			$this->assertSame( $shows, '' !== $img, "useIcon $mode: image rendered" );
			if ( $shows ) {
				$this->assertDoesNotMatchRegularExpression( '#\balt="[^"]+"#', $img, "useIcon $mode: rendered without alt" );
			}
			$checks = array_column( self::layer1( $this->ability()->execute( array( 'id' => $r['id'] ) ) )['findings'], 'check' );
			$this->assertSame( $shows ? array( 'image-alt' ) : array(), $checks, "useIcon $mode: audit agrees with the render" );
		}
	}
}
