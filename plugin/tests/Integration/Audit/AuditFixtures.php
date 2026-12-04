<?php

namespace NexoForge\Tests\Integration\Audit;

/**
 * Builds Divi 5 trees and their block markup by hand, so the audit tests run with or without Divi.
 */
trait AuditFixtures {

	/** Checks of the other layers: page SEO and performance (SeoTest and PerformanceTest cover them). A method: constants in traits need PHP 8.2, the plugin supports 8.1. @return list<string> */
	private static function not_layer1(): array {
		return array( 'seo-title', 'meta-description', 'slug', 'noindex', 'image-weight', 'page-size' );
	}

	/**
	 * A result as layer 1 alone would give it: without the page-SEO and performance findings, checks, `seo` and `performance` (the layer-1
	 * tests do not depend on the title, slug or SEO plugin of the page they create; SeoTest covers layer 2).
	 *
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private static function layer1( array $result ): array {
		$result['findings'] = array_values( array_filter( $result['findings'], static fn( $f ) => ! in_array( $f['check'], self::not_layer1(), true ) ) );
		$result['counts']   = array_fill_keys( array( 'error', 'warning', 'notice' ), 0 );
		foreach ( $result['findings'] as $f ) {
			++$result['counts'][ $f['severity'] ];
		}
		$result['checks'] = array_values( array_diff( $result['checks'], self::not_layer1() ) );
		unset( $result['seo'], $result['performance'] );
		return $result;
	}

	/** @return array<string,mixed> */
	private static function node( string $name, array $attrs = array(), array $children = array() ): array {
		return array( 'name' => 'divi/' . $name, 'attrs' => $attrs, 'children' => $children );
	}

	private static function value( string $group, $value ): array {
		return array( $group => array( 'innerContent' => array( 'desktop' => array( 'value' => $value ) ) ) );
	}

	private static function heading( string $text, ?string $level = 'h2' ): array {
		$attrs = self::value( 'title', $text );
		if ( null !== $level ) {
			$attrs['title']['decoration'] = array( 'font' => array( 'font' => array( 'desktop' => array( 'value' => array( 'headingLevel' => $level ) ) ) ) );
		}
		return self::node( 'heading', $attrs );
	}

	/**
	 * A Blurb or CTA with a title (optional explicit level) and a rich-text body. As Divi 5 stores them
	 * (blurb/conversion-outline.json): a Blurb title is an object {text, url?}, a CTA title a string.
	 */
	private static function titled( string $module, string $title, string $body = '', ?string $level = null, array $extra = array() ): array {
		$attrs = self::value( 'title', 'blurb' === $module ? array( 'text' => $title ) + $extra : $title );
		if ( null !== $level ) {
			$attrs['title']['decoration'] = array( 'font' => array( 'font' => array( 'desktop' => array( 'value' => array( 'headingLevel' => $level ) ) ) ) );
		}
		if ( '' !== $body ) {
			$attrs += self::value( 'content', $body );
		}
		return self::node( $module, $attrs );
	}

	/** A Blurb with a title and its image (imageIcon.innerContent.desktop.value: useIcon, src, alt). */
	private static function blurb_image( ?string $alt, ?string $use_icon = 'off' ): array {
		$value = array( 'src' => 'https://example.com/b.jpg' );
		if ( null !== $use_icon ) {
			$value['useIcon'] = $use_icon;
		}
		if ( null !== $alt ) {
			$value['alt'] = $alt;
		}
		$blurb = self::titled( 'blurb', 'With image', '', 'h2' );
		$blurb['attrs'] += self::value( 'imageIcon', $value );
		return $blurb;
	}

	private static function html( string $html ): array {
		return self::node( 'text', self::value( 'content', $html ) );
	}

	private static function image( ?string $alt, string $src = 'https://example.com/a.jpg' ): array {
		$value = array( 'src' => $src );
		if ( null !== $alt ) {
			$value['alt'] = $alt;
		}
		return self::node( 'image', self::value( 'image', $value ) );
	}

	private static function button( string $text, ?string $url = '/contact', string $label = '' ): array {
		$value = array( 'text' => $text );
		if ( null !== $url ) {
			$value['linkUrl'] = $url;
		}
		$attrs = self::value( 'button', $value );
		if ( '' !== $label ) {
			$attrs['module'] = array( 'meta' => array( 'adminLabel' => array( 'desktop' => array( 'value' => $label ) ) ) );
		}
		return self::node( 'button', $attrs );
	}

	/** Modules wrapped in section > row > column. */
	private static function tree( array ...$modules ): array {
		return array( self::node( 'section', array(), array( self::node( 'row', array(), array( self::node( 'column', array(), $modules ) ) ) ) ) );
	}

	/** Path of the n-th (1-based) module of the first column built by tree(). */
	private static function in_column( string $module ): string {
		return 'Section 1 › Row 1 › Column 1 › ' . $module;
	}

	/** Block markup of a tree, as Divi 5 stores it. */
	private static function markup( array $tree ): string {
		return '<!-- wp:divi/placeholder -->' . self::blocks( $tree ) . '<!-- /wp:divi/placeholder -->';
	}

	private static function blocks( array $tree ): string {
		$out = '';
		foreach ( $tree as $n ) {
			$name  = $n['name'];
			$attrs = array() === $n['attrs'] ? '' : ' ' . serialize_block_attributes( $n['attrs'] );
			$out  .= array() === $n['children']
				? "<!-- wp:{$name}{$attrs} /-->"
				: "<!-- wp:{$name}{$attrs} -->" . self::blocks( $n['children'] ) . "<!-- /wp:{$name} -->";
		}
		return $out;
	}
}
