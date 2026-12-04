<?php

namespace NexoForge\Tests\Integration\Skill;

use NexoForge\Mcp\ConnectorKey;
use NexoForge\Tests\Integration\Mcp\McpClient;
use WP_UnitTestCase;

final class SkillTest extends WP_UnitTestCase {

	use McpClient;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_mcp();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** @return list<string> Topic names = skill markdown file names without .md. */
	private function files(): array {
		$topics = array();
		foreach ( glob( dirname( __DIR__, 3 ) . '/skill/*.md' ) as $file ) {
			$topics[] = basename( $file, '.md' );
		}
		sort( $topics );
		return $topics;
	}

	public function test_ability_is_read_only_private_and_needs_edit_pages(): void {
		$ability = wp_get_ability( 'nexoforge/get-skill' );
		$this->assertNotNull( $ability );
		$this->assertSame( 'nexoforge', $ability->get_category() );
		$this->assertArrayNotHasKey( 'mcp', $ability->get_meta() );
		$a = $ability->get_meta()['annotations'];
		$this->assertSame( array( true, false, true ), array( $a['readonly'], $a['destructive'], $a['idempotent'] ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $ability->check_permissions() === true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $ability->check_permissions() );
	}

	public function test_tools_list_includes_get_skill(): void {
		$headers                   = $this->bearer( ( new ConnectorKey() )->generate() );
		$init                      = $this->initialize( $headers );
		$headers['Mcp-Session-Id'] = $init->get_headers()['Mcp-Session-Id'] ?? '';
		$list                      = $this->payload( $this->rpc( 'tools/list', array(), $headers, array(), 2 ) );
		$tools                     = array_column( $list['result']['tools'], null, 'name' );

		$this->assertArrayHasKey( 'nexoforge-get-skill', $tools );
		$this->assertTrue( $tools['nexoforge-get-skill']['annotations']['readOnlyHint'] );
	}

	public function test_index_lists_every_skill_file_with_a_summary(): void {
		$result = $this->tool_ok( 'nexoforge-get-skill' );

		$this->assertEqualsCanonicalizing( $this->files(), wp_list_pluck( $result['topics'], 'topic' ) );
		foreach ( $result['topics'] as $topic ) {
			$this->assertNotSame( '', trim( $topic['summary'] ), $topic['topic'] );
			$this->assertNotSame( '', trim( $topic['title'] ), $topic['topic'] );
		}
		$this->assertContains( 'workflow', wp_list_pluck( $result['topics'], 'topic' ) );
		$this->assertContains( 'tree-format', wp_list_pluck( $result['topics'], 'topic' ) );
		$this->assertContains( 'patterns', wp_list_pluck( $result['topics'], 'topic' ) );
	}

	public function test_every_topic_returns_its_markdown(): void {
		foreach ( $this->files() as $topic ) {
			$result = $this->tool_ok( 'nexoforge-get-skill', array( 'topic' => $topic ) );
			$this->assertSame( $topic, $result['topic'] );
			$this->assertSame( file_get_contents( dirname( __DIR__, 3 ) . "/skill/{$topic}.md" ), $result['content'], $topic );
		}
	}

	public function test_the_workflow_explains_how_to_tell_the_user_about_a_proposal(): void {
		$content = (string) $this->tool_ok( 'nexoforge-get-skill', array( 'topic' => 'workflow' ) )['content'];
		$section = substr( $content, (int) strpos( $content, '## Proposal mode' ) );
		$this->assertStringContainsString( '`review_url`', $section, 'the link the AI gives in the chat' );
		$this->assertStringContainsString( 'waiting for', $section );
		$this->assertStringContainsString( '`applying`', $section );
		$this->assertStringContainsString( 'what the page shows', $section, 'approving again settles an applying proposal from the page' );
		$this->assertStringContainsString( 'rejects it', $section, 'otherwise a person checks the page and rejects it' );
		$this->assertStringContainsString( '`stale`', $section );
	}

	public function test_unknown_topic_is_a_tool_error_listing_the_topics(): void {
		$error = $this->tool_failure( 'nexoforge-get-skill', array( 'topic' => 'nope' ) );

		$this->assertStringContainsString( 'nope', $error );
		foreach ( $this->files() as $topic ) {
			$this->assertStringContainsString( $topic, $error );
		}
	}

	public function test_path_like_topics_never_read_files(): void {
		foreach ( array( '../nexoforge', '../../nexoforge.php', 'workflow.md', 'WORKFLOW' ) as $topic ) {
			$error = $this->tool_failure( 'nexoforge-get-skill', array( 'topic' => $topic ) );
			$this->assertStringContainsString( 'workflow', $error, $topic );
		}
	}

	public function test_initialize_tells_the_client_to_read_the_skill_first(): void {
		$init = $this->payload( $this->initialize( $this->bearer( ( new ConnectorKey() )->generate() ) ) );

		$instructions = (string) ( $init['result']['instructions'] ?? '' );
		$this->assertStringContainsString( 'nexoforge-get-skill', $instructions );
		$this->assertLessThan( 800, strlen( $instructions ) );
	}
}
