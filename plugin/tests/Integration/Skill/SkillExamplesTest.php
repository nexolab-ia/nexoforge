<?php

namespace NexoForge\Tests\Integration\Skill;

use NexoForge\Audit\Engine;
use NexoForge\Content\TreeSerializer;
use NexoForge\Content\TreeValidator;
use NexoForge\Divi\Gateway;
use WP_UnitTestCase;

/**
 * Quality gate: every ```json tree block in plugin/skill/*.md must be valid for the tree
 * validator, survive the HTML sanitizer unchanged, and render through do_blocks() into the
 * expected et_pb_* markup. The skill never teaches the AI something NexoForge would reject.
 */
final class SkillExamplesTest extends WP_UnitTestCase {

	/** Divi renders some modules with the class of their Divi 4 name. */
	private const CLASS_NAMES = array(
		'divi/accordion-item'   => 'et_pb_toggle',
		'divi/pricing-tables'   => 'et_pb_pricing',
		'divi/pricing-table'    => 'et_pb_pricing_table',
	);

	/** @return array<string,array{0:string,1:string}> */
	public static function examples(): array {
		$examples = array();
		foreach ( glob( dirname( __DIR__, 3 ) . '/skill/*.md' ) as $file ) {
			preg_match_all( '/^```json tree\n(.*?)\n```$/ms', (string) file_get_contents( $file ), $m, PREG_OFFSET_CAPTURE );
			foreach ( $m[1] as $i => $match ) {
				$line                                                   = substr_count( substr( (string) file_get_contents( $file ), 0, $match[1] ), "\n" ) + 1;
				$examples[ basename( $file ) . ':' . $line ] = array( basename( $file ), $match[0] );
			}
		}
		return $examples;
	}

	public function test_the_skill_has_enough_tree_examples(): void {
		$files = array_unique( array_column( self::examples(), 0 ) );
		$this->assertGreaterThanOrEqual( 15, count( self::examples() ) );
		foreach ( array( 'patterns.md', 'modules.md', 'tree-format.md', 'design-system.md' ) as $file ) {
			$this->assertContains( $file, $files );
		}
	}

	/**
	 * @dataProvider examples
	 * @group divi
	 */
	public function test_example_is_valid_sanitizer_safe_and_renders( string $file, string $json ): void {
		$tree = json_decode( $json, true );
		$this->assertIsArray( $tree, "$file: invalid JSON: " . json_last_error_msg() );

		$gateway   = new Gateway();
		$validator = TreeValidator::from_gateway( $gateway );
		$this->assertNotWPError( $validator );
		$this->assertSame( array(), $validator->validate( $tree ), "$file: validator errors" );

		// The AI user has no unfiltered_html: nothing in the example may be stripped.
		$this->assertEquals( TreeSerializer::as_list( $tree ), TreeSerializer::sanitize( $tree, false ), "$file: sanitizer changes the example" );

		$markup = TreeSerializer::serialize( $tree, $gateway->version() );
		$this->assertLessThan( TreeValidator::MAX_BYTES, strlen( $markup ) );
		$html = do_blocks( $markup );

		$this->assertStringNotContainsString( '<!-- wp:divi', $html, "$file: not rendered by Divi" );
		$this->assertStringContainsString( 'class="et_pb_section_', $html );
		foreach ( $this->module_names( TreeSerializer::as_list( $tree ) ) as $name ) {
			$class = self::CLASS_NAMES[ $name ] ?? 'et_pb_' . str_replace( '-', '_', substr( $name, 5 ) );
			$this->assertStringContainsString( $class, $html, "$file: $name did not render $class" );
		}
	}

	/**
	 * The skill teaches good practice: no example may trip a layer 1 check the audit would flag (a lone "no H1"
	 * notice is fine, the examples are page fragments). Accordion and toggle titles are not audited headings, so the
	 * FAQ example's h5 titles are out of scope of this check.
	 *
	 * @dataProvider examples
	 */
	public function test_example_passes_the_layer_1_audit( string $file, string $json ): void {
		$result = ( new Engine() )->audit( json_decode( $json, true ), null );

		$flagged = array();
		foreach ( $result['findings'] as $f ) {
			// The contact form's submit button never has a link; the engine exempts it, so no finding is expected here.
			if ( in_array( $f['check'], array( 'heading-skip', 'image-alt', 'link-text', 'button-url' ), true ) || ( 'heading-h1' === $f['check'] && 'warning' === $f['severity'] ) ) {
				$flagged[] = $f['check'] . ' at ' . $f['path'] . ': ' . $f['message'];
			}
		}
		$this->assertSame( array(), $flagged, "$file fails the layer 1 audit" );
	}

	/**
	 * @param array<mixed> $nodes
	 * @return list<string>
	 */
	private function module_names( array $nodes ): array {
		$names = array();
		foreach ( $nodes as $node ) {
			$names[] = $node['name'];
			$names   = array_merge( $names, $this->module_names( $node['children'] ?? array() ) );
		}
		return array_values( array_unique( $names ) );
	}
}
