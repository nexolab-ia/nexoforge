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

	/** A library layout (et_pb_layout) the current user can read; leaves an administrator as current user. */
	private function layout( string $status = 'publish' ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return (string) self::factory()->post->create( array( 'post_type' => 'et_pb_layout', 'post_status' => $status, 'post_title' => 'Component' ) );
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
				'globalModule'           => $this->layout(),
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
		$reference = array( 'name' => 'divi/global-layout', 'attrs' => array( 'globalModule' => $this->layout(), 'localAttrs' => array( 'content' => array( 'innerContent' => '<p>x</p>' ) ) ) );

		$errors = $this->validator()->validate( array( self::section( $reference ) ) );

		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'attrs.localAttrs.content.innerContent: innerContent must be an object', $errors[0] );
	}

	/** @group divi */
	public function test_component_references_fit_anywhere_a_module_could(): void {
		$component = array( 'name' => 'divi/global-layout', 'attrs' => array( 'globalModule' => $this->layout(), 'blockName' => 'divi/section' ) );
		$row       = array( 'name' => 'divi/global-layout', 'attrs' => array( 'globalModule' => $this->layout(), 'blockName' => 'divi/row' ) );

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

	/** @return array<string,mixed> */
	private function reference( string $block_name, array $children = array(), ?string $id = null ): array {
		return array(
			'name'     => 'divi/global-layout',
			'attrs'    => array( 'globalModule' => $id ?? $this->layout(), 'blockName' => $block_name ),
			'children' => $children,
		);
	}

	/** @group divi */
	public function test_a_reference_must_point_to_an_existing_library_layout(): void {
		$this->layout();
		$path = 'tree[0].children[0].children[0].children[0]';
		$msg  = 'globalModule must be the ID of an existing Divi Library layout you can read';

		$this->assertSame( array( "{$path}.attrs.globalModule: {$msg}" ), $this->validator()->validate( array( self::section( $this->reference( 'divi/text', array(), '99999999' ) ) ) ) );
		$this->assertSame( array( "{$path}.attrs.globalModule: {$msg}" ), $this->validator()->validate( array( self::section( $this->reference( 'divi/text', array(), 'abc' ) ) ) ) );
		$this->assertSame( array( "{$path}.attrs.globalModule: {$msg}" ), $this->validator()->validate( array( self::section( array( 'name' => 'divi/global-layout', 'attrs' => array( 'blockName' => 'divi/text' ) ) ) ) ) );
		// A post of another type is not a layout.
		$page = (string) self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( array( "{$path}.attrs.globalModule: {$msg}" ), $this->validator()->validate( array( self::section( $this->reference( 'divi/text', array(), $page ) ) ) ) );
	}

	/** @group divi */
	public function test_a_reference_to_a_layout_the_user_cannot_read_is_rejected(): void {
		$private = $this->layout( 'private' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$errors = $this->validator()->validate( array( self::section( $this->reference( 'divi/text', array(), $private ) ) ) );

		$this->assertSame( array( 'tree[0].children[0].children[0].children[0].attrs.globalModule: globalModule must be the ID of an existing Divi Library layout you can read' ), $errors );
	}

	/** @group divi */
	public function test_a_reference_holds_only_the_children_its_module_allows(): void {
		$ok = $this->reference( 'divi/accordion', array( array( 'name' => 'divi/accordion-item' ) ) );
		$this->assertSame( array(), $this->validator()->validate( array( self::section( $ok ) ) ) );

		$bad = $this->reference( 'divi/text', array( array( 'name' => 'divi/section' ) ) );
		$this->assertSame(
			array( 'tree[0].children[0].children[0].children[0].children[0]: divi/section cannot be inside divi/text (divi/text takes no child modules)' ),
			$this->validator()->validate( array( self::section( $bad ) ) )
		);

		$mismatch = $this->reference( 'divi/accordion', array( self::text() ) );
		$errors   = $this->validator()->validate( array( self::section( $mismatch ) ) );
		$this->assertCount( 1, $errors );
		$this->assertStringStartsWith( 'tree[0].children[0].children[0].children[0].children[0]: divi/text cannot be inside divi/accordion', $errors[0] );
	}

	/** @group divi */
	public function test_a_reference_with_children_must_name_a_known_module(): void {
		$reference = $this->reference( 'divi/nope', array( array( 'name' => 'divi/text' ) ) );

		$errors = $this->validator()->validate( array( self::section( $reference ) ) );

		$this->assertSame( array( 'tree[0].children[0].children[0].children[0]: a divi/global-layout with children needs attrs.blockName naming the Divi module it stands for' ), $errors );
	}

	/** @group divi */
	public function test_a_reference_cannot_sit_inside_a_module_that_takes_no_children(): void {
		$text = array( 'name' => 'divi/text', 'children' => array( $this->reference( 'divi/text' ) ) );

		$errors = $this->validator()->validate( array( self::section( $text ) ) );

		$this->assertCount( 1, $errors );
		$this->assertStringStartsWith( 'tree[0].children[0].children[0].children[0].children[0]: divi/text cannot be inside divi/text', $errors[0] );
	}

	/** @group divi */
	public function test_null_is_rejected_in_local_attrs_of_other_modules(): void {
		$text = array( 'name' => 'divi/text', 'attrs' => array( 'localAttrs' => array( 'module' => array( 'value' => null ) ) ) );

		$this->assertSame(
			array( 'tree[0].children[0].children[0].children[0].attrs.localAttrs.module.value: null is not allowed (omit the key)' ),
			$this->validator()->validate( array( self::section( $text ) ) )
		);
	}

	/** @group divi */
	public function test_null_is_rejected_in_local_attr_override_paths_of_a_reference(): void {
		$reference                           = $this->reference( 'divi/text' );
		$reference['attrs']['localAttrOverridePaths'] = array( null );

		$this->assertSame(
			array( 'tree[0].children[0].children[0].children[0].attrs.localAttrOverridePaths.0: null is not allowed (omit the key)' ),
			$this->validator()->validate( array( self::section( $reference ) ) )
		);
	}

	// ---------------------------------------------------------------- S14.1

	/** @group divi */
	public function test_an_integer_global_module_is_matched_against_stored_string_ids(): void {
		$path      = 'tree[0].children[0].children[0].children[0].attrs.globalModule';
		$msg       = 'globalModule must be the ID of an existing Divi Library layout you can read';
		$reference = static fn( $id ) => array( 'name' => 'divi/global-layout', 'attrs' => array( 'globalModule' => $id, 'blockName' => 'divi/text' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// Stored (as strings, the way get-content returns them): accepted even when no such layout exists.
		$this->assertSame( array(), $this->validator()->validate( array( self::section( $reference( 99999999 ) ) ), array( '99999999' ) ) );
		// Not stored: an integer is checked like its string form.
		$this->assertSame( array( "{$path}: {$msg}" ), $this->validator()->validate( array( self::section( $reference( 99999999 ) ) ), array( '5' ) ) );
		$this->assertSame( array( "{$path}: {$msg}" ), $this->validator()->validate( array( self::section( $reference( 99999999 ) ) ) ) );
		// Not stored but a readable layout: accepted.
		$layout = (int) $this->layout();
		$this->assertSame( array(), $this->validator()->validate( array( self::section( $reference( $layout ) ) ) ) );
		// Not stored and unreadable by the current user: refused.
		$private = (int) $this->layout( 'private' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array( "{$path}: {$msg}" ), $this->validator()->validate( array( self::section( $reference( $private ) ) ) ) );
		$this->assertSame( array(), $this->validator()->validate( array( self::section( $reference( $private ) ) ), array( (string) $private ) ) );
		// Other non-string ids are never accepted by a stored list.
		$this->assertSame( array( "{$path}: {$msg}" ), $this->validator()->validate( array( self::section( $reference( 1.5 ) ) ), array( '1.5', '1' ) ) );
	}

	/** @group divi */
	public function test_stored_layout_references_include_integer_ids_as_strings(): void {
		$content = '<!-- wp:divi/placeholder --><!-- wp:divi/global-layout {"globalModule":7,"blockName":"divi/text"} /--><!-- wp:divi/global-layout {"globalModule":"8","blockName":"divi/text"} /--><!-- /wp:divi/placeholder -->';

		$this->assertSame( array( '7', '8' ), TreeSerializer::layout_references( $content ) );
	}

	// ---------------------------------------------------------------- S14.2

	/** @return array<string,mixed> */
	private static function slot( array $attrs = array(), array $children = array() ): array {
		return array( 'name' => 'divi/global-slot', 'attrs' => array_merge( array( 'slotId' => 'slot-1' ), $attrs ), 'children' => $children );
	}

	/** @group divi */
	public function test_a_slot_stands_where_a_group_does_and_holds_modules(): void {
		$slot = self::slot( array(), array( self::text() ) );

		$this->assertSame( array(), $this->validator()->validate( array( self::section( $slot ) ) ) );
		$this->assertSame( array(), $this->validator()->validate( array( self::section( array( 'name' => 'divi/group', 'children' => array( $slot ) ) ) ) ) );
	}

	/** @group divi */
	public function test_a_slot_takes_no_nulls(): void {
		$slot = self::slot( array( 'module' => array( 'meta' => array( 'adminLabel' => array( 'desktop' => array( 'value' => null ) ) ) ), 'localAttrs' => array( 'a' => null ) ) );

		$this->assertSame(
			array(
				'tree[0].children[0].children[0].children[0].attrs.module.meta.adminLabel.desktop.value: null is not allowed (omit the key)',
				'tree[0].children[0].children[0].children[0].attrs.localAttrs.a: null is not allowed (omit the key)',
			),
			$this->validator()->validate( array( self::section( $slot ) ) )
		);
	}

	/** @group divi */
	public function test_a_layout_reference_inside_a_slot_is_still_checked(): void {
		$reference = $this->reference( 'divi/text', array(), '99999999' );
		$tree      = array( self::section( self::slot( array(), array( $reference ) ) ) );
		$msg       = 'tree[0].children[0].children[0].children[0].children[0].attrs.globalModule: globalModule must be the ID of an existing Divi Library layout you can read';

		$this->assertSame( array( $msg ), $this->validator()->validate( $tree ) );
		$this->assertSame( array(), $this->validator()->validate( $tree, array( '99999999' ) ) );
	}

	/** @group divi */
	public function test_a_slot_cannot_sit_inside_a_module_that_takes_no_children(): void {
		$text = array( 'name' => 'divi/text', 'children' => array( self::slot() ) );

		$errors = $this->validator()->validate( array( self::section( $text ) ) );

		$this->assertCount( 1, $errors );
		$this->assertStringStartsWith( 'tree[0].children[0].children[0].children[0].children[0]: divi/global-slot cannot be inside divi/text', $errors[0] );
	}

	/**
	 * A section with $gradient at $path (default: desktop background value).
	 *
	 * @param array<string,mixed> $gradient
	 * @return array<int,array<string,mixed>>
	 */
	private static function gradient_tree( $gradient, string $where = 'background.desktop.value' ): array {
		$attrs = array( 'module' => array( 'decoration' => array() ) );
		$node  = &$attrs['module']['decoration'];
		foreach ( explode( '.', $where ) as $key ) {
			$node[ $key ] = array();
			$node         = &$node[ $key ];
		}
		$node['gradient'] = $gradient;
		unset( $node );
		$tree                  = array( self::section( self::text() ) );
		$tree[0]['attrs']      = $attrs;
		return $tree;
	}

	/** @return array<string,mixed> */
	private static function stops( array $stops ): array {
		return array( 'enabled' => 'on', 'type' => 'linear', 'stops' => $stops );
	}

	/**
	 * A colour copied with its CSS terminator ("#000;") breaks the whole gradient declaration in Divi (B18).
	 *
	 * @group divi
	 */
	public function test_a_stop_colour_with_css_punctuation_is_refused(): void {
		foreach ( array( '#000;', 'rgba(0,0,0,0.6);', 'red}', '<b>red</b>', 'red\\', '$variable({"type":"color","value":{"name":"a"}})$; x:$variable({})$' ) as $color ) {
			$errors = $this->validator()->validate( self::gradient_tree( self::stops( array( array( 'position' => '0', 'color' => $color ), array( 'position' => '100', 'color' => '#fff' ) ) ) ) );

			$this->assertSame( array( 'tree[0].attrs.module.decoration.background.desktop.value.gradient.stops.0.color: a stop colour cannot contain ; { } \\ < or >; send only the colour, e.g. "#000000" or "rgba(0,0,0,0.5)"' ), $errors, $color );
		}
	}

	/** @group divi */
	public function test_null_gradient_stops_report_one_error(): void {
		$errors = $this->validator()->validate( self::gradient_tree( array( 'enabled' => 'on', 'stops' => null ) ) );

		$this->assertSame( array( 'tree[0].attrs.module.decoration.background.desktop.value.gradient.stops: null is not allowed (omit the key)' ), $errors );
	}

	/** @group divi */
	public function test_valid_gradients_stay_accepted(): void {
		$two = array( array( 'position' => '0', 'color' => '#000' ), array( 'position' => 100, 'color' => 'rgba(0,0,0,0.5)' ), array( 'position' => '12.5', 'color' => '$variable({"type":"color","value":{"name":"gcid-primary-color","settings":{}}})$' ) );
		$cases = array(
			'stops omitted (Divi defaults)'  => self::gradient_tree( array( 'enabled' => 'on', 'type' => 'linear' ) ),
			'stops as a global variable'     => self::gradient_tree( array( 'enabled' => 'on', 'stops' => 'gvid-abc123' ) ),
			'tablet breakpoint, no stops'    => self::gradient_tree( array( 'type' => 'circular' ), 'background.tablet.value' ),
			'hover state, no stops'          => self::gradient_tree( array( 'enabled' => 'on' ), 'background.desktop.hover' ),
			'switched off with stale stops'  => self::gradient_tree( array( 'enabled' => 'off', 'stops' => array( array( 'position' => '0%', 'color' => '' ) ) ) ),
			'numeric positions and 3 stops'  => self::gradient_tree( self::stops( $two ) ),
			'a gradient key outside a background' => self::gradient_tree( array( 'enabled' => 'on', 'stops' => array( array( 'position' => '0%' ) ) ), 'other.desktop.value' ),
		);
		foreach ( $cases as $label => $tree ) {
			$this->assertSame( array(), $this->validator()->validate( $tree ), $label );
		}
	}

	/** @group divi */
	public function test_other_breakpoints_and_states_are_checked_like_desktop(): void {
		$bad = self::stops( array( array( 'position' => '0%', 'color' => '#000' ), array( 'position' => '100', 'color' => '#fff' ) ) );

		$this->assertSame(
			array( 'tree[0].attrs.module.decoration.background.phone.hover.gradient.stops.0.position: "0%" is not a valid stop position; use a plain number without a unit, e.g. "0" or "100" (the unit comes from gradient.length)' ),
			$this->validator()->validate( self::gradient_tree( $bad, 'background.phone.hover' ) )
		);
	}

	/**
	 * The error texts quoted in pitfalls.md (the table row about gradients) are what the validator returns: the AI
	 * recognises the error from the skill, so the two must not drift apart.
	 *
	 * @group divi
	 */
	public function test_the_gradient_errors_quoted_in_the_skill_are_the_ones_returned(): void {
		$skill = dirname( __DIR__, 3 ) . '/skill/pitfalls.md';
		$row   = '';
		foreach ( (array) file( $skill ) as $line ) {
			if ( str_contains( $line, 'is not a valid stop position' ) ) {
				$row = $line;
			}
		}
		$this->assertNotSame( '', $row, 'pitfalls.md no longer has the gradient error row' );
		$error_cell = explode( ' | ', $row )[0];
		preg_match_all( '/`([^`]+)`/', $error_cell, $quoted );
		$this->assertCount( 4, $quoted[1], 'the gradient row should quote four errors' );

		$bad    = array( array( 'position' => '0%', 'color' => '#000;' ), array( 'position' => '100', 'color' => '' ) );
		$one    = array( 'enabled' => 'on', 'stops' => array( array( 'position' => '0', 'color' => '#000' ) ) );
		$errors = array_merge( $this->validator()->validate( self::gradient_tree( self::stops( $bad ) ) ), $this->validator()->validate( self::gradient_tree( $one ) ) );
		$all    = implode( "\n", $errors );

		foreach ( $quoted[1] as $snippet ) {
			// "….a.b: message…" quotes the tail of a path and the start of a message; every piece between "…" must appear.
			foreach ( array_filter( array_map( 'trim', explode( '…', $snippet ) ) ) as $piece ) {
				$this->assertStringContainsString( $piece, $all, "pitfalls.md quotes a gradient error the validator does not return: {$piece}" );
			}
		}
	}
}
