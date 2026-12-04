<?php

namespace NexoForge\Audit;

/**
 * Reads the HTML of a text module: headings, images, links and word count. The HTML is only parsed
 * (DOMDocument, no scripts run, no network, no entity loading), never rendered or fetched.
 */
final class RichText {

	/**
	 * Elements after which text is a new word ("<p>One</p><p>Two</p>" is two words, not "OneTwo"); inline
	 * markup (b, a, span…) is not listed, so "foo<b>bar</b>baz" stays one word.
	 */
	private const BLOCK_ELEMENTS = '//p|//div|//br|//li|//ul|//ol|//h1|//h2|//h3|//h4|//h5|//h6|//blockquote|//pre|//tr|//td|//th|//table|//section|//article|//figure|//figcaption';

	/**
	 * @return array{headings:list<array{level:int,text:string}>,images:list<array{src:string,alt:string}>,links:list<array{href:string,text:string}>,words:int}
	 */
	public static function scan( string $html ): array {
		$empty = array( 'headings' => array(), 'images' => array(), 'links' => array(), 'words' => 0 );
		if ( '' === trim( $html ) ) {
			return $empty;
		}
		$previous = libxml_use_internal_errors( true );
		$doc      = new \DOMDocument();
		// The XML declaration makes libxml read the fragment as UTF-8; NONET forbids any network access.
		$loaded = $doc->loadHTML( '<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			return $empty;
		}
		$xpath = new \DOMXPath( $doc );
		foreach ( $xpath->query( '//script|//style|//template' ) ?: array() as $node ) {
			$node->parentNode->removeChild( $node );
		}

		$out = $empty;
		foreach ( $xpath->query( '//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]' ) ?: array() as $h ) {
			$text = Text::squash( $h->textContent );
			if ( '' !== $text ) { // an empty heading is no heading, as for a module title (Engine::module)
				$out['headings'][] = array( 'level' => (int) substr( $h->nodeName, 1 ), 'text' => $text );
			}
		}
		foreach ( $xpath->query( '//img' ) ?: array() as $img ) {
			$out['images'][] = array( 'src' => $img->getAttribute( 'src' ), 'alt' => Text::squash( $img->getAttribute( 'alt' ) ) );
		}
		foreach ( $xpath->query( '//a[@href]' ) ?: array() as $a ) {
			$text = Text::squash( $a->textContent );
			if ( '' === $text ) { // the accessible name of an image or an aria-label stands in for text
				foreach ( $xpath->query( './/img[@alt]', $a ) ?: array() as $img ) {
					$text = Text::squash( $text . ' ' . $img->getAttribute( 'alt' ) );
				}
			}
			if ( '' === $text ) {
				$text = Text::squash( $a->getAttribute( 'aria-label' ) );
			}
			$out['links'][] = array( 'href' => $a->getAttribute( 'href' ), 'text' => $text );
		}
		// Must stay after the headings, images and links were read above: it inserts text nodes, which would
		// change their text (a heading would end with a space, a link text would gain separators).
		foreach ( iterator_to_array( $xpath->query( self::BLOCK_ELEMENTS ) ?: array() ) as $block ) {
			$block->parentNode->insertBefore( $doc->createTextNode( ' ' ), $block->nextSibling );
		}
		$body = $doc->getElementsByTagName( 'body' )->item( 0 );
		$text = $body ? Text::squash( $body->textContent ) : '';
		// Whitespace-separated words: right for space-delimited languages (the target locales, Spanish and English).
		$out['words'] = '' === $text ? 0 : count( preg_split( '/\s+/u', $text ) ?: array() );
		return $out;
	}
}
