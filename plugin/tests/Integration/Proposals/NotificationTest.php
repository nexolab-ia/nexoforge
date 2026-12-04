<?php

namespace NexoForge\Tests\Integration\Proposals;

use NexoForge\Access\AiUser;
use NexoForge\Access\WriteMode;
use NexoForge\Admin\ProposalsScreen;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Notifier;
use NexoForge\Proposals\Proposals;
use WP_UnitTestCase;

/** S4: the people who may decide a proposal get an email when the AI makes one. */
final class NotificationTest extends WP_UnitTestCase {

	private int $ai = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( AiUser::ACCESS_OPTION );
		update_option( WriteMode::OPTION, WriteMode::PROPOSALS );
		$this->ai = ( new AiUser() )->create_ai_user();
		reset_phpmailer_instance();
		wp_set_current_user( $this->ai );
	}

	public function tear_down(): void {
		remove_all_filters( Notifier::FILTER );
		remove_all_filters( 'pre_wp_mail' );
		reset_phpmailer_instance();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function user( string $role, array $extra = array() ): \WP_User {
		return self::factory()->user->create_and_get( array_merge( array( 'role' => $role ), $extra ) );
	}

	/** @return list<string> Addresses mailed, in order. */
	private function mailed(): array {
		$to = array();
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $mail ) {
			foreach ( $mail['to'] as $recipient ) {
				$to[] = $recipient[0];
			}
		}
		return $to;
	}

	private function update( \WP_Post $page ) {
		return ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'title' => 'New title', 'reason' => 'Because the offer changed.' ) );
	}

	public function test_an_update_mails_who_may_edit_the_page_and_nobody_else(): void {
		$admin      = $this->user( 'administrator' );
		$editor     = $this->user( 'editor' );
		$author     = $this->user( 'author' );
		$subscriber = $this->user( 'subscriber' );
		$page       = self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_author' => $author->ID ) );

		$id = $this->update( $page );
		$this->assertIsInt( $id );

		$mailed = $this->mailed();
		$this->assertContains( $admin->user_email, $mailed );
		$this->assertContains( $editor->user_email, $mailed );
		$this->assertNotContains( $author->user_email, $mailed, 'an author cannot edit a published page' );
		$this->assertNotContains( $subscriber->user_email, $mailed );
	}

	public function test_the_target_author_is_mailed_when_they_may_edit_it(): void {
		$author = $this->user( 'author' );
		$post   = self::factory()->post->create_and_get( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => $author->ID ) );
		$other  = $this->user( 'author' );
		$this->update( $post );
		$this->assertContains( $author->user_email, $this->mailed() );
		$this->assertNotContains( $other->user_email, $this->mailed() );
	}

	public function test_a_new_page_mails_who_may_publish_that_type(): void {
		$editor      = $this->user( 'editor' );
		$contributor = $this->user( 'contributor' );
		$id          = ( new Proposals() )->create( array( 'operation' => 'create', 'type' => 'post', 'title' => 'T', 'status' => 'draft', 'prepared' => new PreparedContent( '<!-- x -->' ) ) );
		$this->assertIsInt( $id );
		$mailed = $this->mailed();
		$this->assertContains( $editor->user_email, $mailed );
		$this->assertNotContains( $contributor->user_email, $mailed );
	}

	public function test_a_deletion_is_mailed_only_to_who_may_delete_the_page(): void {
		$limited = $this->user( 'editor' );
		$limited->add_cap( 'delete_others_pages', false ); // may edit, may not delete
		$editor  = $this->user( 'editor' );
		$page    = self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->update( $page );
		$this->assertContains( $limited->user_email, $this->mailed(), 'may edit, so may decide an update' );

		reset_phpmailer_instance();
		( new Proposals() )->create( array( 'operation' => 'delete', 'target' => $page ) );
		$this->assertContains( $editor->user_email, $this->mailed() );
		$this->assertNotContains( $limited->user_email, $this->mailed() );
	}

	public function test_the_ai_user_is_never_mailed_even_when_a_filter_adds_it(): void {
		$this->user( 'administrator' );
		$ai_email = get_userdata( $this->ai )->user_email;
		add_filter( Notifier::FILTER, fn( $ids ) => array_merge( $ids, array( $this->ai ) ) );
		$this->update( self::factory()->post->create_and_get( array( 'post_type' => 'page' ) ) );
		$this->assertNotEmpty( $this->mailed() );
		$this->assertNotContains( $ai_email, $this->mailed() );
	}

	public function test_people_a_filter_adds_are_mailed_only_when_they_may_decide(): void {
		$this->user( 'administrator' );
		$subscriber = $this->user( 'subscriber' );
		$custom     = $this->user( 'subscriber' );
		$custom->add_cap( 'edit_pages' );
		$custom->add_cap( 'edit_others_pages' );
		$custom->add_cap( 'edit_published_pages' );
		add_filter( Notifier::FILTER, static fn( $ids ) => array_merge( $ids, array( $subscriber->ID, $custom->ID ) ) );

		$this->update( self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_status' => 'publish' ) ) );

		$this->assertNotContains( $subscriber->user_email, $this->mailed(), 'the mail carries what the proposal changes: only deciders get it' );
		$this->assertContains( $custom->user_email, $this->mailed(), 'a custom role that may decide is added through the filter' );
	}

	public function test_nobody_is_mailed_twice(): void {
		$admin = $this->user( 'administrator' );
		$page  = self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_author' => $admin->ID ) );
		add_filter( Notifier::FILTER, fn( $ids ) => array_merge( $ids, array( $admin->ID, $admin->ID ) ) );
		$this->update( $page );
		$this->assertSame( 1, count( array_keys( $this->mailed(), $admin->user_email, true ) ) );
		$this->assertSame( count( $this->mailed() ), count( array_unique( $this->mailed() ) ) );
	}

	public function test_the_recipients_are_capped(): void {
		for ( $i = 0; $i < Notifier::MAX_RECIPIENTS + 5; $i++ ) {
			$this->user( 'administrator' );
		}
		$this->update( self::factory()->post->create_and_get( array( 'post_type' => 'page' ) ) );
		$this->assertCount( Notifier::MAX_RECIPIENTS, $this->mailed() );
	}

	public function test_the_cap_also_holds_for_what_a_filter_returns(): void {
		$ids = array();
		for ( $i = 0; $i < Notifier::MAX_RECIPIENTS + 5; $i++ ) {
			$ids[] = $this->user( 'editor' )->ID;
		}
		add_filter( Notifier::FILTER, static fn() => array_reverse( $ids ) );
		$this->update( self::factory()->post->create_and_get( array( 'post_type' => 'page' ) ) );
		$this->assertCount( Notifier::MAX_RECIPIENTS, $this->mailed() );
	}

	public function test_the_filter_receives_the_ids_and_the_proposal_and_may_remove_everybody(): void {
		$admin = $this->user( 'administrator' );
		$seen  = array();
		add_filter(
			Notifier::FILTER,
			static function ( $ids, $proposal_id ) use ( &$seen ) {
				$seen = array( $ids, $proposal_id );
				return array();
			},
			10,
			2
		);
		$id = $this->update( self::factory()->post->create_and_get( array( 'post_type' => 'page' ) ) );
		$this->assertContains( $admin->ID, $seen[0] );
		$this->assertSame( $id, $seen[1] );
		$this->assertSame( array(), $this->mailed() );
	}

	public function test_no_mail_when_the_proposal_is_not_stored(): void {
		$this->user( 'administrator' );
		$result = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => self::factory()->post->create_and_get(), 'reason' => 'nothing to change' ) );
		$this->assertWPError( $result );
		$this->assertSame( array(), $this->mailed() );
	}

	public function test_a_mail_that_fails_does_not_fail_the_proposal(): void {
		$this->user( 'administrator' );
		add_filter( 'pre_wp_mail', '__return_false' );
		$id = $this->update( self::factory()->post->create_and_get( array( 'post_type' => 'page' ) ) );
		$this->assertIsInt( $id );
		$this->assertSame( 'pending', ( new Proposals() )->data( get_post( $id ) )['status'] );
	}

	public function test_the_mail_says_what_waits_and_links_to_the_review_and_the_preview(): void {
		$this->user( 'administrator' );
		$page = self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Pricing' ) );
		$id   = $this->update( $page );
		$mail = tests_retrieve_phpmailer_instance()->mock_sent[0];
		$this->assertStringContainsString( '#' . $id, $mail['subject'] );
		$this->assertStringContainsString( get_bloginfo( 'name' ), $mail['subject'] );
		$this->assertStringContainsString( ( new Proposals() )->summary( ( new Proposals() )->data( get_post( $id ) ) ), $mail['body'] );
		$this->assertStringContainsString( 'Because the offer changed.', $mail['body'] );
		$this->assertStringContainsString( ProposalsScreen::review_url( $id ), $mail['body'] );
		$this->assertStringContainsString( \NexoForge\Proposals\Preview::open_url( $id ), $mail['body'] );
		$this->assertStringNotContainsString( '<', $mail['body'] );
	}
}
