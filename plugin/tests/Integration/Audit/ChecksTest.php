<?php

namespace NexoForge\Tests\Integration\Audit;

use NexoForge\Access\AiUser;
use WP_UnitTestCase;

/** S1.1: layer-1 checks, read from the content tree through the audit-content ability. */
final class ChecksTest extends WP_UnitTestCase {

	use AuditFixtures;

	private int $ai = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( AiUser::ACCESS_OPTION );
		$this->ai = ( new AiUser() )->create_ai_user();
		wp_set_current_user( $this->ai );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** @return array<string,mixed> The whole result, page-SEO findings included. */
	private function audit_all( array $tree ): array {
		$id     = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Audited', 'post_status' => 'publish', 'post_content' => wp_slash( self::markup( $tree ) ) ) );
		$result = wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'id' => $id ) );
		$this->assertNotWPError( $result );
		return $result;
	}

	/** @return array<string,mixed> The layer-1 view of the result. */
	private function audit( array $tree ): array {
		return self::layer1( $this->audit_all( $tree ) );
	}

	/** @return list<array<string,mixed>> */
	private static function of( array $result, string $check ): array {
		return array_values( array_filter( $result['findings'], static fn( $f ) => $f['check'] === $check ) );
	}

	/** @return list<array{0:string,1:string,2:string}> check, severity, path of every finding. */
	private static function brief( array $result ): array {
		return array_map( static fn( $f ) => array( $f['check'], $f['severity'], $f['path'] ), $result['findings'] );
	}

	public function test_the_result_shape_is_stable(): void {
		$result = $this->audit( self::tree( self::heading( 'Title', 'h1' ), self::image( null ) ) );

		$this->assertSame( array( 'target', 'counts', 'findings', 'checks', 'truncated' ), array_keys( $result ) );
		$this->assertSame( array( 'target', 'counts', 'findings', 'checks', 'truncated', 'seo', 'performance' ), array_keys( $this->audit_all( self::tree( self::heading( 'Title', 'h1' ) ) ) ) );
		$this->assertSame( 'page', $result['target']['type'] );
		$this->assertSame( 'Audited', $result['target']['title'] );
		$this->assertSame( array( 'error' => 1, 'warning' => 0, 'notice' => 0 ), $result['counts'] );
		$this->assertSame( array( 'heading-h1', 'heading-skip', 'image-alt', 'link-text', 'button-url', 'long-text' ), $result['checks'] );
		$this->assertFalse( $result['truncated'] );
		$finding = $result['findings'][0];
		$this->assertSame( array( 'check', 'severity', 'path', 'module', 'message', 'fix' ), array_keys( $finding ) );
		$this->assertSame( array( 'name' => 'divi/image', 'label' => '' ), $finding['module'] );
	}

	public function test_a_clean_page_has_no_findings(): void {
		$result = $this->audit( self::tree( self::heading( 'Title', 'h1' ), self::html( '<h2>Sub</h2><p>Text <a href="/a">Pricing</a></p>' ), self::image( 'A cat' ), self::button( 'Buy now' ) ) );

		$this->assertSame( array(), $result['findings'] );
		$this->assertSame( array( 'error' => 0, 'warning' => 0, 'notice' => 0 ), $result['counts'] );
	}

	public function test_two_h1_is_a_warning_on_the_second_one(): void {
		$result = $this->audit( self::tree( self::heading( 'One', 'h1' ), self::heading( 'Two', 'h1' ) ) );

		$this->assertSame( array( array( 'heading-h1', 'warning', self::in_column( 'Heading 2 “Two”' ) ) ), self::brief( $result ) );
	}

	public function test_an_h1_inside_rich_text_counts_with_the_heading_modules(): void {
		$result = $this->audit( self::tree( self::heading( 'One', 'h1' ), self::html( '<h1>Another</h1>' ) ) );

		$this->assertSame( array( array( 'heading-h1', 'warning', self::in_column( 'Text 1 “Another”' ) ) ), self::brief( $result ) );
	}

	public function test_no_h1_is_only_a_notice_that_the_theme_title_may_be_the_h1(): void {
		$result = $this->audit( self::tree( self::heading( 'Sub', 'h2' ) ) );

		$this->assertSame( array( array( 'heading-h1', 'notice', '' ) ), self::brief( $result ) );
		$text = $result['findings'][0]['message'] . ' ' . $result['findings'][0]['fix'];
		$this->assertStringContainsString( "theme's page title may already be the H1", $text );
		$this->assertSame( array( 'error' => 0, 'warning' => 0, 'notice' => 1 ), $result['counts'] );
	}

	public function test_a_heading_module_without_a_level_counts_as_h1_like_divi_renders_it(): void {
		$result = $this->audit( self::tree( self::heading( 'First', null ), self::heading( 'Second', null ) ) );

		$this->assertSame( array( array( 'heading-h1', 'warning', self::in_column( 'Heading 2 “Second”' ) ) ), self::brief( $result ) );
		$this->assertSame( array(), self::brief( $this->audit( self::tree( self::heading( 'Only', null ) ) ) ), 'a single default h1 is the one H1' );
	}

	public function test_an_explicit_level_overrides_the_default(): void {
		$result = $this->audit( self::tree( self::heading( 'First', null ), self::heading( 'Second', 'h2' ), self::heading( 'Third', 'h2' ) ) );

		$this->assertSame( array(), self::brief( $result ) );
	}

	public function test_a_blurb_without_a_level_counts_as_h4(): void {
		$skip = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( 'Sub', 'h2' ), self::titled( 'blurb', 'Fast' ) ) );
		$this->assertSame( array( array( 'heading-skip', 'warning', self::in_column( 'Blurb 1 “Fast”' ) ) ), self::brief( $skip ) );
		$this->assertStringContainsString( 'h2', $skip['findings'][0]['message'] );
		$this->assertStringContainsString( 'h4', $skip['findings'][0]['message'] );

		$ok = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( 'Sub', 'h2' ), self::titled( 'blurb', 'Fast', '', 'h3' ) ) );
		$this->assertSame( array(), self::brief( $ok ), 'explicit h3 follows h2' );
	}

	public function test_a_cta_title_defaults_to_h2_and_its_body_is_read(): void {
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::titled( 'cta', 'Ready?', '<p>Go <a href="/x">click here</a></p>' ), self::titled( 'cta', 'Jump', '', 'h4' ) ) );

		$this->assertSame(
			array(
				array( 'link-text', 'warning', self::in_column( 'Call to action 1 “Ready?”' ) ),
				array( 'heading-skip', 'warning', self::in_column( 'Call to action 2 “Jump”' ) ),
			),
			self::brief( $result )
		);
		$this->assertSame( 'divi/cta', $result['findings'][0]['module']['name'] );
	}

	public function test_a_blurb_body_is_read_like_a_text_module(): void {
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::titled( 'blurb', 'Fast', '<p><img src="/a.png"> <a href="/y">leer más</a></p><h5>Inside</h5>', 'h2' ) ) );

		$this->assertSame( array( 'heading-skip', 'image-alt', 'link-text' ), array_column( $result['findings'], 'check' ) );
		$this->assertSame( 'divi/blurb', $result['findings'][1]['module']['name'] );
	}

	public function test_an_empty_title_is_not_a_heading(): void {
		$this->assertSame( array(), self::brief( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( '  ', null ), self::titled( 'blurb', '', 'x', null ) ) ) ) );
	}

	public function test_a_skipped_heading_level_is_a_warning_at_the_deeper_heading(): void {
		$result = $this->audit( self::tree( self::heading( 'Title', 'h1' ), self::heading( 'A', 'h2' ), self::heading( 'Deep', 'h4' ), self::heading( 'Back', 'h2' ), self::heading( 'Next', 'h3' ) ) );

		$this->assertSame( array( array( 'heading-skip', 'warning', self::in_column( 'Heading 3 “Deep”' ) ) ), self::brief( $result ) );
		$this->assertStringContainsString( 'h2', $result['findings'][0]['message'] );
		$this->assertStringContainsString( 'h4', $result['findings'][0]['message'] );
	}

	public function test_heading_levels_are_followed_across_modules_and_rich_text(): void {
		$result = $this->audit( self::tree( self::heading( 'Title', 'h1' ), self::html( '<h2>A</h2><h4>Jump</h4>' ), self::heading( 'Last', 'h6' ) ) );

		$this->assertSame(
			array(
				array( 'heading-skip', 'warning', self::in_column( 'Text 1 “AJump”' ) ),
				array( 'heading-skip', 'warning', self::in_column( 'Heading 2 “Last”' ) ),
			),
			self::brief( $result )
		);
	}

	public function test_going_deeper_by_one_level_or_back_up_is_fine(): void {
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( 'A', 'h2' ), self::heading( 'B', 'h3' ), self::heading( 'C', 'h4' ), self::heading( 'D', 'h2' ), self::heading( 'E', 'h3' ) ) );

		$this->assertSame( array(), self::of( $result, 'heading-skip' ) );
	}

	public function test_an_image_without_alt_is_an_error_and_the_fix_mentions_decorative_images(): void {
		foreach ( array( null, '', '   ' ) as $alt ) {
			$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::image( $alt ) ) );

			$this->assertSame( array( array( 'image-alt', 'error', self::in_column( 'Image 1' ) ) ), self::brief( $result ), (string) wp_json_encode( $alt ) );
			$this->assertStringContainsString( 'decorative', $result['findings'][0]['fix'] );
		}
	}

	public function test_an_image_with_alt_is_fine(): void {
		$this->assertSame( array(), self::of( $this->audit( self::tree( self::image( 'Team photo' ) ) ), 'image-alt' ) );
	}

	public function test_a_button_without_text_is_an_error(): void {
		foreach ( array( '', '   ' ) as $text ) {
			$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::button( $text, '/x', 'Hero button' ) ) );

			$this->assertSame( array( array( 'link-text', 'error', self::in_column( 'Button 1 “Hero button”' ) ) ), self::brief( $result ) );
			$this->assertSame( array( 'name' => 'divi/button', 'label' => 'Hero button' ), $result['findings'][0]['module'] );
		}
	}

	public function test_generic_link_text_is_normalised_before_comparing(): void {
		$generic = array( 'click aquí', 'Haz clic aquí', 'AQUÍ', 'aqui', 'Leer más', 'leer mas.', 'Más', 'ver más…', 'Click here', 'HERE!', ' Read   more ', 'more', 'Learn more', '¡Aquí!', 'Clic aquí', 'clic', 'CLICK', 'Saber más', 'Conoce más', 'Ver detalles', 'saber mas' );
		foreach ( $generic as $text ) {
			$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::button( $text ) ) );

			$this->assertSame( array( 'link-text' ), array_column( $result['findings'], 'check' ), $text );
			$this->assertSame( 'warning', $result['findings'][0]['severity'], $text );
			$this->assertStringStartsWith( self::in_column( 'Button 1' ), $result['findings'][0]['path'], $text );
		}
	}

	public function test_text_that_merely_contains_a_generic_word_is_fine(): void {
		foreach ( array( 'Read more about pricing', 'Learn more here today', 'Más información' ) as $text ) {
			$this->assertSame( array(), self::of( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::button( $text ) ) ), 'link-text' ), $text );
		}
	}

	public function test_a_button_with_text_but_no_url_is_a_warning(): void {
		foreach ( array( null, '', '  ' ) as $url ) {
			$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::button( 'Buy now', $url ) ) );

			$this->assertSame( array( array( 'button-url', 'warning', self::in_column( 'Button 1 “Buy now”' ) ) ), self::brief( $result ) );
		}
		$this->assertSame( array(), self::of( $this->audit( self::tree( self::button( 'Buy now', '#top' ) ) ), 'button-url' ) );
	}

	public function test_a_contact_form_submit_button_needs_no_url(): void {
		$form   = self::node( 'contact-form', self::value( 'button', array( 'text' => 'Send message' ) ) );
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), $form ) );

		$this->assertSame( array(), self::of( $result, 'button-url' ), 'a submit button sends the form; it has no link' );
		$empty = self::node( 'contact-form', self::value( 'button', array( 'text' => '' ) ) );
		$this->assertSame( array( 'link-text' ), array_column( self::of( $this->audit( self::tree( self::heading( 'T', 'h1' ), $empty ) ), 'link-text' ), 'check' ), 'its text is still checked' );
	}

	public function test_a_button_without_text_and_url_is_only_a_link_text_error(): void {
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::button( '', null ) ) );

		$this->assertSame( array( array( 'link-text', 'error', self::in_column( 'Button 1' ) ) ), self::brief( $result ) );
	}

	public function test_long_text_without_subheadings_is_a_notice_above_the_threshold(): void {
		$words = static fn( int $n ) => '<p>' . implode( ' ', array_fill( 0, $n, 'word' ) ) . '</p>';

		$over = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( $words( 301 ) ) ) );
		$this->assertSame( 'long-text', $over['findings'][0]['check'] );
		$this->assertSame( 'notice', $over['findings'][0]['severity'] );
		$this->assertStringStartsWith( self::in_column( 'Text 1' ), $over['findings'][0]['path'] );
		$this->assertStringContainsString( '300', $over['findings'][0]['message'] );

		$this->assertSame( array(), self::of( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( $words( 300 ) ) ) ), 'long-text' ), 'exactly the threshold' );
		$this->assertSame( array(), self::of( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( '<h3>Part</h3>' . $words( 400 ) ) ) ), 'long-text' ), 'has an h3' );
		$this->assertCount( 1, self::of( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( '<h1>x</h1>' . $words( 400 ) ) ) ), 'long-text' ), 'an h1 does not break the text up' );
	}

	public function test_rich_text_images_without_alt_are_errors_at_the_module_path(): void {
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( '<p>See</p><img src="/a.jpg"><img src="/b.jpg" alt=""><img src="/c.jpg" alt="Fine">' ) ) );

		$this->assertSame( 2, count( self::of( $result, 'image-alt' ) ) );
		$this->assertSame( array( 'image-alt', 'error', self::in_column( 'Text 1 “See”' ) ), self::brief( $result )[0] );
		$this->assertSame( 'divi/text', $result['findings'][0]['module']['name'] );
	}

	public function test_rich_text_links_with_empty_or_generic_text(): void {
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( '<p>Go <a href="/a"></a> <a href="/b">&nbsp;</a> <a href="/c">Haz clic aquí</a> <a href="/d">Pricing</a> <a name="anchor"></a></p>' ) ) );

		$links = self::of( $result, 'link-text' );
		$this->assertSame( array( 'error', 'error', 'warning' ), array_column( $links, 'severity' ) );
	}

	public function test_a_link_around_an_image_takes_its_text_from_the_alt(): void {
		$ok  = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( '<a href="/a"><img src="/a.jpg" alt="Our shop"></a>' ) ) );
		$bad = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( '<a href="/a"><img src="/a.jpg"></a>' ) ) );

		$this->assertSame( array(), $ok['findings'] );
		$this->assertSame( array( 'image-alt', 'link-text' ), array_column( $bad['findings'], 'check' ) );
	}

	public function test_rich_text_survives_broken_html_and_utf8(): void {
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( '<h2>Título ñandú</h2><p>Sin cerrar <a href="/x">leer más</a><b>negrita<img src="/z.png">' ) ) );

		$this->assertSame( array( 'image-alt', 'link-text' ), array_column( $result['findings'], 'check' ) );
		$this->assertSame( array( 'error', 'warning' ), array_column( $result['findings'], 'severity' ) );
		$this->assertStringContainsString( 'Título ñandú', $result['findings'][0]['path'] );
	}

	public function test_rich_text_is_parsed_not_executed_and_nothing_is_fetched(): void {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'blocked', 'no requests' );
			}
		);
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::html( '<script>document.write(1)</script><!DOCTYPE html><?php echo 1; ?><img src="http://example.com/x.png"><iframe src="http://example.com/"></iframe><a href="javascript:alert(1)">x</a>' ) ) );
		remove_all_filters( 'pre_http_request' );

		$this->assertSame( 0, $requests );
		$this->assertSame( array( 'image-alt' ), array_column( $result['findings'], 'check' ) );
	}

	public function test_findings_come_in_tree_order_then_check_order(): void {
		$long   = '<p>' . implode( ' ', array_fill( 0, 305, 'word' ) ) . '</p>';
		$result = $this->audit( self::tree( self::html( $long . '<a href="/a">click here</a><img src="/a.png">' ), self::image( null ), self::button( '', null ) ) );

		$this->assertSame(
			array( 'heading-h1', 'image-alt', 'link-text', 'long-text', 'image-alt', 'link-text' ),
			array_column( $result['findings'], 'check' )
		);
		$this->assertSame( '', $result['findings'][0]['path'], 'the page-level notice comes first' );
		$this->assertSame( $result['findings'], $this->audit( self::tree( self::html( $long . '<a href="/a">click here</a><img src="/a.png">' ), self::image( null ), self::button( '', null ) ) )['findings'], 'deterministic' );
	}

	public function test_findings_are_capped_but_counts_are_complete(): void {
		$images = array_fill( 0, 105, null );
		$result = $this->audit_all( self::tree( self::heading( 'T', 'h1' ), ...array_map( static fn( $a ) => self::image( $a ), $images ) ) );

		$this->assertSame( \NexoForge\Audit\Engine::MAX_FINDINGS, count( $result['findings'] ) );
		$this->assertSame( 100, \NexoForge\Audit\Engine::MAX_FINDINGS );
		$this->assertTrue( $result['truncated'] );
		$this->assertSame( 105, $result['counts']['error'] );
		$this->assertSame( 2, $result['counts']['notice'], 'the page-level SEO findings count too (a short title and no meta description)' );
		$this->assertSame( array( 'seo-title', 'meta-description' ), array_column( array_slice( $result['findings'], 0, 2 ), 'check' ) );
		$this->assertSame( self::in_column( 'Image 1' ), $result['findings'][2]['path'] );
		$this->assertSame( self::in_column( 'Image 98' ), $result['findings'][99]['path'] );
	}

	public function test_a_page_without_divi_content_is_noted_and_not_audited(): void {
		$id     = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '<h1>One</h1><h1>Two</h1><img src="a.png">' ) );
		$result = wp_get_ability( 'nexoforge/audit-content' )->execute( array( 'id' => $id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( array(), $result['findings'] );
		$this->assertSame( array(), $result['checks'] );
		$this->assertStringContainsString( 'not Divi 5', $result['note'] );
	}

	public function test_an_empty_heading_in_rich_text_is_not_a_heading(): void {
		foreach ( array( '<h1></h1>', '<h1>   </h1>', '<h1>&nbsp;</h1>' ) as $empty ) {
			$only = $this->audit( self::tree( self::html( $empty . '<p>Body</p>' ) ) );
			$this->assertSame( array( array( 'heading-h1', 'notice', '' ) ), self::brief( $only ), $empty . ' does not hide the no-H1 notice' );

			$dup = $this->audit( self::tree( self::heading( 'Real', 'h1' ), self::html( $empty ) ) );
			$this->assertSame( array(), self::brief( $dup ), $empty . ' is no second H1' );

			$skip = $this->audit( self::tree( self::heading( 'Real', 'h1' ), self::html( '<h2>A</h2>' . str_replace( 'h1', 'h5', $empty ) . '<h3>B</h3>' ) ) );
			$this->assertSame( array(), self::of( $skip, 'heading-skip' ), $empty . ' does not break the outline' );
		}
		$words = '<p>' . implode( ' ', array_fill( 0, 305, 'word' ) ) . '</p>';
		$long  = $this->audit( self::tree( self::heading( 'Real', 'h1' ), self::html( '<h2></h2>' . $words ) ) );
		$this->assertSame( array( 'long-text' ), array_column( $long['findings'], 'check' ), 'an empty h2 is no sub-heading' );
	}

	public function test_audit_paths_equal_the_paths_of_the_proposal_summary(): void {
		$build = static fn( string $src, string $url, string $html ) => self::tree(
			self::image( null, $src ),
			self::image( null, $src . '2' ),
			self::button( '', $url, 'Hero button' ),
			self::node( 'text', self::value( 'content', $html ) + array( 'module' => array( 'meta' => array( 'adminLabel' => array( 'desktop' => array( 'value' => 'Intro' ) ) ) ) ) ),
			self::titled( 'blurb', 'Fast', $html, 'h2' )
		);
		$old = $build( 'https://example.com/a.jpg', '/x', '<p><img src="/a.png"></p>' );
		$new = $build( 'https://example.com/b.jpg', '/y', '<p><img src="/b.png"></p>' );

		$audited = array_values( array_unique( array_column( $this->audit( $old )['findings'], 'path' ) ) );
		$summary = array_values( array_unique( array_column( ( new \NexoForge\Proposals\Diff() )->compare( $old, $new )['entries'], 'path' ) ) );
		$audited = array_values( array_filter( $audited, static fn( $p ) => '' !== $p ) );

		$this->assertGreaterThanOrEqual( 5, count( $summary ) );
		sort( $audited );
		sort( $summary );
		$this->assertSame( $summary, $audited, 'Engine copies the path notation of Proposals\\Diff: both must give the same path for a module' );
	}

	public function test_a_blurb_title_object_counts_with_its_level(): void {
		$skip = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( 'Sub', 'h2' ), self::titled( 'blurb', 'Obj' ) ) );
		$this->assertSame( array( array( 'heading-skip', 'warning', self::in_column( 'Blurb 1 “Obj”' ) ) ), self::brief( $skip ) );

		$h1 = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::titled( 'blurb', 'Second', '', 'h1', array( 'url' => '/x' ) ) ) );
		$this->assertSame( array( array( 'heading-h1', 'warning', self::in_column( 'Blurb 1 “Second”' ) ) ), self::brief( $h1 ) );
	}

	public function test_a_blurb_string_title_is_not_a_heading(): void {
		$string = self::node( 'blurb', self::value( 'title', 'Not rendered by Divi' ) );
		$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( 'Sub', 'h2' ), $string ) );

		$this->assertSame( array(), self::brief( $result ) );
		$empty = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( 'Sub', 'h2' ), self::titled( 'blurb', '' ) ) );
		$this->assertSame( array(), self::brief( $empty ), 'an object title without text renders nothing' );
	}

	public function test_a_cta_title_stays_a_string(): void {
		$object = self::node( 'cta', self::value( 'title', array( 'text' => 'Object' ) ) );

		$this->assertSame( array(), self::brief( $this->audit( self::tree( self::heading( 'T', 'h1' ), $object ) ) ) );
		$this->assertSame( array(), self::brief( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::titled( 'cta', 'String' ) ) ) ) );
	}

	public function test_the_level_is_trimmed_and_case_insensitive_and_empty_means_the_default(): void {
		$upper = $this->audit( self::tree( self::heading( 'A', 'H1' ), self::heading( 'B', ' h1 ' ) ) );
		$this->assertSame( array( array( 'heading-h1', 'warning', self::in_column( 'Heading 2 “B”' ) ) ), self::brief( $upper ), 'H1 and " h1 " are h1' );

		foreach ( array( '', '   ' ) as $empty ) {
			$result = $this->audit( self::tree( self::heading( 'A', 'h1' ), self::heading( 'B', $empty ) ) );
			$this->assertSame( array( array( 'heading-h1', 'warning', self::in_column( 'Heading 2 “B”' ) ) ), self::brief( $result ), "'$empty' renders the Heading default h1" );
		}
		$blurb = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( 'S', 'h2' ), self::titled( 'blurb', 'Fast', '', '' ) ) );
		$this->assertSame( array( 'heading-skip' ), array_column( $blurb['findings'], 'check' ), 'an empty blurb level is the default h4' );
		$ok = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::heading( 'S', 'h2' ), self::titled( 'blurb', 'Fast', '', 'H3' ) ) );
		$this->assertSame( array(), self::brief( $ok ), 'H3 is h3' );
	}

	public function test_a_level_outside_h1_h6_is_not_a_heading(): void {
		// Divi renders <h7> or <p> with the module header class: not headings, so not part of the outline.
		foreach ( array( 'h7', 'p', 'h', 'h9', 'div' ) as $bad ) {
			$result = $this->audit( self::tree( self::heading( 'Top', 'h1' ), self::heading( 'Odd', $bad ), self::heading( 'Sub', 'h2' ), self::titled( 'blurb', 'B', '', $bad ) ) );
			$this->assertSame( array(), self::brief( $result ), "'$bad' is no heading: no second H1, no skip" );
		}
		$none = $this->audit( self::tree( self::heading( 'Odd', 'p' ) ) );
		$this->assertSame( array( array( 'heading-h1', 'notice', '' ) ), self::brief( $none ), 'a non-heading is not an H1' );
	}

	public function test_a_blurb_image_without_alt_is_an_error_at_the_blurb_path(): void {
		foreach ( array( null, '', '  ' ) as $alt ) {
			$result = $this->audit( self::tree( self::heading( 'T', 'h1' ), self::blurb_image( $alt ) ) );
			$this->assertSame( array( array( 'image-alt', 'error', self::in_column( 'Blurb 1 “With image”' ) ) ), self::brief( $result ), (string) wp_json_encode( $alt ) );
			$this->assertSame( 'divi/blurb', $result['findings'][0]['module']['name'] );
		}
		$this->assertSame( array(), self::brief( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::blurb_image( 'A shop' ) ) ) ) );
		$this->assertSame( array(), self::brief( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::blurb_image( null, 'on' ) ) ) ), 'an icon blurb shows no image' );
	}

	public function test_a_blurb_without_use_icon_follows_the_divi_default(): void {
		// Real Divi (or the documented fallback "off" without it): an unset mode is image mode.
		$this->assertSame( array( 'image-alt' ), array_column( $this->audit( self::tree( self::heading( 'T', 'h1' ), self::blurb_image( null, null ) ) )['findings'], 'check' ) );

		$engine = static function ( string $default ): \NexoForge\Audit\Engine {
			FakeModuleRegistry::$use_icon = $default;
			return new \NexoForge\Audit\Engine( new \NexoForge\Divi\Gateway( array( 'ModuleRegistration' => FakeModuleRegistry::class ) ) );
		};
		$cases = array(
			array( 'on', null, array() ),
			array( 'off', null, array( 'image-alt' ) ),
			array( 'on', 'off', array( 'image-alt' ) ),
			array( 'off', 'on', array() ),
		);
		foreach ( $cases as list( $default, $mode, $expected ) ) {
			$tree   = self::tree( self::heading( 'T', 'h1' ), self::blurb_image( null, $mode ) );
			$result = $engine( $default )->audit( $tree );
			$this->assertSame( $expected, array_column( $result['findings'], 'check' ), "Divi default $default, mode " . (string) $mode );
		}
	}
}

/** A stand-in for Divi's module registry whose Blurb default useIcon is set by the test. */
final class FakeModuleRegistry {

	public static string $use_icon = 'off';

	/** @return list<array<string,mixed>> */
	public static function get_all_core_modules_metadata(): array {
		return array( array( 'name' => 'divi/blurb' ), array( 'name' => 'divi/heading' ) );
	}

	/** @return array<string,mixed> */
	public static function get_default_attrs( string $name ): array {
		return 'divi/blurb' === $name ? array( 'imageIcon' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'useIcon' => self::$use_icon ) ) ) ) ) : array();
	}
}
