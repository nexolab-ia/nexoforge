<?php

namespace NexoForge\Tests\Integration\Skill;

use NexoForge\Content\ContentPipeline;
use NexoForge\Content\ContentWriter;
use WP_UnitTestCase;

/**
 * The skill's background, font and Blurb recipes (S6/B18) promise a result, not just a valid tree: this renders the
 * examples that carry them as one published page and checks the CSS and markup Divi prints for each.
 */
final class SkillBackgroundsTest extends WP_UnitTestCase {

	/** @return list<array<mixed>> The sections of the skill's json tree examples whose JSON contains $needle. */
	private static function examples_with( string $file, string $needle ): array {
		$text = (string) file_get_contents( dirname( __DIR__, 3 ) . '/skill/' . $file );
		preg_match_all( '/^```json tree\n(.*?)\n```$/ms', $text, $m );
		$sections = array();
		foreach ( $m[1] as $json ) {
			if ( str_contains( $json, $needle ) ) {
				$sections = array_merge( $sections, json_decode( $json, true ) );
			}
		}
		return $sections;
	}

	/** Renders $tree as a published page; returns the page HTML plus everything Divi prints in the head and footer. */
	private function render( array $tree ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$prepared = ( new ContentPipeline() )->prepare( $tree );
		$this->assertNotWPError( $prepared );
		$result = ( new ContentWriter() )->apply( null, $prepared, array( 'type' => 'page', 'title' => 'Backgrounds', 'status' => 'publish' ) );
		$this->assertNotWPError( $result );

		$post = get_post( $result['id'] );
		// Post IDs repeat from one test run to the next and Divi keeps the CSS it printed for an ID in et-cache, linking it
		// instead of printing it again: drop this page's cached files so the CSS is printed inline.
		foreach ( (array) glob( \ET_Core_PageResource::get_cache_directory() . "/{$post->ID}/*" ) as $file ) {
			unlink( $file );
		}
		$this->go_to( get_permalink( $post ) );
		ob_start();
		$html = apply_filters( 'the_content', $post->post_content );
		do_action( 'wp_head' );
		do_action( 'wp_footer' );
		return $html . ob_get_clean();
	}

	/**
	 * One page with every recipe: Divi keeps per-request style registries and module counters across renders, so a
	 * second page rendered in the same process is not a reliable sample. Divi pins the post ID of the first page it
	 * renders in a function static (et_core_page_resource_get_the_ID) and prints the page's CSS under it, so a process
	 * that rendered another page before gets no CSS for this one: this test runs in a process of its own.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @group divi
	 */
	public function test_the_background_font_and_blurb_recipes_render_what_the_skill_promises(): void {
		$tree = array_merge(
			self::examples_with( 'tree-format.md', '"Colors on three levels"' ),
			self::examples_with( 'tree-format.md', '"Image background"' ),
			self::examples_with( 'tree-format.md', '"Gradient background"' ),
			self::examples_with( 'tree-format.md', '"Readable text over a photo"' ),
			self::examples_with( 'tree-format.md', '"Video background"' ),
			self::examples_with( 'design-system.md', '"Playfair Display"' ),
			self::examples_with( 'modules.md', '"Plain card"' )
		);
		$this->assertCount( 7, $tree, 'a recipe was renamed or removed in the skill' );

		// Module counters (et_pb_section_0, _1…) run on across tests: compare with the number replaced by N.
		$out = (string) preg_replace( '/(et_pb_(?:section|row|column|heading|text|blurb))_\d+/', '$1_N', $this->render( $tree ) );

		// Section, row and column colors.
		$this->assertMatchesRegularExpression( '/\.et_pb_section\.et_pb_section_N\{background-color:#f5f5f5!important\}/', $out );
		$this->assertStringContainsString( '.et_pb_row_N{background-color:#ffffff}', $out );
		$this->assertStringContainsString( '.et_pb_column_N{background-color:#e8eef7}', $out );
		// Image with size, position and repeat.
		$this->assertStringContainsString( ".et_pb_section_N{background-size:cover!important;background-position:center!important;background-repeat:no-repeat!important;background-image:url('https://example.com/wp-content/uploads/hero.jpg')!important}", $out );
		// Gradient alone, and a gradient drawn above an image (gradient first in background-image).
		$this->assertStringContainsString( '.et_pb_section_N{background-image:linear-gradient(180deg,#1a1a2e 0%,#16213e 100%)!important', $out );
		$this->assertStringContainsString( "background-image:linear-gradient(180deg,rgba(0,0,0,0.6) 0%,rgba(0,0,0,0.8) 100%),url('https://example.com/wp-content/uploads/hero.jpg')!important", $out );
		$this->assertStringNotContainsString( ',!important', $out );
		// Video: both sources, and the image kept as the still fallback.
		$this->assertStringContainsString( '<source type="video/mp4" data-src="https://example.com/wp-content/uploads/hero.mp4" /><source type="video/webm" data-src="https://example.com/wp-content/uploads/hero.webm" />', $out );
		$this->assertStringContainsString( "background-image:url('https://example.com/wp-content/uploads/hero-still.jpg')!important", $out );
		// Fonts by name: the family is set and Divi adds the Google Fonts stylesheet by itself.
		$this->assertMatchesRegularExpression( "/\\.et_pb_heading_N\\{font-family:'Playfair Display'[^}]*font-weight:700/", $out );
		$this->assertStringContainsString( ".et_pb_text_N>.et_pb_text_inner{font-family:'Lora'", $out );
		$this->assertMatchesRegularExpression( "#<link[^>]+href='https://fonts\.googleapis\.com/css2\?family=Playfair\+Display[^']*family=Lora#", $out );
		// Blurb with useIcon off: no icon or image block, and the body color is applied.
		$this->assertStringContainsString( '<h4 class="et_pb_module_header">Plain card</h4>', $out );
		$this->assertDoesNotMatchRegularExpression( '#et_pb_main_blurb_image|et-pb-icon#', (string) preg_replace( '#<style.*?</style>|<script.*?</script>#s', '', $out ) );
		$this->assertMatchesRegularExpression( '/\.et_pb_blurb_N[^{}]*\{[^}]*color:#444444/', $out );
	}
}
