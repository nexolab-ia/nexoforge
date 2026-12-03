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
}
