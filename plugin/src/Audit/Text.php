<?php

namespace NexoForge\Audit;

/**
 * Text helpers of the audit: plain text of HTML and the generic link text list.
 */
final class Text {

	/**
	 * Link or button texts that say nothing out of context (screen readers list links alone). Compared
	 * after normalise(), so case, accents and punctuation do not matter. The one place to extend the list.
	 *
	 * @var list<string>
	 */
	public const GENERIC_LINK_TEXTS = array(
		// Grouped by phrase, Spanish and English side by side; normalise() makes case, accents and punctuation irrelevant.
		'click aquí',
		'haz clic aquí',
		'aquí',
		'leer más',
		'más',
		'ver más',
		'click here',
		'here',
		'read more',
		'more',
		'learn more',
		'clic aquí',
		'clic',
		'click',
		'saber más',
		'conoce más',
		'ver detalles',
	);

	/** Lower case, no accents, punctuation turned into single spaces. */
	public static function normalise( string $text ): string {
		$text = remove_accents( mb_strtolower( $text, 'UTF-8' ) );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) );
	}

	public static function is_generic( string $text ): bool {
		static $generic = null;
		$generic ??= array_map( array( self::class, 'normalise' ), self::GENERIC_LINK_TEXTS );
		return in_array( self::normalise( $text ), $generic, true );
	}

	/** Whitespace (also non-breaking and zero-width spaces) collapsed to single spaces, trimmed. */
	public static function squash( string $text ): string {
		return trim( (string) preg_replace( '/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $text ) );
	}

	/** Plain text of an HTML fragment as a person reads it. */
	public static function plain( string $html ): string {
		return self::squash( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	public static function cut( string $text, int $max ): string {
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
	}
}
