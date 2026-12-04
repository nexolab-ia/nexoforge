<?php

namespace NexoForge\Audit;

use WP_Post;

/**
 * Layer-2 audit of the page itself: SEO title, meta description, slug and noindex. collect() reads
 * the data (SeoSource for the SEO plugin's side), findings() judges it; both only read.
 *
 * A page that does not exist yet (a create proposal) has no stored SEO data, slug or visibility: only
 * the proposed title is audited. For an update proposal the page's own SEO data is read, the proposed
 * title replaces the page title (it feeds the SEO title when the page sets none, and resolves a
 * template such as %%title%%), and the page's own SEO title still wins when it has one.
 */
final class PageSeo {

	public const TITLE_MIN = 30;
	public const TITLE_MAX = 60;
	public const DESC_MIN  = 70;
	public const DESC_MAX  = 160;
	public const SLUG_MAX  = 75;

	private const NOTICE  = 'notice';
	private const WARNING = 'warning';
	private const ERROR   = 'error';

	/**
	 * @param WP_Post|null $post           The page, or null when it does not exist yet.
	 * @param string|null  $proposed_title The title a proposal sets, or null.
	 * @return array<string,mixed>
	 */
	public static function collect( ?WP_Post $post, ?string $proposed_title, ?SeoSource $source = null ): array {
		$plugin = SeoSource::plugin();
		if ( null === $post ) {
			return array(
				'create'      => true,
				'plugin'      => $plugin,
				'title'       => array( 'text' => Text::plain( (string) $proposed_title ), 'source' => 'proposal-title', 'resolved' => true ),
				'description' => null,
				'slug'        => null,
				'status'      => '',
				'noindex'     => '',
				'site_noindex' => false,
			);
		}
		$working = clone $post;
		if ( null !== $proposed_title ) {
			$working->post_title = $proposed_title;
		}
		$read  = ( $source ?? new SeoSource() )->read( $working );
		$title = $read['title'];
		if ( '' === $title['text'] ) {
			$title = array( 'text' => Text::plain( $working->post_title ), 'source' => null !== $proposed_title ? 'proposal-title' : 'post-title', 'resolved' => true );
		}
		return array(
			'create'       => false,
			'plugin'       => $read['plugin'],
			'title'        => $title,
			'description'  => $read['description'],
			'slug'         => (string) $post->post_name,
			'status'       => (string) $post->post_status,
			'noindex'      => $read['noindex'],
			'site_noindex' => '0' === (string) get_option( 'blog_public', '1' ),
		);
	}

	/**
	 * What was read, for the result.
	 *
	 * @param array<string,mixed> $page
	 * @return array{plugin:string,title_source:string,description_source:string}
	 */
	public static function summary( array $page ): array {
		$suffix = static fn( array $field ): string => $field['source'] . ( $field['resolved'] ? '' : '-unresolved' );
		$desc   = $page['description'];
		return array(
			'plugin'             => $page['plugin'],
			'title_source'       => $suffix( $page['title'] ),
			'description_source' => null === $desc ? 'not-read' : ( '' === $desc['text'] ? 'none' : $suffix( $desc ) ),
		);
	}

	/**
	 * @param array<string,mixed> $page
	 * @return list<array{check:string,severity:string,message:string,fix:string}>
	 */
	public static function findings( array $page ): array {
		$out = array();
		self::title( $page, $out );
		if ( null !== $page['description'] ) {
			self::description( $page, $out );
		}
		if ( null !== $page['slug'] ) {
			self::slug( $page, $out );
			self::noindex( $page, $out );
		}
		return $out;
	}

	/**
	 * The page checks that run for this page: a page that does not exist yet (a create proposal) only has its title judged.
	 *
	 * @param array<string,mixed> $page
	 * @return list<string>
	 */
	public static function checks( array $page ): array {
		$checks = array( 'seo-title' );
		if ( null !== $page['description'] ) {
			$checks[] = 'meta-description';
		}
		if ( null !== $page['slug'] ) {
			array_push( $checks, 'slug', 'noindex' );
		}
		return $checks;
	}

	/** @param list<array<string,string>> $out */
	private static function add( array &$out, string $check, string $severity, string $message, string $fix ): void {
		$out[] = array( 'check' => $check, 'severity' => $severity, 'message' => $message, 'fix' => $fix );
	}

	private static function plugin_name( string $plugin ): string {
		switch ( $plugin ) {
			case SeoSource::YOAST:
				return 'Yoast SEO';
			case SeoSource::RANKMATH:
				return 'Rank Math';
			case SeoSource::SEOPRESS:
				return 'SEOPress';
		}
		return '';
	}

	/** Where a value comes from, in words. */
	private static function source_label( string $plugin, string $source ): string {
		$name = self::plugin_name( $plugin );
		switch ( $source ) {
			case 'seo-meta':
				/* translators: %s: SEO plugin name. */
				return sprintf( __( '%s, set on this page', 'nexoforge' ), $name );
			case 'seo-default':
				/* translators: %s: SEO plugin name. */
				return sprintf( __( '%s, default for this content type', 'nexoforge' ), $name );
			case 'excerpt':
				return __( 'the page excerpt', 'nexoforge' );
			case 'proposal-title':
				return __( 'the proposed page title', 'nexoforge' );
		}
		return __( 'the page title', 'nexoforge' );
	}

	/** How to change a value that lives in an SEO plugin or in the page title. */
	private static function how_to_change( string $source, string $plugin ): string {
		if ( in_array( $source, array( 'seo-meta', 'seo-default' ), true ) ) {
			/* translators: %s: SEO plugin name. */
			return sprintf( __( 'This lives in %s and this tool does not change SEO plugin data: ask the site owner to edit it there.', 'nexoforge' ), self::plugin_name( $plugin ) );
		}
		return __( 'Change the page title with update-content (a proposal on sites that work with proposals), then audit again.', 'nexoforge' );
	}

	/** @param list<array<string,string>> $out */
	private static function title( array $page, array &$out ): void {
		$title = $page['title'];
		$len   = mb_strlen( $title['text'] );
		if ( '' === $title['text'] ) {
			self::add( $out, 'seo-title', self::ERROR, __( 'This page has no title (no SEO title and no page title), so search results have nothing meaningful to show.', 'nexoforge' ), __( 'Give the page a title that says what it is about, in about 30–60 characters.', 'nexoforge' ) );
			return;
		}
		if ( ! $title['resolved'] || ( $len >= self::TITLE_MIN && $len <= self::TITLE_MAX ) ) {
			return; // a template with variables left cannot be measured
		}
		$source = self::source_label( $page['plugin'], $title['source'] );
		$fix    = self::how_to_change( $title['source'], $page['plugin'] );
		if ( SeoSource::NONE === $page['plugin'] ) {
			$fix .= ' ' . __( 'Without an SEO plugin the theme builds the browser title, usually adding the site name.', 'nexoforge' );
		}
		if ( $len < self::TITLE_MIN ) {
			/* translators: 1: number of characters, 2: where the title comes from, 3: minimum, 4: maximum. */
			self::add( $out, 'seo-title', self::NOTICE, sprintf( __( 'The SEO title has %1$d characters (source: %2$s); it is short, titles of %3$d–%4$d characters use the space search results give.', 'nexoforge' ), $len, $source, self::TITLE_MIN, self::TITLE_MAX ), $fix );
		} else {
			/* translators: 1: number of characters, 2: where the title comes from, 3: maximum. */
			self::add( $out, 'seo-title', self::WARNING, sprintf( __( 'The SEO title has %1$d characters (source: %2$s); search results cut titles beyond about %3$d.', 'nexoforge' ), $len, $source, self::TITLE_MAX ), $fix );
		}
	}

	/** @param list<array<string,string>> $out */
	private static function description( array $page, array &$out ): void {
		$desc = $page['description'];
		if ( SeoSource::NONE === $page['plugin'] ) {
			self::add(
				$out,
				'meta-description',
				self::NOTICE,
				__( 'This page has no meta description: WordPress adds none by itself and no SEO plugin is active to set one, so search engines pick text from the page.', 'nexoforge' ),
				__( 'Install an SEO plugin (Yoast SEO, Rank Math or SEOPress) and write a description of 70–160 characters; this tool does not write SEO data.', 'nexoforge' )
			);
			return;
		}
		$name = self::plugin_name( $page['plugin'] );
		if ( '' === $desc['text'] ) {
			self::add(
				$out,
				'meta-description',
				self::WARNING,
				/* translators: %s: SEO plugin name. */
				sprintf( __( 'This page has no meta description in %s (neither on the page nor as a default for its content type).', 'nexoforge' ), $name ),
				/* translators: %s: SEO plugin name. */
				sprintf( __( 'Ask the site owner to write a description of 70–160 characters in %s; this tool does not write SEO data.', 'nexoforge' ), $name )
			);
			return;
		}
		$len = mb_strlen( $desc['text'] );
		if ( ! $desc['resolved'] || ( $len >= self::DESC_MIN && $len <= self::DESC_MAX ) ) {
			return;
		}
		$source = self::source_label( $page['plugin'], $desc['source'] );
		$fix    = self::how_to_change( $desc['source'], $page['plugin'] );
		if ( $len < self::DESC_MIN ) {
			/* translators: 1: number of characters, 2: where it comes from, 3: minimum, 4: maximum. */
			self::add( $out, 'meta-description', self::NOTICE, sprintf( __( 'The meta description has %1$d characters (source: %2$s); it is short, descriptions of %3$d–%4$d characters use the space search results give.', 'nexoforge' ), $len, $source, self::DESC_MIN, self::DESC_MAX ), $fix );
		} else {
			/* translators: 1: number of characters, 2: where it comes from, 3: maximum. */
			self::add( $out, 'meta-description', self::NOTICE, sprintf( __( 'The meta description has %1$d characters (source: %2$s); search results cut it beyond about %3$d.', 'nexoforge' ), $len, $source, self::DESC_MAX ), $fix );
		}
	}

	/** @param list<array<string,string>> $out */
	private static function slug( array $page, array &$out ): void {
		$slug = rawurldecode( $page['slug'] );
		$fix  = __( 'Use a short slug made of the words that describe the page (for example "web-design-services"); changing a published slug needs a redirect from the old address.', 'nexoforge' );
		if ( '' === $slug ) {
			if ( 'publish' === $page['status'] ) {
				self::add( $out, 'slug', self::NOTICE, __( 'This published page has no slug, so its address is built from its ID.', 'nexoforge' ), $fix );
			}
			return;
		}
		if ( preg_match( '/^\d+$/', $slug ) ) {
			/* translators: %s: the slug. */
			self::add( $out, 'slug', self::NOTICE, sprintf( __( 'The slug "%s" is only a number and says nothing about the page.', 'nexoforge' ), $slug ), $fix );
		}
		if ( preg_match( '/-(?:[2-9]|[1-9][0-9])$/', $slug ) ) {
			/* translators: %s: the slug. */
			self::add( $out, 'slug', self::NOTICE, sprintf( __( 'The slug "%s" ends in a number, as WordPress adds when another page already has the same slug; ignore this if the number is intended.', 'nexoforge' ), $slug ), $fix );
		}
		if ( mb_strlen( $slug ) > self::SLUG_MAX ) {
			/* translators: 1: number of characters, 2: maximum. */
			self::add( $out, 'slug', self::NOTICE, sprintf( __( 'The slug has %1$d characters; shorter than about %2$d reads better and is cut in search results.', 'nexoforge' ), mb_strlen( $slug ), self::SLUG_MAX ), $fix );
		}
	}

	/** @param list<array<string,string>> $out */
	private static function noindex( array $page, array &$out ): void {
		$unpublished = 'publish' === $page['status'] ? '' : ' ' . __( 'This page is not published, so it is not indexed anyway until it is.', 'nexoforge' );
		if ( $page['site_noindex'] ) {
			self::add(
				$out,
				'noindex',
				self::WARNING,
				__( 'The site asks search engines not to index it: "Discourage search engines from indexing this site" is on in Settings › Reading.', 'nexoforge' ) . $unpublished,
				__( 'Turn the setting off in Settings › Reading when the site is ready to be found; this tool does not change settings.', 'nexoforge' )
			);
		}
		if ( '' !== $page['noindex'] ) {
			$name = self::plugin_name( $page['plugin'] );
			self::add(
				$out,
				'noindex',
				self::WARNING,
				( 'post' === $page['noindex']
					/* translators: %s: SEO plugin name. */
					? sprintf( __( '%s marks this page noindex: search engines are told not to list it.', 'nexoforge' ), $name )
					/* translators: %s: SEO plugin name. */
					: sprintf( __( '%s marks this content type noindex by default, so this page is not listed.', 'nexoforge' ), $name ) ) . $unpublished,
				/* translators: %s: SEO plugin name. */
				sprintf( __( 'If the page should be found, ask the site owner to allow indexing in %s; this tool does not change SEO plugin data.', 'nexoforge' ), $name )
			);
		}
	}
}
