<?php

namespace NexoForge\Tests\Integration\Content;

use NexoForge\Content\TreeSerializer;
use WP_UnitTestCase;

final class TreeSerializerTest extends WP_UnitTestCase {

	private const VARIABLE = '$variable({"type":"color","value":{"name":"gcid-heading-color","settings":{}}})$';

	/**
	 * @param array<string,mixed> $attrs
	 * @return list<array<string,mixed>>
	 */
	private function heading( array $attrs ): array {
		return array( array( 'name' => 'divi/heading', 'attrs' => $attrs, 'children' => array() ) );
	}

	public function test_a_bare_global_color_id_under_a_color_key_becomes_the_variable_syntax(): void {
		$tree = $this->heading( array(
			'title'  => array( 'decoration' => array( 'font' => array( 'font' => array( 'desktop' => array( 'value' => array( 'color' => 'gcid-heading-color' ) ) ) ) ) ),
			'module' => array( 'decoration' => array( 'background' => array( 'desktop' => array( 'value' => array( 'backgroundColor' => ' gcid-primary-color ' ) ) ) ) ),
		) );

		$out = TreeSerializer::global_colors( $tree );

		$this->assertSame( self::VARIABLE, $out[0]['attrs']['title']['decoration']['font']['font']['desktop']['value']['color'] );
		$this->assertSame(
			'$variable({"type":"color","value":{"name":"gcid-primary-color","settings":{}}})$',
			$out[0]['attrs']['module']['decoration']['background']['desktop']['value']['backgroundColor']
		);
	}

	public function test_children_are_converted_too(): void {
		$tree = array( array(
			'name'     => 'divi/section',
			'attrs'    => array(),
			'children' => $this->heading( array( 'color' => 'gcid-heading-color' ) ),
		) );

		$this->assertSame( self::VARIABLE, TreeSerializer::global_colors( $tree )[0]['children'][0]['attrs']['color'] );
	}

	public function test_other_values_are_left_untouched(): void {
		$attrs = array(
			'color'      => self::VARIABLE,
			'textColor'  => '#ff0000',
			'linkColor'  => 'gcid-heading-color is my favourite',
			'title'      => 'gcid-heading-color',
			'innerColor' => 'GCID-UPPER',
			'colors'     => array( 'gcid-in-a-list' ),
		);

		$this->assertSame( $attrs, TreeSerializer::global_colors( $this->heading( $attrs ) )[0]['attrs'] );
	}

	public function test_serialized_markup_renders_the_css_variable(): void {
		$markup = TreeSerializer::serialize( TreeSerializer::global_colors( $this->heading( array( 'color' => 'gcid-heading-color' ) ) ), '5.19.1' );

		$this->assertStringContainsString( 'gcid-heading-color', $markup );
		$this->assertStringContainsString( '$variable(', $markup );
	}

	private const MIXED = "<!-- wp:divi/placeholder -->\n"
		. "<!-- wp:paragraph -->\n<p>Hola</p>\n<!-- /wp:paragraph -->\n"
		. "<!-- wp:divi/section {\"builderVersion\":\"5.19.1\"} -->\n"
		. "<!-- wp:group {\"className\":\"nota\"} -->\n<div class=\"wp-block-group nota\"><!-- wp:heading -->\n<h2>Titulo</h2>\n<!-- /wp:heading --></div>\n<!-- /wp:group -->\n"
		. "<!-- /wp:divi/section -->\n"
		. "<!-- /wp:divi/placeholder -->";

	public function test_non_divi_blocks_are_not_in_the_tree(): void {
		$tree = TreeSerializer::to_tree( self::MIXED );

		$this->assertSame( '[{"name":"divi\/section","attrs":{},"children":[]}]', wp_json_encode( $tree ) );
	}

	public function test_non_divi_blocks_are_reported_with_their_full_markup_and_names(): void {
		$stray = TreeSerializer::stray_html( self::MIXED );

		$this->assertStringContainsString( "<!-- wp:paragraph -->\n<p>Hola</p>\n<!-- /wp:paragraph -->", $stray );
		$this->assertStringContainsString( '<!-- wp:group {"className":"nota"} -->', $stray );
		$this->assertStringContainsString( '<!-- wp:heading -->', $stray );
		$this->assertStringContainsString( '<!-- /wp:group -->', $stray );
		$this->assertSame( array( 'core/paragraph', 'core/group' ), TreeSerializer::non_divi_blocks( self::MIXED ) );
	}

	public function test_pure_divi_content_has_no_non_divi_blocks(): void {
		$markup = TreeSerializer::serialize( array( array( 'name' => 'divi/section', 'children' => array() ) ), '5.19.1' );

		$this->assertSame( array(), TreeSerializer::non_divi_blocks( $markup ) );
		$this->assertSame( '', TreeSerializer::stray_html( $markup ) );
	}

	public function test_builder_version_is_dropped_when_current_and_kept_in_place_when_older(): void {
		$markup = "<!-- wp:divi/placeholder -->\n<!-- wp:divi/section {\"builderVersion\":\"4.27.0\",\"modulePreset\":[\"default\"]} -->\n"
			. "<!-- wp:divi/row {\"modulePreset\":[\"default\"],\"builderVersion\":\"5.19.1\"} /-->\n<!-- /wp:divi/section -->\n<!-- /wp:divi/placeholder -->";

		$tree = TreeSerializer::to_tree( $markup, '5.19.1' );

		$this->assertSame( '4.27.0', $tree[0]['attrs']['builderVersion'] );
		$this->assertSame( array( 'builderVersion', 'modulePreset' ), array_keys( $tree[0]['attrs'] ) );
		$this->assertArrayNotHasKey( 'builderVersion', (array) $tree[0]['children'][0]['attrs'] );
		$this->assertStringNotContainsString( 'builderVersion', wp_json_encode( TreeSerializer::to_tree( $markup ) ) );

		$back = TreeSerializer::serialize( $tree, '5.19.1', TreeSerializer::builder_versions( $markup ) );
		$this->assertStringContainsString( '<!-- wp:divi/section {"builderVersion":"4.27.0","modulePreset":["default"]} -->', $back );
		$this->assertStringContainsString( '<!-- wp:divi/row {"modulePreset":["default"],"builderVersion":"5.19.1"} /-->', $back );
	}

	public function test_new_nodes_are_stamped_with_the_current_version_and_references_are_not(): void {
		$markup = TreeSerializer::serialize(
			array(
				array( 'name' => 'divi/section', 'attrs' => array( 'builderVersion' => 'not a version <script>' ) ),
				array( 'name' => 'divi/global-layout', 'attrs' => array( 'globalModule' => '3' ) ),
			),
			'5.19.1'
		);

		$this->assertStringContainsString( '<!-- wp:divi/section {"builderVersion":"5.19.1"} /-->', $markup );
		$this->assertStringContainsString( '<!-- wp:divi/global-layout {"globalModule":"3"} /-->', $markup );
	}

	public function test_component_references_are_not_resolved_while_reading(): void {
		$markup = "<!-- wp:divi/placeholder -->\n<!-- wp:divi/global-layout {\"globalModule\":\"99999\",\"blockName\":\"divi/text\",\"localAttrs\":{\"a\":null},\"localAttrOverridePaths\":[]} /-->\n<!-- /wp:divi/placeholder -->";

		$tree = TreeSerializer::to_tree( $markup, '5.19.1' );

		$this->assertSame( 'divi/global-layout', $tree[0]['name'] );
		$this->assertNull( $tree[0]['attrs']['localAttrs']['a'] );
		$this->assertSame( $markup, TreeSerializer::serialize( $tree, '5.19.1' ) );
	}

	public function test_builder_versions_lists_the_versions_stored_in_the_content(): void {
		$markup = "<!-- wp:divi/placeholder -->\n<!-- wp:divi/section {\"builderVersion\":\"4.27.0\"} -->\n"
			. "<!-- wp:divi/row {\"builderVersion\":\"5.19.1\"} /-->\n<!-- /wp:divi/section -->\n<!-- /wp:divi/placeholder -->";

		$this->assertSame( array( '4.27.0', '5.19.1' ), TreeSerializer::builder_versions( $markup ) );
		$this->assertSame( array(), TreeSerializer::builder_versions( '' ) );
	}

	public function test_a_supplied_builder_version_is_ignored_unless_the_content_already_has_it(): void {
		$tree = array( array( 'name' => 'divi/section', 'attrs' => array( 'builderVersion' => '4.27.0' ) ) );

		$this->assertStringContainsString( '{"builderVersion":"5.19.1"}', TreeSerializer::serialize( $tree, '5.19.1' ) );
		$this->assertStringContainsString( '{"builderVersion":"5.19.1"}', TreeSerializer::serialize( $tree, '5.19.1', array( '4.26.0' ) ) );
		$this->assertStringContainsString( '{"builderVersion":"4.27.0"}', TreeSerializer::serialize( $tree, '5.19.1', array( '4.27.0' ) ) );
	}
}
