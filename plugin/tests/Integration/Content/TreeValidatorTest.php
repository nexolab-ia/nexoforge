<?php

namespace NexoForge\Tests\Integration\Content;

use NexoForge\Content\TreeSerializer;
use NexoForge\Content\TreeValidator;
use NexoForge\Divi\Gateway;
use WP_UnitTestCase;

final class TreeValidatorTest extends WP_UnitTestCase {

	private function validator(): TreeValidator {
		$validator = TreeValidator::from_gateway( new Gateway() );
		$this->assertInstanceOf( TreeValidator::class, $validator );
		return $validator;
	}

	/** @return array<string,mixed> */
	private static function text( string $html = '<h1>Hi</h1>' ): array {
		return array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) );
	}

	/** @return array<string,mixed> */
	private static function section( array ...$modules ): array {
		return array(
			'name'     => 'divi/section',
			'children' => array( array( 'name' => 'divi/row', 'children' => array( array( 'name' => 'divi/column', 'children' => $modules ) ) ) ),
		);
	}

	/** @group divi */
	public function test_valid_hero_has_no_errors(): void {
		$tree = array( self::section( self::text(), array( 'name' => 'divi/button' ) ) );

		$this->assertSame( array(), $this->validator()->validate( $tree ) );
	}

	/** @group divi */
	public function test_parent_and_child_modules_and_inner_rows_are_valid(): void {
		$accordion = array( 'name' => 'divi/accordion', 'children' => array( array( 'name' => 'divi/accordion-item' ) ) );
		$inner     = array( 'name' => 'divi/row-inner', 'children' => array( array( 'name' => 'divi/column-inner', 'children' => array( self::text() ) ) ) );

		$this->assertSame( array(), $this->validator()->validate( array( self::section( $accordion, $inner ) ) ) );
	}

	/** @group divi */
	public function test_unknown_module_is_reported_with_its_path(): void {
		$tree                                   = array( self::section( self::text() ) );
		$tree[0]['children'][0]['children'][0]['children'][] = array( 'name' => 'divi/foo' );

		$this->assertSame(
			array( 'tree[0].children[0].children[0].children[1]: unknown module divi/foo' ),
			$this->validator()->validate( $tree )
		);
	}

	/** @group divi */
	public function test_bad_nesting_is_reported(): void {
		$tree = array(
			array( 'name' => 'divi/section', 'children' => array( self::text() ) ),
			array( 'name' => 'divi/text' ),
			self::section( array( 'name' => 'divi/accordion-item' ) ),
		);

		$errors = $this->validator()->validate( $tree );

		$this->assertCount( 3, $errors );
		$this->assertStringStartsWith( 'tree[0].children[0]: divi/text cannot be inside divi/section', $errors[0] );
		$this->assertStringStartsWith( 'tree[1]: divi/text cannot be at the top level', $errors[1] );
		$this->assertStringStartsWith( 'tree[2].children[0].children[0].children[0]: divi/accordion-item cannot be inside divi/column', $errors[2] );
	}

	/** @group divi */
	public function test_modules_without_children_reject_children(): void {
		$text             = self::text();
		$text['children'] = array( array( 'name' => 'divi/text' ) );

		$errors = $this->validator()->validate( array( self::section( $text ) ) );

		$this->assertSame( array( 'tree[0].children[0].children[0].children[0].children[0]: divi/text cannot be inside divi/text (divi/text takes no child modules)' ), $errors );
	}

	/** @group divi */
	public function test_attrs_must_be_an_object(): void {
		$bad = array( 'name' => 'divi/text', 'attrs' => array( 'a', 'b' ) );
		$str = array( 'name' => 'divi/button', 'attrs' => 'nope' );

		$errors = $this->validator()->validate( array( self::section( $bad, $str ) ) );

		$this->assertSame(
			array(
				'tree[0].children[0].children[0].children[0]: attrs must be an object',
				'tree[0].children[0].children[0].children[1]: attrs must be an object',
			),
			$errors
		);
	}

	/** @group divi */
	public function test_node_shape_is_checked(): void {
		$errors = $this->validator()->validate(
			array( 'oops', array( 'attrs' => array() ), array( 'name' => 'divi/section', 'attributes' => array(), 'children' => 'x' ) )
		);

		$this->assertSame(
			array(
				'tree[0]: node must be an object with name, attrs and children',
				'tree[1]: missing node name',
				'tree[2]: unexpected key "attributes" (allowed: name, attrs, children)',
				'tree[2]: children must be a list of nodes',
			),
			$errors
		);
	}

	/** @group divi */
	public function test_empty_tree_and_non_list_are_rejected(): void {
		$this->assertSame( array( 'tree: add at least one top-level divi/section' ), $this->validator()->validate( array() ) );
	}

	/** @group divi */
	public function test_too_many_nodes(): void {
		$modules = array_fill( 0, TreeValidator::MAX_NODES, array( 'name' => 'divi/divider' ) );

		$errors = $this->validator()->validate( array( self::section( ...$modules ) ) );

		$this->assertCount( 1, $errors );
		$this->assertStringStartsWith( 'tree: too many nodes (', $errors[0] );
		$this->assertStringContainsString( (string) TreeValidator::MAX_NODES, $errors[0] );
	}

	/** @group divi */
	public function test_too_deep(): void {
		$node = array( 'name' => 'divi/group' );
		for ( $i = 0; $i < TreeValidator::MAX_DEPTH + 2; $i++ ) {
			$node = array( 'name' => 'divi/group', 'children' => array( $node ) );
		}
		$errors = $this->validator()->validate( array( self::section( $node ) ) );

		$this->assertNotEmpty( array_filter( $errors, static fn( $e ) => str_contains( $e, 'nested too deeply' ) ) );
	}

	/** @group divi */
	public function test_javascript_urls_in_attrs_are_rejected(): void {
		$button = array( 'name' => 'divi/button', 'attrs' => array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'linkUrl' => ' JavaScript:alert(1)' ) ) ) ) ) );

		$errors = $this->validator()->validate( array( self::section( $button ) ) );

		$this->assertSame( array( 'tree[0].children[0].children[0].children[0].attrs.button.innerContent.desktop.value.linkUrl: unsafe URL scheme' ), $errors );
	}

	/** Same layout as the spike; WordPress escapes < and > in block attributes as \u003c / \u003e (same JSON value). */
	public function test_serialize_matches_the_spike_format(): void {
		$tree = array( self::section( self::text( '<h2>Hola</h2>' ) ) );

		$markup = TreeSerializer::serialize( $tree, '5.19.1' );

		$expected = "<!-- wp:divi/placeholder -->\n"
			. "<!-- wp:divi/section {\"builderVersion\":\"5.19.1\"} -->\n"
			. "<!-- wp:divi/row {\"builderVersion\":\"5.19.1\"} -->\n"
			. "<!-- wp:divi/column {\"builderVersion\":\"5.19.1\"} -->\n"
			. '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"\u003ch2\u003eHola\u003c/h2\u003e"}}},"builderVersion":"5.19.1"} /-->' . "\n"
			. "<!-- /wp:divi/column -->\n<!-- /wp:divi/row -->\n<!-- /wp:divi/section -->\n<!-- /wp:divi/placeholder -->";
		$this->assertSame( $expected, $markup );
	}

	public function test_round_trip_tree_markup_tree(): void {
		$tree = array(
			array(
				'name'     => 'divi/section',
				'attrs'    => array( 'module' => array( 'decoration' => array( 'background' => array( 'desktop' => array( 'value' => array( 'color' => '#112233' ) ) ) ) ) ),
				'children' => array(
					array(
						'name'     => 'divi/row',
						'attrs'    => array( 'module' => array( 'advanced' => array( 'columnStructure' => array( 'desktop' => array( 'value' => '1_2,1_2' ) ) ) ) ),
						'children' => array(
							array( 'name' => 'divi/column', 'children' => array( self::text( '<p>"Quoted" &amp; --dashes-- <b>é</b></p>' ) ) ),
							array( 'name' => 'divi/column', 'children' => array( array( 'name' => 'divi/button', 'attrs' => array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'text' => 'Go' ) ) ) ) ) ) ) ),
						),
					),
				),
			),
		);

		$markup = TreeSerializer::serialize( $tree, '5.19.1' );
		$back   = TreeSerializer::to_tree( $markup );

		$this->assertSame( wp_json_encode( TreeSerializer::normalize( $tree ) ), wp_json_encode( $back ) );
		$this->assertSame( $markup, TreeSerializer::serialize( $back, '5.19.1' ) );
	}

	public function test_to_tree_drops_wrapper_and_whitespace_blocks(): void {
		$markup = "\n<!-- wp:divi/placeholder -->\n\n<!-- wp:divi/section {\"builderVersion\":\"5.0\"} /-->\n\n<!-- /wp:divi/placeholder -->\n";

		$this->assertSame( '[{"name":"divi\/section","attrs":{},"children":[]}]', wp_json_encode( TreeSerializer::to_tree( $markup ) ) );
	}

	public function test_sanitize_strips_scripts_from_html_values_without_unfiltered_html(): void {
		$tree = TreeSerializer::sanitize( array( self::section( self::text( '<h2>Hola</h2><script>alert(1)</script>' ) ) ), false );

		$value = $tree[0]['children'][0]['children'][0]['children'][0]['attrs']['content']['innerContent']['desktop']['value'];
		$this->assertStringContainsString( '<h2>Hola</h2>', $value );
		$this->assertStringNotContainsString( '<script', $value );
	}

	/** @group divi */
	public function test_bare_inner_content_and_null_values_are_rejected_with_their_path(): void {
		$bare = array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => '<p>x</p>' ) ) );
		$null = array( 'name' => 'divi/button', 'attrs' => array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => null ) ) ) ) );

		$errors = $this->validator()->validate( array( self::section( $bare, $null ) ) );

		$this->assertSame(
			array(
				'tree[0].children[0].children[0].children[0].attrs.content.innerContent: innerContent must be an object keyed by breakpoint, e.g. {"desktop":{"value":…}}',
				'tree[0].children[0].children[0].children[1].attrs.button.innerContent.desktop.value: null is not allowed (omit the key)',
			),
			$errors
		);
	}

	/** @group divi */
	public function test_nulls_are_accepted_only_inside_a_component_snapshot(): void {
		$reference = array(
			'name'  => 'divi/global-layout',
			'attrs' => array(
				'globalModule'           => '12',
				'blockName'              => 'divi/text',
				'localAttrs'             => array( 'module' => array( 'meta' => array( 'adminLabel' => array( 'desktop' => array( 'value' => null ) ) ) ) ),
				'localAttrOverridePaths' => array(),
			),
		);
		$this->assertSame( array(), $this->validator()->validate( array( self::section( $reference ) ) ) );

		$reference['attrs']['module'] = array( 'meta' => array( 'value' => null ) );
		$this->assertSame(
			array( 'tree[0].children[0].children[0].children[0].attrs.module.meta.value: null is not allowed (omit the key)' ),
			$this->validator()->validate( array( self::section( $reference ) ) )
		);
	}

	/** @group divi */
	public function test_a_bare_inner_content_is_rejected_inside_a_snapshot_too(): void {
		$reference = array( 'name' => 'divi/global-layout', 'attrs' => array( 'localAttrs' => array( 'content' => array( 'innerContent' => '<p>x</p>' ) ) ) );

		$errors = $this->validator()->validate( array( self::section( $reference ) ) );

		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'attrs.localAttrs.content.innerContent: innerContent must be an object', $errors[0] );
	}

	/** @group divi */
	public function test_component_references_fit_anywhere_a_module_could(): void {
		$component = array( 'name' => 'divi/global-layout', 'attrs' => array( 'globalModule' => '3', 'blockName' => 'divi/section' ) );
		$row       = array( 'name' => 'divi/global-layout', 'attrs' => array( 'globalModule' => '4', 'blockName' => 'divi/row' ) );

		$tree = array( $component, array( 'name' => 'divi/section', 'children' => array( $row ) ), self::section( $component ) );

		$this->assertSame( array(), $this->validator()->validate( $tree ) );
	}

	/** @group divi */
	public function test_other_modules_still_cannot_sit_at_the_top_level(): void {
		$this->assertSame(
			array( 'tree[0]: divi/text cannot be at the top level (use divi/section)' ),
			$this->validator()->validate( array( self::text() ) )
		);
	}
}
