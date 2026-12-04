<?php

namespace NexoForge\Audit;

use WP_Post;

/**
 * Read-only adapter over the SEO plugins' stored page data (Yoast SEO, Rank Math, SEOPress): the SEO
 * title, the meta description and the noindex flag of one post, from its post meta and from the
 * plugin's per-post-type defaults (a plain option each). Never writes, never makes a request.
 *
 * Why not the plugins' own "resolved" APIs: Yoast's YoastSEO()->meta->for_post() builds and SAVES the
 * post's indexable when it is missing (a write), Rank Math's Paper and SEOPress's titles functions
 * depend on the query of the current request, not on a post ID. The stored data is documented and
 * stable; only the template variables need a plugin: Yoast (%%title%%) through WPSEO_Replace_Vars and
 * Rank Math (%title%) through RankMath\Helper::replace_vars() when they exist; SEOPress has no per-post
 * resolver, so its variables (%%post_title%%) stay unresolved. An unresolved template is reported as such
 * and its length is not judged.
 *
 * Storage (verified against Yoast SEO 29.0, Rank Math 1.0.283 and SEOPress 10.4):
 * - Yoast: meta _yoast_wpseo_title, _yoast_wpseo_metadesc, _yoast_wpseo_meta-robots-noindex ("1" noindex,
 *   "2" index, "0"/unset the default); option wpseo_titles: title-{type}, metadesc-{type}, noindex-{type}.
 * - Rank Math: meta rank_math_title, rank_math_description, rank_math_robots (array with "noindex");
 *   option rank-math-options-titles: pt_{type}_title, pt_{type}_description, pt_{type}_custom_robots +
 *   pt_{type}_robots, robots_global. Its description also falls back to the post excerpt.
 * - SEOPress: meta _seopress_titles_title, _seopress_titles_desc, _seopress_robots_index ("yes" noindex);
 *   option seopress_titles_option_name: seopress_titles_single_titles[{type}][title|description|noindex].
 */
final class SeoSource {

	public const YOAST    = 'yoast';
	public const RANKMATH = 'rankmath';
	public const SEOPRESS = 'seopress';
	public const NONE     = 'none';

	/** @param bool $use_api Resolve template variables through the plugin's public resolver when it exists. */
	public function __construct( private bool $use_api = true ) {}

	/**
	 * The active SEO plugin, by the constant each defines. The filter lets a site (and the tests)
	 * name it; an unknown value counts as none.
	 */
	public static function plugin(): string {
		$found = defined( 'WPSEO_VERSION' ) ? self::YOAST : ( defined( 'RANK_MATH_VERSION' ) ? self::RANKMATH : ( defined( 'SEOPRESS_VERSION' ) ? self::SEOPRESS : self::NONE ) );
		/** Filters the SEO plugin the audit reads: yoast, rankmath, seopress or none. */
		$plugin = apply_filters( 'nexoforge_audit_seo_plugin', $found );
		return in_array( $plugin, array( self::YOAST, self::RANKMATH, self::SEOPRESS ), true ) ? $plugin : self::NONE;
	}

	/**
	 * @return array{plugin:string,title:array{text:string,source:string,resolved:bool},description:array{text:string,source:string,resolved:bool},noindex:string}
	 *         source: seo-meta, seo-default or excerpt ("" when nothing is set); noindex: post, default or "".
	 */
	public function read( WP_Post $post ): array {
		$plugin = self::plugin();
		$none   = array( 'text' => '', 'source' => '', 'resolved' => true );
		if ( self::NONE === $plugin ) {
			return array( 'plugin' => $plugin, 'title' => $none, 'description' => $none, 'noindex' => '' );
		}
		return array(
			'plugin'      => $plugin,
			'title'       => $this->field( $plugin, $post, 'title' ),
			'description' => $this->field( $plugin, $post, 'description' ),
			'noindex'     => $this->noindex( $plugin, $post ),
		);
	}

	/** @return array{text:string,source:string,resolved:bool} */
	private function field( string $plugin, WP_Post $post, string $field ): array {
		$meta_keys = array(
			self::YOAST    => array( 'title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc' ),
			self::RANKMATH => array( 'title' => 'rank_math_title', 'description' => 'rank_math_description' ),
			self::SEOPRESS => array( 'title' => '_seopress_titles_title', 'description' => '_seopress_titles_desc' ),
		);
		$candidates = array( array( 'seo-meta', self::string( get_post_meta( $post->ID, $meta_keys[ $plugin ][ $field ], true ) ) ) );
		if ( self::RANKMATH === $plugin && 'description' === $field ) {
			$candidates[] = array( 'excerpt', $post->post_excerpt ); // what Rank Math prints before its template
		}
		$candidates[] = array( 'seo-default', $this->default_for( $plugin, $post->post_type, $field ) );

		foreach ( $candidates as list( $source, $raw ) ) {
			if ( '' === Text::plain( $raw ) ) {
				continue;
			}
			list( $text, $resolved ) = 'excerpt' === $source ? array( Text::plain( $raw ), true ) : $this->resolve( $plugin, Text::plain( $raw ), $post );
			if ( '' !== $text ) {
				return array( 'text' => $text, 'source' => $source, 'resolved' => $resolved );
			}
		}
		return array( 'text' => '', 'source' => '', 'resolved' => true );
	}

	/** The plugin's template for this post type and field ("" when none is stored). */
	private function default_for( string $plugin, string $type, string $field ): string {
		switch ( $plugin ) {
			case self::YOAST:
				$options = (array) get_option( 'wpseo_titles', array() );
				return self::string( $options[ ( 'title' === $field ? 'title-' : 'metadesc-' ) . $type ] ?? '' );
			case self::RANKMATH:
				$options = (array) get_option( 'rank-math-options-titles', array() );
				return self::string( $options[ 'pt_' . $type . '_' . $field ] ?? '' );
		}
		$options = (array) get_option( 'seopress_titles_option_name', array() );
		return self::string( $options['seopress_titles_single_titles'][ $type ][ $field ] ?? '' );
	}

	/** "post" when the page itself says noindex, "default" when its type's default does, else "". */
	private function noindex( string $plugin, WP_Post $post ): string {
		$type = $post->post_type;
		switch ( $plugin ) {
			case self::YOAST:
				$value = self::string( get_post_meta( $post->ID, '_yoast_wpseo_meta-robots-noindex', true ) );
				if ( '1' === $value ) {
					return 'post';
				}
				$options = (array) get_option( 'wpseo_titles', array() );
				return '2' !== $value && self::truthy( $options[ 'noindex-' . $type ] ?? false ) ? 'default' : '';
			case self::RANKMATH:
				$robots  = array_filter( (array) get_post_meta( $post->ID, 'rank_math_robots', true ) );
				$options = (array) get_option( 'rank-math-options-titles', array() );
				if ( array() !== $robots ) {
					return in_array( 'noindex', $robots, true ) ? 'post' : '';
				}
				$default = self::truthy( $options[ 'pt_' . $type . '_custom_robots' ] ?? false ) ? ( $options[ 'pt_' . $type . '_robots' ] ?? array() ) : ( $options['robots_global'] ?? array() );
				return in_array( 'noindex', (array) $default, true ) ? 'default' : '';
		}
		if ( 'yes' === self::string( get_post_meta( $post->ID, '_seopress_robots_index', true ) ) ) {
			return 'post';
		}
		$options = (array) get_option( 'seopress_titles_option_name', array() );
		return self::truthy( $options['seopress_titles_single_titles'][ $type ]['noindex'] ?? false ) ? 'default' : '';
	}

	/** @return array{0:string,1:bool} The text with its variables replaced and whether none is left. */
	private function resolve( string $plugin, string $text, WP_Post $post ): array {
		$pattern = self::RANKMATH === $plugin ? '/%[a-z_]+(?:\([^%)]*\))?%/i' : '/%%[^%\s]+%%/';
		if ( ! preg_match( $pattern, $text ) ) {
			return array( $text, true );
		}
		if ( $this->use_api ) {
			try {
				$out = null;
				if ( self::YOAST === $plugin && class_exists( 'WPSEO_Replace_Vars' ) ) {
					$out = ( new \WPSEO_Replace_Vars() )->replace( $text, $post );
				} elseif ( self::RANKMATH === $plugin && is_callable( array( '\RankMath\Helper', 'replace_vars' ) ) ) {
					$out = \RankMath\Helper::replace_vars( $text, $post );
				}
				if ( is_string( $out ) && ! preg_match( $pattern, $out ) ) {
					return array( Text::plain( $out ), true );
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // an unresolvable template is reported as unresolved
			}
		}
		return array( $text, false );
	}

	/** @param mixed $value */
	private static function string( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/** @param mixed $value */
	private static function truthy( $value ): bool {
		return ! in_array( $value, array( false, null, '', '0', 0, 'off', 'no' ), true );
	}
}
