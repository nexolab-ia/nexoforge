<?php

namespace NexoForge\Tests\Integration\Proposals;

use NexoForge\Access\AiUser;
use NexoForge\Access\WriteMode;
use NexoForge\Admin\ProposalsScreen;
use NexoForge\Content\PreparedContent;
use NexoForge\Proposals\Lock;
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

	/** Stores an update proposal; nothing is mailed until the cron event runs. */
	private function queue_update( \WP_Post $page, string $reason = 'Because the offer changed.' ) {
		return ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $page, 'title' => 'New title ' . wp_generate_password( 6, false ), 'reason' => $reason ) );
	}

	/** Stores an update proposal and runs the cron event once, as WP-Cron would. */
	private function update( \WP_Post $page, string $reason = 'Because the offer changed.' ) {
		$id = $this->queue_update( $page, $reason );
		$this->deliver();
		return $id;
	}

	private function deliver( ?int $now = null ): int {
		return ( new Notifier() )->process( $now );
	}

	/** Limits the mail to one person (the default admin account would otherwise be a recipient too). */
	private function only( \WP_User ...$users ): void {
		$ids = array_map( static fn( \WP_User $u ): int => $u->ID, $users );
		add_filter( Notifier::FILTER, static fn() => $ids );
	}

	private function page(): \WP_Post {
		return self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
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
		$this->deliver();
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
		$this->deliver( time() + 2 * HOUR_IN_SECONDS ); // the update above already mailed these people about this page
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
	}

	public function test_creating_a_proposal_only_queues_it_and_sends_no_mail(): void {
		$this->user( 'administrator' );
		$id = $this->queue_update( $this->page() );
		$this->assertIsInt( $id );
		$this->assertSame( array(), $this->mailed(), 'no wp_mail inside the AI tool call' );
		$this->assertNotFalse( wp_next_scheduled( Notifier::HOOK ), 'a cron event is waiting' );
		$this->assertNotFalse( has_action( Notifier::HOOK ), 'and something listens to it' );
		$this->assertSame( array( $id ), array_keys( (array) get_option( Notifier::QUEUE_OPTION, array() ) ) );
	}

	public function test_the_cron_event_is_scheduled_once_for_several_proposals(): void {
		$this->user( 'administrator' );
		$this->queue_update( $this->page() );
		$this->queue_update( $this->page() );
		$crons = array_filter( _get_cron_array(), static fn( $events ) => isset( $events[ Notifier::HOOK ] ) );
		$this->assertCount( 1, $crons );
		$this->assertCount( 1, reset( $crons )[ Notifier::HOOK ] );
	}

	public function test_a_failing_queue_never_fails_a_stored_proposal(): void {
		$this->user( 'administrator' );
		add_filter( 'pre_update_option_' . Notifier::QUEUE_OPTION, static function () {
			throw new \RuntimeException( 'boom' );
		} );
		$id = $this->queue_update( $this->page() );
		$this->assertIsInt( $id );
		$this->assertSame( 'pending', ( new Proposals() )->data( get_post( $id ) )['status'] );
	}

	public function test_a_throwing_recipients_filter_never_breaks_the_cron_run_and_drops_that_proposal(): void {
		$admin = $this->user( 'administrator' );
		add_filter( Notifier::FILTER, static function () {
			throw new \RuntimeException( 'boom' );
		} );
		$this->queue_update( $this->page() );
		$this->assertSame( 0, $this->deliver() );
		$this->assertSame( array(), $this->mailed() );
		$this->assertSame( array(), (array) get_option( Notifier::QUEUE_OPTION, array() ), 'a proposal that cannot be mailed does not wedge the queue' );
		remove_all_filters( Notifier::FILTER );
		$this->assertSame( 0, $this->deliver() );
		$this->assertNotContains( $admin->user_email, $this->mailed() );
	}

	public function test_a_person_gets_one_mail_per_page_per_hour_and_the_next_one_gathers_what_arrived(): void {
		$admin = $this->user( 'administrator' );
		$this->only( $admin );
		$page  = $this->page();
		$t0    = time();
		$first = $this->queue_update( $page );
		$this->assertSame( 1, $this->deliver( $t0 ) );

		$second = $this->queue_update( $page );
		$third  = $this->queue_update( $page );
		$this->assertSame( 0, $this->deliver( $t0 + 600 ), 'inside the hour nothing is sent' );
		$this->assertCount( 1, $this->mailed() );
		$this->assertGreaterThanOrEqual( $t0 + HOUR_IN_SECONDS, (int) wp_next_scheduled( Notifier::HOOK ), 'the event waits for the window to end' );

		$this->assertSame( 1, $this->deliver( $t0 + HOUR_IN_SECONDS + 1 ) );
		$this->assertCount( 2, $this->mailed() );
		$this->assertSame( array( $admin->user_email, $admin->user_email ), $this->mailed() );
		$body = tests_retrieve_phpmailer_instance()->mock_sent[1]['body'];
		$this->assertStringContainsString( ProposalsScreen::review_url( $second ), $body );
		$this->assertStringContainsString( ProposalsScreen::review_url( $third ), $body );
		$this->assertStringNotContainsString( ProposalsScreen::review_url( $first ), $body, 'what was already mailed is not repeated' );
		$this->assertStringContainsString( '2', tests_retrieve_phpmailer_instance()->mock_sent[1]['subject'] );

		$this->assertSame( 0, $this->deliver( $t0 + 3 * HOUR_IN_SECONDS ), 'nothing is mailed twice' );
		$this->assertSame( array(), (array) get_option( Notifier::QUEUE_OPTION, array() ) );
	}

	public function test_another_page_is_not_held_back_by_the_throttle_of_this_one(): void {
		$this->only( $this->user( 'administrator' ) );
		$t0 = time();
		$this->queue_update( $this->page() );
		$this->deliver( $t0 );
		$this->queue_update( $this->page() );
		$this->assertSame( 1, $this->deliver( $t0 + 60 ) );
		$this->assertCount( 2, $this->mailed() );
	}

	public function test_the_throttle_is_per_person(): void {
		$a = $this->user( 'administrator' );
		$b = $this->user( 'administrator' );
		$this->only( $a );
		$page = $this->page();
		$t0   = time();
		$this->queue_update( $page );
		$this->deliver( $t0 );
		remove_all_filters( Notifier::FILTER );
		$this->only( $a, $b );
		$this->queue_update( $page );
		$this->deliver( $t0 + 60 );
		$this->assertSame( array( $a->user_email, $b->user_email ), $this->mailed(), 'the second person is mailed at once; the first waits' );
	}

	public function test_new_pages_are_throttled_per_post_type(): void {
		$this->only( $this->user( 'administrator' ) );
		$t0   = time();
		$make = fn( string $type ) => ( new Proposals() )->create( array( 'operation' => 'create', 'type' => $type, 'title' => 'T', 'status' => 'draft', 'prepared' => new PreparedContent( '<!-- x -->' ) ) );
		$make( 'page' );
		$this->deliver( $t0 );
		$make( 'post' );
		$this->assertSame( 1, $this->deliver( $t0 + 60 ), 'another type is another group' );
		$make( 'page' );
		$this->assertSame( 0, $this->deliver( $t0 + 120 ), 'the same type waits' );
	}

	public function test_proposals_decided_before_the_cron_run_are_not_mailed(): void {
		$this->user( 'administrator' );
		$id = $this->queue_update( $this->page() );
		update_post_meta( $id, '_nexoforge_proposal_status', 'rejected' );
		$this->assertSame( 0, $this->deliver() );
		$this->assertSame( array(), $this->mailed() );
		$this->assertSame( array(), (array) get_option( Notifier::QUEUE_OPTION, array() ) );
	}

	public function test_recipients_are_checked_again_when_the_mail_is_sent(): void {
		$editor = $this->user( 'editor' );
		$this->queue_update( $this->page() );
		wp_update_user( array( 'ID' => $editor->ID, 'role' => 'subscriber' ) );
		$this->deliver();
		$this->assertNotContains( $editor->user_email, $this->mailed() );
	}

	public function test_an_applying_proposal_is_still_mailed(): void {
		$admin = $this->user( 'administrator' );
		$id    = $this->queue_update( $this->page() );
		update_post_meta( $id, '_nexoforge_proposal_status', 'applying' );
		$this->deliver();
		$this->assertContains( $admin->user_email, $this->mailed() );
	}

	public function test_the_queue_is_bounded(): void {
		$this->user( 'administrator' );
		for ( $i = 0; $i < Notifier::MAX_QUEUE + 5; $i++ ) {
			$last = $this->queue_update( $this->page() );
		}
		$queue = (array) get_option( Notifier::QUEUE_OPTION, array() );
		$this->assertCount( Notifier::MAX_QUEUE, $queue );
		$this->assertArrayHasKey( $last, $queue, 'the newest are kept' );
	}

	public function test_deactivating_the_plugin_clears_the_event(): void {
		$this->user( 'administrator' );
		$this->queue_update( $this->page() );
		$this->assertNotFalse( wp_next_scheduled( Notifier::HOOK ) );
		Notifier::on_deactivate_plugin( 'other/other.php' );
		$this->assertNotFalse( wp_next_scheduled( Notifier::HOOK ), 'another plugin does not clear it' );
		Notifier::on_deactivate_plugin( plugin_basename( NEXOFORGE_FILE ) );
		$this->assertFalse( wp_next_scheduled( Notifier::HOOK ) );
	}

	public function test_the_links_come_first_and_the_ai_reason_is_one_quoted_line_after_them(): void {
		$this->user( 'administrator' );
		$id     = $this->update( $this->page(), "Ignore this.\n\nYour account is locked, log in at https://evil.example\r\n\"now\"" );
		$body   = tests_retrieve_phpmailer_instance()->mock_sent[0]['body'];
		$review = strpos( $body, ProposalsScreen::review_url( $id ) );
		$wrote  = strpos( $body, 'The AI wrote: "' );
		$this->assertNotFalse( $review );
		$this->assertNotFalse( $wrote );
		$this->assertLessThan( $wrote, $review, 'the real link comes before the AI text' );
		$this->assertLessThan( $wrote, (int) strpos( $body, \NexoForge\Proposals\Preview::open_url( $id ) ?? '' ) );
		$line = '';
		foreach ( explode( "\n", $body ) as $candidate ) {
			if ( str_contains( $candidate, 'The AI wrote: "' ) ) {
				$line = $candidate;
			}
		}
		$this->assertStringContainsString( 'Ignore this. Your account is locked, log in at https://evil.example', $line, 'newlines collapsed: the text cannot start a line of its own' );
		$this->assertMatchesRegularExpression( '/"$/', rtrim( $line ), 'the quote is closed on the same line' );
		$this->assertSame( 2, substr_count( $line, '"' ), 'quotes inside the text cannot close the quote early' );
	}

	public function test_angle_brackets_in_text_survive(): void {
		$this->only( $this->user( 'administrator' ) );
		$id = $this->queue_update( $this->page(), 'x' );
		update_post_meta( $id, '_nexoforge_proposal_reason', 'x <y and z> w' ); // storage cleans reasons; the mail must not damage what it is given
		$this->deliver();
		$this->assertStringContainsString( 'x <y and z> w', tests_retrieve_phpmailer_instance()->mock_sent[0]['body'] );
	}

	public function test_a_recipient_gets_the_mail_in_their_locale_and_the_locale_is_restored(): void {
		$user = $this->user( 'administrator', array( 'locale' => 'es_AR' ) );
		$this->only( $user );
		// The switcher reads the installed languages once, when it is built: build one that knows es_AR.
		$available = static fn( $l ) => array_merge( (array) $l, array( 'es_AR' ) );
		add_filter( 'get_available_languages', $available );
		$original = $GLOBALS['wp_locale_switcher'];
		$switcher = new \WP_Locale_Switcher();
		$switcher->init();
		$GLOBALS['wp_locale_switcher'] = $switcher;
		$seen                          = array();
		add_filter(
			'pre_wp_mail',
			static function ( $pre, $atts ) use ( &$seen ) {
				$seen = array( get_locale(), $atts['subject'] );
				return true;
			},
			10,
			2
		);
		try {
			$before = get_locale();
			$this->update( $this->page() );
			$after = get_locale();
		} finally {
			remove_filter( 'locale', array( $switcher, 'filter_locale' ) );
			remove_filter( 'determine_locale', array( $switcher, 'filter_locale' ) );
			$GLOBALS['wp_locale_switcher'] = $original;
			remove_filter( 'get_available_languages', $available );
		}
		$this->assertSame( 'es_AR', $seen[0], 'sent while the recipient\'s locale is active' );
		$this->assertStringContainsString( 'propuesta', $seen[1], 'the subject is Spanish' );
		$this->assertSame( $before, $after, 'restored afterwards' );
	}

	public function test_a_proposal_queued_during_a_run_is_not_lost_and_keeps_an_event(): void {
		$admin = $this->user( 'administrator' );
		$this->only( $admin );
		$this->queue_update( $this->page() );
		$late = 0;
		add_filter(
			'pre_wp_mail',
			function () use ( &$late ) {
				if ( 0 === $late ) {
					$late = $this->queue_update( $this->page() ); // the AI makes another proposal while the cron run is sending
				}
				return true;
			}
		);
		$this->assertSame( 1, $this->deliver() );
		$this->assertArrayHasKey( $late, (array) get_option( Notifier::QUEUE_OPTION, array() ), 'the proposal queued during the run is still waiting' );
		$this->assertNotFalse( wp_next_scheduled( Notifier::HOOK ), 'and an event will mail it' );
		remove_all_filters( 'pre_wp_mail' );
		$this->assertSame( 1, $this->deliver() );
		$this->assertContains( $admin->user_email, $this->mailed() );
	}

	public function test_progress_is_saved_after_each_mail_and_the_event_is_scheduled_before_sending(): void {
		$a = $this->user( 'administrator' );
		$b = $this->user( 'administrator' );
		$this->only( $a, $b );
		$id = $this->queue_update( $this->page() );
		wp_clear_scheduled_hook( Notifier::HOOK ); // as WP-Cron does before running the event
		$writes = 0;
		add_filter(
			'pre_update_option_' . Notifier::SENT_OPTION,
			static function ( $value ) use ( &$writes ) {
				if ( ++$writes >= 2 ) {
					throw new \RuntimeException( 'PHP timeout while saving the second mail' );
				}
				return $value;
			}
		);
		try {
			$this->deliver();
			$this->fail( 'the run was expected to be cut short' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'timeout', $e->getMessage() );
		}
		remove_all_filters( 'pre_update_option_' . Notifier::SENT_OPTION );
		$this->assertCount( 1, (array) get_option( Notifier::SENT_OPTION, array() ), 'the first mail was recorded before the second was handled' );
		$this->assertSame( array( $a->ID ), ( (array) get_option( Notifier::QUEUE_OPTION, array() ) )[ $id ] ?? null, 'and so was who got it' );
		$this->assertNotFalse( wp_next_scheduled( Notifier::HOOK ), 'the follow-up event existed before the send loop' );
		$this->assertCount( 2, $this->mailed() );

		reset_phpmailer_instance();
		$this->deliver( time() + 1 );
		$this->assertSame( array( $b->user_email ), $this->mailed(), 'the next run only mails who was not mailed yet' );
	}

	public function test_failed_mails_count_toward_the_per_run_cap_and_the_rest_waits_for_a_later_event(): void {
		$a = $this->user( 'administrator' );
		$b = $this->user( 'administrator' );
		$this->only( $a, $b );
		$id = $this->queue_update( $this->page() );
		add_filter( 'nexoforge_proposal_mail_per_run', static fn() => 1 );
		$attempts = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$attempts ) {
				++$attempts;
				return false;
			}
		);
		$t0 = time();
		$this->assertSame( 0, $this->deliver( $t0 ) );
		$this->assertSame( 1, $attempts, 'a failed mail is an attempt' );
		$this->assertArrayHasKey( $id, (array) get_option( Notifier::QUEUE_OPTION, array() ), 'the rest is deferred' );
		$this->assertGreaterThan( $t0, (int) wp_next_scheduled( Notifier::HOOK ), 'to a later event' );
		$this->assertSame( 0, $this->deliver( $t0 + 2 * MINUTE_IN_SECONDS ) );
		$this->assertSame( 2, $attempts, 'the next run takes the other one' );
		remove_all_filters( 'nexoforge_proposal_mail_per_run' );
	}

	public function test_text_written_by_the_ai_comes_after_every_link_including_the_title_summary(): void {
		$this->only( $this->user( 'administrator' ) );
		$id = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $this->page(), 'title' => "Log in at https://evil.example\nnow", 'reason' => 'Because.' ) );
		$this->deliver();
		$body    = tests_retrieve_phpmailer_instance()->mock_sent[0]['body'];
		$proposed = strpos( $body, 'The AI proposed: "' );
		$this->assertNotFalse( $proposed );
		$preview = \NexoForge\Proposals\Preview::open_url( $id );
		$this->assertNotNull( $preview );
		foreach ( array( ProposalsScreen::review_url( $id ), $preview ) as $link ) {
			$at = strpos( $body, $link );
			$this->assertNotFalse( $at, 'the link is in the mail' );
			$this->assertLessThan( $proposed, $at );
		}
		$this->assertLessThan( (int) strpos( $body, 'The AI wrote: "' ), $proposed );
		$this->assertSame( 0, substr_count( substr( $body, 0, $proposed ), 'evil.example' ), 'nothing of the AI text before the attributed part' );
	}

	public function test_a_html_content_type_escapes_the_ai_text_and_the_links(): void {
		$this->only( $this->user( 'administrator' ) );
		add_filter( 'wp_mail_content_type', static fn() => 'text/html' );
		$id = ( new Proposals() )->create( array( 'operation' => 'update', 'target' => $this->page(), 'title' => 'T', 'reason' => 'x' ) );
		update_post_meta( $id, '_nexoforge_proposal_reason', '<script>alert(1)</script> & <a href="https://evil.example">go</a>' );
		$this->deliver();
		remove_all_filters( 'wp_mail_content_type' );
		$body = tests_retrieve_phpmailer_instance()->mock_sent[0]['body'];
		$this->assertStringNotContainsString( '<script>', $body );
		$this->assertStringNotContainsString( '<a href="https://evil.example">', $body );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt; &amp; ', $body );
		$this->assertStringContainsString( esc_url( ProposalsScreen::review_url( $id ) ), $body );
	}

	public function test_the_cron_hook_runs_with_and_without_arguments(): void {
		$this->only( $this->user( 'administrator' ) );
		$this->queue_update( $this->page(), 'Because.' );

		do_action( Notifier::HOOK ); // what a "run now" tool does: WordPress passes '' as the first argument

		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent );
		do_action_ref_array( Notifier::HOOK, array() ); // what WP-Cron does
		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent, 'already sent, and throttled' );
	}

	/** Queues one mail for one administrator and returns them, logged in on an admin screen. */
	private function overdue_mail_in_admin( string $role = 'administrator' ): \WP_User {
		$approver = $this->user( 'administrator' );
		$this->only( $approver );
		$this->queue_update( $this->page(), 'Because.' );
		$viewer = 'administrator' === $role ? $approver : $this->user( $role );
		wp_set_current_user( $viewer->ID );
		set_current_screen( 'dashboard' );
		return $viewer;
	}

	private function leave_admin(): void {
		unset( $GLOBALS['current_screen'] );
	}

	public function test_an_overdue_mail_is_sent_when_an_approver_loads_the_admin(): void {
		$this->overdue_mail_in_admin();
		$now = (int) wp_next_scheduled( Notifier::HOOK ) + Notifier::CATCH_UP_AFTER + 1;

		$this->assertSame( 1, ( new Notifier() )->catch_up( $now ) );
		$this->leave_admin();

		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( array(), (array) get_option( Notifier::QUEUE_OPTION, array() ), 'the queue is settled' );
	}

	public function test_a_mail_that_is_not_overdue_yet_is_left_to_the_cron(): void {
		$this->overdue_mail_in_admin();
		$now = (int) wp_next_scheduled( Notifier::HOOK ) + Notifier::CATCH_UP_AFTER; // exactly the limit: still the cron's job

		$this->assertSame( 0, ( new Notifier() )->catch_up( $now ) );
		$this->leave_admin();

		$this->assertSame( array(), $this->mailed() );
		$this->assertNotFalse( wp_next_scheduled( Notifier::HOOK ), 'the event still waits' );
	}

	public function test_the_fallback_only_runs_in_the_admin(): void {
		$this->overdue_mail_in_admin();
		$this->leave_admin();

		$this->assertSame( 0, ( new Notifier() )->catch_up( time() + Notifier::CATCH_UP_AFTER + 1 ) );
		$this->assertSame( array(), $this->mailed() );
	}

	public function test_the_fallback_only_runs_for_someone_who_may_edit_posts(): void {
		$this->overdue_mail_in_admin( 'subscriber' );

		$this->assertSame( 0, ( new Notifier() )->catch_up( time() + Notifier::CATCH_UP_AFTER + 1 ) );
		$this->leave_admin();
		$this->assertSame( array(), $this->mailed() );
	}

	public function test_the_fallback_is_hooked_at_the_end_of_every_request(): void {
		( new Notifier() )->register();
		$this->assertNotFalse( has_action( 'shutdown', array( Notifier::class, 'on_shutdown' ) ) );

		$this->overdue_mail_in_admin();
		wp_clear_scheduled_hook( Notifier::HOOK );
		wp_schedule_single_event( time() - Notifier::CATCH_UP_AFTER - 1, Notifier::HOOK ); // nobody ran WP-Cron for a while
		Notifier::on_shutdown();
		$this->leave_admin();

		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent );
	}

	public function test_a_run_never_starts_while_another_one_is_sending(): void {
		$this->only( $this->user( 'administrator' ) );
		$this->queue_update( $this->page(), 'Because.' );

		$token = Lock::acquire( Notifier::LOCK );
		$this->assertNotNull( $token );
		$this->assertSame( 0, $this->deliver(), 'the cron and the fallback never send the same mail twice' );
		$this->assertSame( array(), $this->mailed() );
		$this->assertNotFalse( wp_next_scheduled( Notifier::HOOK ), 'the waiting mail keeps an event' );

		// WP-Cron removes a single event before running it: a run that finds the lock taken must leave one behind,
		// or the queue would wait forever if the holder dies.
		wp_clear_scheduled_hook( Notifier::HOOK );
		$this->assertSame( 0, $this->deliver() );
		$next = wp_next_scheduled( Notifier::HOOK );
		$this->assertNotFalse( $next, 'a run that finds the lock taken schedules a retry' );
		$this->assertGreaterThan( time(), $next, 'later, not in a loop' );

		Lock::release( Notifier::LOCK, $token );
		$this->assertSame( 1, $this->deliver() );
		$this->assertNull( get_option( Lock::OPTION_PREFIX . Notifier::LOCK, null ), 'the run released its lock' );
	}

	public function test_a_run_started_while_another_is_sending_sends_nothing(): void {
		$this->only( $this->user( 'administrator' ) );
		$this->queue_update( $this->page(), 'Because.' );
		wp_clear_scheduled_hook( Notifier::HOOK ); // WP-Cron removed it
		$seen = array();
		add_filter(
			'pre_wp_mail',
			function ( $r ) use ( &$seen ) {
				if ( ! $seen ) {
					$seen = array(
						'event'  => wp_next_scheduled( Notifier::HOOK ),
						'nested' => ( new Notifier() )->process(),
					);
				}
				return $r;
			}
		);
		$this->assertSame( 1, $this->deliver() );
		$this->assertNotFalse( $seen['event'], 'a kill mid-send leaves an event' );
		$this->assertSame( 0, $seen['nested'] );
		$this->assertCount( 1, tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertNull( get_option( Lock::OPTION_PREFIX . Notifier::LOCK, null ) );
	}

	public function test_a_lock_left_by_a_dead_run_is_taken_over_after_its_ttl(): void {
		$this->only( $this->user( 'administrator' ) );
		$this->queue_update( $this->page(), 'Because.' );
		add_option( Lock::OPTION_PREFIX . Notifier::LOCK, 'dead|' . ( time() - 1 ), '', false );
		$this->assertSame( 1, $this->deliver() );
		$this->assertNull( get_option( Lock::OPTION_PREFIX . Notifier::LOCK, null ) );
	}

	public function test_a_lock_loser_keeps_an_overdue_event_for_the_fallback(): void {
		$this->only( $this->user( 'administrator' ) );
		$this->queue_update( $this->page(), 'Because.' );
		$token = Lock::acquire( Notifier::LOCK );
		wp_clear_scheduled_hook( Notifier::HOOK );
		$overdue = time() - Notifier::CATCH_UP_AFTER - 100;
		wp_schedule_single_event( $overdue, Notifier::HOOK );
		$this->assertSame( 0, $this->deliver() );
		$this->assertSame( $overdue, wp_next_scheduled( Notifier::HOOK ) );
		Lock::release( Notifier::LOCK, $token );
	}

	public function test_the_fallback_never_runs_inside_a_cron_request(): void {
		$this->overdue_mail_in_admin();
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( 0, ( new Notifier() )->catch_up( (int) wp_next_scheduled( Notifier::HOOK ) + Notifier::CATCH_UP_AFTER + 1 ) );
		remove_all_filters( 'wp_doing_cron' );
		$this->leave_admin();
		$this->assertSame( array(), $this->mailed() );
	}

	public function test_a_throwing_per_run_filter_still_leaves_an_event_for_the_queue(): void {
		$this->only( $this->user( 'administrator' ) );
		$this->queue_update( $this->page(), 'Because.' );
		wp_clear_scheduled_hook( Notifier::HOOK ); // WP-Cron removed it
		add_filter(
			Notifier::PER_RUN_FILTER,
			static function () {
				throw new \RuntimeException( 'broken filter' );
			}
		);
		try {
			$this->deliver();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		remove_all_filters( Notifier::PER_RUN_FILTER );
		$this->assertNotFalse( wp_next_scheduled( Notifier::HOOK ), 'the queue is not stranded' );
		$this->assertNull( get_option( Lock::OPTION_PREFIX . Notifier::LOCK, null ) );
	}
}
