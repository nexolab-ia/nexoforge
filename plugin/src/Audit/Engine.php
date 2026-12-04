<?php

namespace NexoForge\Audit;

use NexoForge\Divi\Gateway;

/**
 * Layer-1 audit of a content tree (TreeSerializer::to_tree() shape): structure and basic
 * accessibility, read from the module attributes and the HTML of text modules. It changes nothing; the
 * only other thing it reads is the media library, through Performance (no request).
 *
 * Findings: {check, severity, path, module:{name,label}, message, fix}. The path uses the notation
 * of the proposal summary (Diff): "Section 1 › Row 1 › Column 1 › Button 2 “Buy”".
 * Order: tree order (a page-level finding first), then the order of CHECKS, then the order of
 * appearance inside a module. At most MAX_FINDINGS are returned; counts always cover all of them.
 *
 * Headings: the title of a divi/heading, divi/blurb or divi/cta counts with its effective level: the
 * explicit headingLevel (title.decoration.font.font.desktop.value.headingLevel: h1-h6, trimmed, any
 * case) or, when it is unset or empty, the module's default level, which is what Divi renders. Any
 * other value (h7, p…) is rendered by Divi as a non-heading tag (<h7>, <p>), so it is not a heading.
 * Defaults are read from Divi at runtime (Gateway::module_schema() defaults, from the module
 * registry); without Divi, or when it does not answer, DEFAULT_LEVELS applies (verified against
 * Divi 5.19.1 module-default-render-attributes.json). The same goes for the Blurb's image or icon
 * mode (useIcon): the Divi default, else DEFAULT_BLURB_USE_ICON.
 * Layer 2 (page SEO: seo-title, meta-description, slug, noindex) comes from PageSeo when the caller
 * passes the page's data; its findings are page-level (empty path) and come first with heading-h1.
 * Performance hints (Performance): the images the content uses (image module, Blurb in image mode, <img> in
 * rich text, any module's module.decoration.background.desktop.value.image.url) are matched to the media
 * library for weight and size, and the sections and modules are counted; the result gains `performance`.
 * Rich text (content.innerContent) of divi/text, divi/blurb and divi/cta is read for headings,
 * images, links and length.
 */
final class Engine {

	public const MAX_FINDINGS    = 100;
	/** Words of plain text in one text module above which a missing sub-heading is worth a notice. */
	public const LONG_TEXT_WORDS = 300;

	/** Layer 1: the content tree. */
	public const TREE_CHECKS = array( 'heading-h1', 'heading-skip', 'image-alt', 'link-text', 'button-url', 'long-text', 'image-weight', 'page-size' );
	/** Layer 2: the page's SEO (PageSeo); the findings are page-level (empty path). */
	public const SEO_CHECKS = array( 'seo-title', 'meta-description', 'slug', 'noindex' );
	/** Performance hints (Performance): image weight and dimensions from the media library, page size. */
	public const PERFORMANCE_CHECKS = array( 'image-weight', 'page-size' );
	public const CHECKS             = array( 'heading-h1', 'heading-skip', 'image-alt', 'link-text', 'button-url', 'long-text', 'image-weight', 'page-size', 'seo-title', 'meta-description', 'slug', 'noindex' );

	/** Fallback default heading level of the modules with a title: heading h1, blurb h4, cta h2. */
	public const DEFAULT_LEVELS = array( 'divi/heading' => 1, 'divi/blurb' => 4, 'divi/cta' => 2 );
	/**
	 * Fallback Blurb mode when useIcon is unset and Divi gives no default: "off", the image mode
	 * (blurb/module-default-render-attributes.json in Divi 5.19.1: imageIcon.innerContent.desktop.value.useIcon).
	 */
	public const DEFAULT_BLURB_USE_ICON = 'off';
	/** Structure, not content: not counted as modules of the page. */
	private const LAYOUT_MODULES = array( 'divi/row', 'divi/column', 'divi/row-inner', 'divi/column-inner' );
	/** Modules whose content.innerContent is HTML. */
	private const RICH_MODULES = array( 'divi/text', 'divi/blurb', 'divi/cta' );

	private const ERROR   = 'error';
	private const WARNING = 'warning';
	private const NOTICE  = 'notice';

	private const LABEL_KEY = 'module.meta.adminLabel.desktop.value';
	private const LEVEL_KEY = 'title.decoration.font.font.desktop.value.headingLevel';
	/**
	 * Where each module keeps its title text (desktop value), from the module's conversion-outline.json
	 * in Divi 5.19.1 (includes/builder-5/visual-builder/packages/module-library/src/components/<module>/):
	 * heading and cta: "title": "title.innerContent.*" (a plain string); blurb: "title":
	 * "title.innerContent.*.text" (an object {text, url, target}: Divi renders the title only when its
	 * text is set, BlurbModule.php, and ignores a string-shaped blurb title).
	 */
	private const TITLE_KEYS = array(
		'divi/heading' => 'title.innerContent.desktop.value',
		'divi/cta'     => 'title.innerContent.desktop.value',
		'divi/blurb'   => 'title.innerContent.desktop.value.text',
	);
	/** Blurb image (conversion outline: "image": imageIcon.innerContent.*.src, "alt": ...alt, "use_icon": ...useIcon). */
	private const BLURB_SRC      = 'imageIcon.innerContent.desktop.value.src';
	private const BLURB_ALT      = 'imageIcon.innerContent.desktop.value.alt';
	private const BLURB_USE_ICON = 'imageIcon.innerContent.desktop.value.useIcon';
	/** A module's background image: module.decoration.background.*.image.url (conversion outlines of section, row, column…). */
	private const BG_URL    = 'module.decoration.background.desktop.value.image.url';
	private const IMAGE_SRC = 'image.innerContent.desktop.value.src';
	private const HTML_KEY  = 'content.innerContent.desktop.value';
	private const ALT_KEY   = 'image.innerContent.desktop.value.alt';
	private const BTN_TEXT  = 'button.innerContent.desktop.value.text';
	private const BTN_URL   = 'button.innerContent.desktop.value.linkUrl';

	/** @var list<array<string,mixed>> */
	private array $found = array();
	/** @var list<array<string,mixed>> Headings in document order: level, text, where. */
	private array $headings = array();
	private int $seq = 0;
	/** @var list<array{src:string,at:array<string,mixed>}> Image references in tree order. */
	private array $images = array();
	private int $sections = 0;
	private int $modules  = 0;
	/** @var array<string,array<string,mixed>> Divi's default attributes per module, read once per audit. */
	private array $defaults = array();

	/** @param Gateway|null $gateway Source of Divi's module defaults (a test double in tests). */
	public function __construct( private ?Gateway $gateway = null ) {}

	/**
	 * @param array<int,mixed>         $tree
	 * @param array<string,mixed>|null $page The page's SEO data (PageSeo::collect()); null skips layer 2.
	 * @return array{counts:array<string,int>,findings:list<array<string,mixed>>,checks:list<string>,truncated:bool,seo?:array<string,string>,performance:array<string,mixed>}
	 */
	public function audit( array $tree, ?array $page = null ): array {
		$this->found    = array();
		$this->headings = array();
		$this->seq      = 0;
		$this->defaults = array();
		$this->images   = array();
		$this->sections = 0;
		$this->modules  = 0;

		$this->walk( $tree, array() );
		$this->heading_checks();
		$performance = ( new Performance() )->analyze( $this->images, $this->sections, $this->modules );
		foreach ( $performance['findings'] as $f ) {
			$this->add( $f['check'], $f['severity'], $f['at'], $f['message'], $f['fix'] );
		}
		foreach ( null === $page ? array() : PageSeo::findings( $page ) as $f ) {
			$this->add( $f['check'], $f['severity'], array( 'ord' => 0, 'path' => '', 'name' => '', 'label' => '' ), $f['message'], $f['fix'] );
		}

		usort(
			$this->found,
			static fn( $a, $b ) => array( $a['ord'], array_search( $a['check'], self::CHECKS, true ), $a['seq'] ) <=> array( $b['ord'], array_search( $b['check'], self::CHECKS, true ), $b['seq'] )
		);
		$counts = array_fill_keys( array( self::ERROR, self::WARNING, self::NOTICE ), 0 );
		foreach ( $this->found as $f ) {
			++$counts[ $f['severity'] ];
		}
		$findings = array_map(
			static function ( array $f ): array {
				unset( $f['ord'], $f['seq'] );
				return $f;
			},
			array_slice( $this->found, 0, self::MAX_FINDINGS )
		);
		$result = array(
			'counts'    => $counts,
			'findings'  => $findings,
			'checks'    => null === $page ? self::TREE_CHECKS : array_merge( self::TREE_CHECKS, PageSeo::checks( $page ) ),
			'truncated' => count( $this->found ) > self::MAX_FINDINGS,
		);
		return ( null === $page ? $result : $result + array( 'seo' => PageSeo::summary( $page ) ) ) + array( 'performance' => $performance['summary'] );
	}

	/**
	 * @param array<int,mixed> $nodes
	 * @param list<string>     $trail
	 */
	private function walk( array $nodes, array $trail ): void {
		$counter = array();
		foreach ( array_values( $nodes ) as $node ) {
			$node = (array) $node;
			$name = (string) ( $node['name'] ?? '' );
			$counter[ $name ] = ( $counter[ $name ] ?? 0 ) + 1;
			$attrs = $node['attrs'] ?? array();
			$flat  = array();
			self::flatten( is_array( $attrs ) || is_object( $attrs ) ? (array) $attrs : array(), '', $flat );
			$label = $flat[ self::LABEL_KEY ] ?? '';
			$text  = self::leaf_text( $flat );
			$human = self::module_name( $name ) . ' ' . $counter[ $name ] . ( '' !== $label ? ' “' . $label . '”' : ( '' !== $text ? ' “' . Text::cut( $text, 28 ) . '”' : '' ) );
			$mine  = array_merge( $trail, array( $human ) );
			$where = array( 'ord' => ++$this->seq, 'path' => implode( ' › ', $mine ), 'name' => $name, 'label' => $label );

			$this->module( $name, $flat, $where );
			$this->walk( (array) ( $node['children'] ?? array() ), $mine );
		}
	}

	/**
	 * @param array<string,string> $flat
	 * @param array<string,mixed>  $at
	 */
	private function module( string $name, array $flat, array $at ): void {
		if ( 'divi/section' === $name ) {
			++$this->sections;
		} elseif ( ! in_array( $name, self::LAYOUT_MODULES, true ) ) {
			++$this->modules;
		}
		$this->image( $flat[ self::BG_URL ] ?? '', $at );
		$title = isset( self::TITLE_KEYS[ $name ] ) ? Text::plain( $flat[ self::TITLE_KEYS[ $name ] ] ?? '' ) : '';
		if ( '' !== $title ) {
			$given = strtolower( trim( $flat[ self::LEVEL_KEY ] ?? '' ) );
			if ( '' === $given ) {
				$level = $this->default_level( $name );
			} else {
				$level = preg_match( '/^h([1-6])$/', $given, $m ) ? (int) $m[1] : 0; // 0: not a heading tag
			}
			if ( $level > 0 ) {
				$this->headings[] = array( 'level' => $level, 'text' => $title, 'at' => $at );
			}
		}
		if ( 'divi/blurb' === $name ) {
			$src    = Text::squash( $flat[ self::BLURB_SRC ] ?? '' );
			$no_alt = '' === Text::squash( $flat[ self::BLURB_ALT ] ?? '' );
			if ( '' !== $src && $no_alt && $this->blurb_shows_image( $flat ) ) {
				$this->image_alt( $at, $src );
			}
			if ( $this->blurb_shows_image( $flat ) ) {
				$this->image( $src, $at );
			}
		}
		if ( 'divi/image' === $name ) {
			if ( '' === Text::squash( $flat[ self::ALT_KEY ] ?? '' ) ) {
				$this->image_alt( $at, $flat[ self::IMAGE_SRC ] ?? '' );
			}
			$this->image( $flat[ self::IMAGE_SRC ] ?? '', $at );
		}
		if ( isset( $flat[ self::BTN_TEXT ] ) || isset( $flat[ self::BTN_URL ] ) ) {
			$this->button( $flat, $at );
		}
		if ( in_array( $name, self::RICH_MODULES, true ) && isset( $flat[ self::HTML_KEY ] ) ) {
			$this->rich_text( $flat[ self::HTML_KEY ], $at );
		}
	}

	/** Notes an image the content uses (empty addresses are no image); Performance judges them after the walk. @param array<string,mixed> $at */
	private function image( string $src, array $at ): void {
		if ( '' !== trim( $src ) ) {
			$this->images[] = array( 'src' => $src, 'at' => $at );
		}
	}

	/** Divi's default level for a module's title: from Divi when it answers, else DEFAULT_LEVELS. */
	private function default_level( string $name ): int {
		$value = $this->default_attr( $name )['title']['decoration']['font']['font']['desktop']['value']['headingLevel'] ?? '';
		return is_string( $value ) && preg_match( '/^h([1-6])$/', $value, $m ) ? (int) $m[1] : self::DEFAULT_LEVELS[ $name ];
	}

	/** Whether a Blurb shows its image (useIcon not "on"): its own mode, else Divi's default, else DEFAULT_BLURB_USE_ICON. */
	private function blurb_shows_image( array $flat ): bool {
		$mode = $flat[ self::BLURB_USE_ICON ] ?? null;
		if ( null === $mode ) {
			$default = $this->default_attr( 'divi/blurb' )['imageIcon']['innerContent']['desktop']['value']['useIcon'] ?? '';
			$mode    = is_string( $default ) && '' !== $default ? $default : self::DEFAULT_BLURB_USE_ICON;
		}
		return 'on' !== $mode;
	}

	/** @return array<string,mixed> Divi's default attrs of a module (empty without Divi), read once. */
	private function default_attr( string $name ): array {
		if ( ! isset( $this->defaults[ $name ] ) ) {
			$schema                  = ( $this->gateway ??= new Gateway() )->module_schema( $name );
			$this->defaults[ $name ] = is_wp_error( $schema ) ? array() : (array) $schema['defaults'];
		}
		return $this->defaults[ $name ];
	}

	/**
	 * @param array<string,string> $flat
	 * @param array<string,mixed>  $at
	 */
	private function button( array $flat, array $at ): void {
		$text = Text::plain( $flat[ self::BTN_TEXT ] ?? '' );
		$url  = trim( $flat[ self::BTN_URL ] ?? '' );
		if ( '' === $text ) {
			$this->add( 'link-text', self::ERROR, $at, __( 'This button has no text.', 'nexoforge' ), __( 'Give the button a text that says where it goes or what it does (for example "Get a free quote").', 'nexoforge' ) );
		} elseif ( Text::is_generic( $text ) ) {
			/* translators: %s: the button text. */
			$this->add( 'link-text', self::WARNING, $at, sprintf( __( 'The button text "%s" says nothing out of context.', 'nexoforge' ), $text ), __( 'Use a text that describes the destination or the action instead of a generic one.', 'nexoforge' ) );
		}
		// A contact form's button submits the form: it never has a link (plugin/skill/modules.md, divi/contact-form).
		if ( '' !== $text && '' === $url && 'divi/contact-form' !== $at['name'] ) {
			$this->add( 'button-url', self::WARNING, $at, __( 'This button has text but no link.', 'nexoforge' ), __( 'Set the button link (an https:// URL, a /relative path, an #anchor, mailto: or tel:).', 'nexoforge' ) );
		}
	}

	/** @param array<string,mixed> $at */
	private function image_alt( array $at, string $src, bool $in_text = false ): void {
		$where = '' === $src ? '' : ' (' . Text::cut( $src, 60 ) . ')';
		$fix   = __( 'Describe the image in its alt text. If the image is purely decorative, that cannot be detected from the content: keep a short neutral description or mark it decorative in Divi.', 'nexoforge' );
		$this->add(
			'image-alt',
			self::ERROR,
			$at,
			$in_text
				/* translators: %s: image address, in brackets, or nothing. */
				? sprintf( __( 'An image inside the text has no alt text%s.', 'nexoforge' ), $where )
				/* translators: %s: image address, in brackets, or nothing. */
				: sprintf( __( 'This image has no alt text%s.', 'nexoforge' ), $where ),
			$fix
		);
	}

	/** @param array<string,mixed> $at */
	private function rich_text( string $html, array $at ): void {
		$scan = RichText::scan( $html );
		foreach ( $scan['headings'] as $h ) {
			$this->headings[] = $h + array( 'at' => $at );
		}
		foreach ( $scan['images'] as $img ) {
			$this->image( $img['src'], $at );
			if ( '' === $img['alt'] ) {
				$this->image_alt( $at, $img['src'], true );
			}
		}
		foreach ( $scan['links'] as $link ) {
			$shown = Text::cut( $link['href'], 60 );
			if ( '' === $link['text'] ) {
				/* translators: %s: link address. */
				$this->add( 'link-text', self::ERROR, $at, sprintf( __( 'A link inside the text has no text (%s).', 'nexoforge' ), $shown ), __( 'Give the link a text that says where it goes, or remove the empty link.', 'nexoforge' ) );
			} elseif ( Text::is_generic( $link['text'] ) ) {
				/* translators: 1: link text, 2: link address. */
				$this->add( 'link-text', self::WARNING, $at, sprintf( __( 'The link text "%1$s" says nothing out of context (%2$s).', 'nexoforge' ), $link['text'], $shown ), __( 'Use a text that describes the destination instead of a generic one.', 'nexoforge' ) );
			}
		}
		$has_sub = array() !== array_filter( $scan['headings'], static fn( $h ) => $h['level'] >= 2 );
		if ( $scan['words'] > self::LONG_TEXT_WORDS && ! $has_sub ) {
			$this->add(
				'long-text',
				self::NOTICE,
				$at,
				/* translators: 1: number of words, 2: word threshold. */
				sprintf( __( 'This text has %1$d words and no sub-headings (more than %2$d).', 'nexoforge' ), $scan['words'], self::LONG_TEXT_WORDS ),
				__( 'Split it with h2–h6 sub-headings so readers and screen readers can scan it.', 'nexoforge' )
			);
		}
	}

	private function heading_checks(): void {
		$h1 = array_values( array_filter( $this->headings, static fn( $h ) => 1 === $h['level'] ) );
		if ( array() === $h1 ) {
			$this->add(
				'heading-h1',
				self::NOTICE,
				array( 'ord' => 0, 'path' => '', 'name' => '', 'label' => '' ),
				__( 'This content has no H1 heading. The theme\'s page title may already be the H1 of the page.', 'nexoforge' ),
				__( 'If the theme\'s page title is shown on the page, nothing is needed. Otherwise make the main heading an H1.', 'nexoforge' )
			);
		}
		foreach ( array_slice( $h1, 1 ) as $h ) {
			/* translators: %d: number of H1 headings in the content. */
			$this->add( 'heading-h1', self::WARNING, $h['at'], sprintf( __( 'This content has %d H1 headings; a page should have one.', 'nexoforge' ), count( $h1 ) ), __( 'Keep one H1 for the main title and turn the others into H2 or lower.', 'nexoforge' ) );
		}
		$previous = 0;
		foreach ( $this->headings as $h ) {
			if ( $previous > 0 && $h['level'] > $previous + 1 ) {
				/* translators: 1: previous heading level number, 2: this heading level number. */
				$this->add( 'heading-skip', self::WARNING, $h['at'], sprintf( __( 'The heading level jumps from h%1$d to h%2$d.', 'nexoforge' ), $previous, $h['level'] ), __( 'Use the next level down (one step at a time) so the outline has no gaps.', 'nexoforge' ) );
			}
			$previous = $h['level'];
		}
	}

	/** @param array<string,mixed> $at */
	private function add( string $check, string $severity, array $at, string $message, string $fix ): void {
		$this->found[] = array(
			'check'    => $check,
			'severity' => $severity,
			'path'     => $at['path'],
			'module'   => array( 'name' => $at['name'], 'label' => $at['label'] ),
			'message'  => $message,
			'fix'      => $fix,
			'ord'      => $at['ord'],
			'seq'      => count( $this->found ),
		);
	}

	/*
	 * ---------- the path notation of Proposals\Diff ----------
	 * module_name(), leaf_text() and flatten() copy the private helpers of Proposals\Diff (wrap_list,
	 * module_name, leaf_text, flatten) so that a finding's path is the path the proposal summary gives
	 * the same module. Invariant, pinned by ChecksTest::test_audit_paths_equal_the_paths_of_the_proposal_summary:
	 * change one side and the other must follow.
	 */

	private static function module_name( string $name ): string {
		switch ( preg_replace( '#^divi/#', '', $name ) ) {
			case 'section':
				return __( 'Section', 'nexoforge' );
			case 'row':
				return __( 'Row', 'nexoforge' );
			case 'column':
				return __( 'Column', 'nexoforge' );
			case 'text':
				return __( 'Text', 'nexoforge' );
			case 'button':
				return __( 'Button', 'nexoforge' );
			case 'heading':
				return __( 'Heading', 'nexoforge' );
			case 'blurb':
				return __( 'Blurb', 'nexoforge' );
			case 'image':
				return __( 'Image', 'nexoforge' );
			case 'testimonial':
				return __( 'Testimonial', 'nexoforge' );
			case 'accordion':
				return __( 'Accordion', 'nexoforge' );
			case 'accordion-item':
				return __( 'Accordion item', 'nexoforge' );
			case 'cta':
				return __( 'Call to action', 'nexoforge' );
			case 'divider':
				return __( 'Divider', 'nexoforge' );
			case 'video':
				return __( 'Video', 'nexoforge' );
			case 'code':
				return __( 'Code', 'nexoforge' );
		}
		$slug = (string) preg_replace( '#^divi/#', '', $name );
		return ucfirst( str_replace( '-', ' ', '' === $slug ? 'module' : $slug ) );
	}

	/**
	 * First human text of a module (its title, content or button text), as Diff labels a module.
	 *
	 * @param array<string,string> $flat
	 */
	private static function leaf_text( array $flat ): string {
		foreach ( $flat as $k => $v ) {
			if ( preg_match( '/(innerContent\.desktop\.value|\.text)$/', $k ) && ! str_contains( $k, 'url' ) && '' !== trim( wp_strip_all_tags( $v ) ) ) {
				return Text::plain( $v );
			}
		}
		return '';
	}

	/**
	 * @param array<mixed>         $a
	 * @param array<string,string> $out
	 */
	private static function flatten( array $a, string $prefix, array &$out ): void {
		foreach ( $a as $k => $v ) {
			if ( 'builderVersion' === $k && '' === $prefix ) {
				continue;
			}
			$p = '' === $prefix ? (string) $k : $prefix . '.' . $k;
			if ( is_object( $v ) ) {
				$v = (array) $v;
			}
			if ( is_array( $v ) && ( ! array_is_list( $v ) || ! $v || is_array( $v[0] ?? null ) ) ) {
				self::flatten( $v, $p, $out );
			} else {
				$out[ $p ] = is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE );
			}
		}
	}
}
