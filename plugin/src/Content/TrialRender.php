<?php

namespace NexoForge\Content;

use WP_Error;

/**
 * Renders block markup once, before anything is saved, so a tree that makes Divi throw is
 * refused instead of taking a live page down. Output is discarded.
 *
 * What refuses the save: exceptions and errors anywhere, and PHP warnings/notices raised from a
 * Divi theme or NexoForge file. What does not: warnings, notices and deprecations raised from any
 * other file (other plugins, themes, WordPress core). Those are logged with error_log (never the
 * page content) and returned as `warnings` so the caller can tell the person, because a page
 * must not become unsavable by an AI because of someone else's PHP hygiene (S9.2).
 *
 * Side effects of rendering (not reversible from here): Divi registers the module styles
 * and block assets it generates in in-memory, per-request registries (and may enqueue
 * styles/scripts). They live only for this request and are never persisted by the render
 * itself, so a rejected tree leaves nothing behind in the database; the MCP request ends
 * right after this tool call returns. Output buffering and the error handler are always
 * restored in finally.
 *
 * A diagnostic raised inside WordPress core (wp-includes, wp-admin) is attributed to the code that
 * called core: the nearest non-core frame of the backtrace. First-party caller → refuses, as if
 * raised there; anything else → third-party. Each (kind, component) is logged and reported once
 * per render, and at most LOG_LIMIT lines are logged, so a noisy plugin cannot flood the log.
 */
final class TrialRender {

	private const DEPRECATIONS = E_DEPRECATED | E_USER_DEPRECATED;

	/** Most log lines one render writes; further new diagnostics are counted in a final line. */
	public const LOG_LIMIT = 20;

	/** @var array<string,string> Third-party diagnostics keyed by kind + component. */
	private array $warnings = array();

	/** @var list<string> First-party directories, computed once per render. */
	private array $first_party_dirs = array();

	private int $logged = 0;

	private int $suppressed = 0;

	public function __construct( private int $log_limit = self::LOG_LIMIT ) {}

	/**
	 * Plain-text warnings (no paths, no PHP message) about ignored third-party diagnostics.
	 *
	 * @return list<string>
	 */
	public function warnings(): array {
		return array_values( $this->warnings );
	}

	/**
	 * Whether a PHP error raised in $file counts as ours: inside the Divi theme or this plugin.
	 */
	public static function is_first_party( string $file, ?array $dirs = null ): bool {
		if ( '' === $file ) {
			return false;
		}
		$file = self::normalize( $file );
		foreach ( $dirs ?? self::first_party_dirs() as $dir ) {
			if ( str_starts_with( $file, $dir ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a file is part of WordPress core (wp-includes, wp-admin).
	 */
	private static function is_core( string $file ): bool {
		$root = trailingslashit( self::normalize( ABSPATH ) );
		$file = self::normalize( $file );
		return str_starts_with( $file, $root . 'wp-includes/' ) || str_starts_with( $file, $root . 'wp-admin/' );
	}

	/**
	 * The file a diagnostic is attributed to: where it was raised, or for a core file the nearest
	 * caller outside core. The walk stops at run() (our own render call): a diagnostic that
	 * only core and NexoForge's plumbing are on the stack for stays with core.
	 */
	private static function culprit( string $file ): string {
		if ( ! self::is_core( $file ) ) {
			return $file;
		}
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 60 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			if ( self::class === ( $frame['class'] ?? '' ) && 'run' === $frame['function'] ) {
				break;
			}
			$caller = (string) ( $frame['file'] ?? '' );
			if ( '' === $caller || self::is_core( $caller ) || self::normalize( $caller ) === self::normalize( __FILE__ ) ) {
				continue;
			}
			return $caller;
		}
		return $file;
	}

	/**
	 * @return list<string> Normalised directories with a trailing slash.
	 */
	private static function first_party_dirs(): array {
		$dirs = array( NEXOFORGE_DIR, wp_get_theme( 'Divi' )->get_stylesheet_directory() );
		if ( 'Divi' === (string) wp_get_theme( get_template() )->get( 'Name' ) ) {
			$dirs[] = get_template_directory();
		}
		return array_values( array_unique( array_map( static fn( string $dir ) => trailingslashit( self::normalize( $dir ) ), $dirs ) ) );
	}

	private static function normalize( string $path ): string {
		$real = realpath( $path );
		return wp_normalize_path( false !== $real ? $real : $path );
	}

	/**
	 * Short name of the plugin, theme or WordPress core that owns a file; no filesystem path.
	 */
	private static function component( string $file ): string {
		$file  = self::normalize( $file );
		$roots = array(
			array( WP_PLUGIN_DIR, 'plugin' ),
			array( WPMU_PLUGIN_DIR, 'mu-plugin' ),
			array( get_theme_root(), 'theme' ),
		);
		foreach ( $roots as list( $root, $kind ) ) {
			$root = trailingslashit( self::normalize( $root ) );
			if ( str_starts_with( $file, $root ) ) {
				$rest = substr( $file, strlen( $root ) );
				$slug = explode( '/', $rest )[0];
				return $kind . ' ' . preg_replace( '/\.php$/', '', $slug );
			}
		}
		if ( str_starts_with( $file, trailingslashit( self::normalize( ABSPATH ) ) ) ) {
			return 'WordPress';
		}
		return 'unknown';
	}

	/**
	 * @return true|WP_Error
	 */
	public function run( string $markup ) {
		$this->warnings         = array();
		$this->logged           = 0;
		$this->suppressed       = 0;
		$this->first_party_dirs = self::first_party_dirs();
		$level                  = ob_get_level();
		ob_start();
		set_error_handler(
			function ( int $severity, string $message, string $file = '', int $line = 0 ): bool {
				if ( ! ( error_reporting() & $severity ) ) {
					return false;
				}
				if ( self::is_first_party( self::culprit( $file ), $this->first_party_dirs ) ) {
					if ( $severity & self::DEPRECATIONS ) {
						return false; // As before: left to PHP's own handling, never a refusal.
					}
					throw new \ErrorException( $message, 0, $severity, $file, $line ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				$this->note( $severity, $message, $file, $line );
				return true;
			},
			E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED
		);
		$current  = '';
		$recorder = static function ( $parsed ) use ( &$current ) {
			$current = (string) ( $parsed['blockName'] ?? '' );
			return $parsed;
		};
		add_filter( 'render_block_data', $recorder, PHP_INT_MAX );
		try {
			do_blocks( $markup );
			return true;
		} catch ( \Throwable $e ) {
			// The raw message can hold server paths: log it, never return it.
			error_log( sprintf( 'NexoForge trial render failed in %s: %s (%s:%d)', '' !== $current ? $current : 'unknown block', $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$message = __( 'The page would not render. Check the module attributes against get-module-schema.', 'nexoforge' );
			if ( '' !== $current ) {
				/* translators: %s: Divi block name, e.g. divi/text. */
				$message .= ' ' . sprintf( __( 'Failed block: %s.', 'nexoforge' ), $current );
			}
			return new WP_Error( 'nexoforge_render_failed', $message );
		} finally {
			remove_filter( 'render_block_data', $recorder, PHP_INT_MAX );
			restore_error_handler();
			if ( $this->suppressed > 0 ) {
				error_log( sprintf( 'NexoForge trial render: … %d more suppressed', $this->suppressed ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	private function note( int $severity, string $message, string $file, int $line ): void {
		$component = self::component( $file );
		if ( $severity & self::DEPRECATIONS ) {
			/* translators: %s: component such as "plugin foo" or "WordPress". */
			$text = __( 'A PHP deprecation notice raised by code outside Divi and NexoForge (%s) was ignored while checking the page. The content was saved; the details are in the PHP error log.', 'nexoforge' );
			$kind = 'deprecation';
		} elseif ( $severity & ( E_NOTICE | E_USER_NOTICE ) ) {
			/* translators: %s: component such as "plugin foo" or "WordPress". */
			$text = __( 'A PHP notice raised by code outside Divi and NexoForge (%s) was ignored while checking the page. The content was saved; the details are in the PHP error log.', 'nexoforge' );
			$kind = 'notice';
		} else {
			/* translators: %s: component such as "plugin foo" or "WordPress". */
			$text = __( 'A PHP warning raised by code outside Divi and NexoForge (%s) was ignored while checking the page. The content was saved; the details are in the PHP error log.', 'nexoforge' );
			$kind = 'warning';
		}
		$key = $kind . '|' . $component;
		if ( isset( $this->warnings[ $key ] ) ) {
			return; // Already reported and logged in this render.
		}
		$this->warnings[ $key ] = sprintf( $text, $component );
		if ( $this->logged >= $this->log_limit ) {
			++$this->suppressed;
			return;
		}
		++$this->logged;
		// Never the page content: only what PHP reported and where.
		error_log( sprintf( 'NexoForge trial render: PHP %s ignored (outside Divi and NexoForge): %s (%s:%d)', $kind, $message, $file, $line ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
