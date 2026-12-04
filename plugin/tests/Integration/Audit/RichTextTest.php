<?php

namespace NexoForge\Tests\Integration\Audit;

use NexoForge\Audit\RichText;
use WP_UnitTestCase;

/** S1.4: rich text is parsed, never resolved: no entity or DTD is loaded from anywhere. */
final class RichTextTest extends WP_UnitTestCase {

	/** @var list<string> */
	private array $loads = array();

	public function set_up(): void {
		parent::set_up();
		$this->loads = array();
		libxml_set_external_entity_loader(
			function ( $public, $system ) {
				$this->loads[] = (string) $system;
				return null;
			}
		);
	}

	public function tear_down(): void {
		libxml_set_external_entity_loader( null );
		parent::tear_down();
	}

	/** @return array<string,array{0:string}> */
	public static function payloads(): array {
		return array(
			'xxe file entity'    => array( '<!DOCTYPE x [<!ENTITY xxe SYSTEM "file:///etc/hostname">]><h2>&xxe;</h2><a href="/a">&xxe;</a>' ),
			'xxe http entity'    => array( '<!DOCTYPE x [<!ENTITY xxe SYSTEM "http://127.0.0.1:9/x">]><h2>&xxe;</h2><a href="/a">&xxe;</a>' ),
			'external dtd'       => array( '<!DOCTYPE html SYSTEM "http://example.com/x.dtd"><h2>&xxe;</h2><a href="/a">&xxe;</a>' ),
			'parameter entity'   => array( '<!DOCTYPE x [<!ENTITY % p SYSTEM "http://example.com/p.dtd">%p;]><h2>&xxe;</h2><a href="/a">&xxe;</a>' ),
			'xinclude'           => array( '<div xmlns:xi="http://www.w3.org/2001/XInclude"><xi:include href="file:///etc/hostname"/></div><h2>&xxe;</h2><a href="/a">&xxe;</a>' ),
		);
	}

	/** @dataProvider payloads */
	public function test_nothing_is_loaded_and_the_entity_stays_literal( string $html ): void {
		$scan = RichText::scan( $html );

		$this->assertSame( array(), $this->loads, 'the entity loader was never asked for anything' );
		$this->assertSame( array( array( 'level' => 2, 'text' => '&xxe;' ) ), $scan['headings'] );
		$this->assertSame( array( array( 'href' => '/a', 'text' => '&xxe;' ) ), $scan['links'] );
	}

	public function test_it_reads_headings_images_links_and_words(): void {
		$scan = RichText::scan( '<h2>Título</h2><p>Dos palabras <a href="/x">leer más</a><img src="/a.png" alt=" "></p><script>var x = "ignored words here";</script>' );

		$this->assertSame( array( array( 'level' => 2, 'text' => 'Título' ) ), $scan['headings'] );
		$this->assertSame( array( array( 'src' => '/a.png', 'alt' => '' ) ), $scan['images'] );
		$this->assertSame( array( array( 'href' => '/x', 'text' => 'leer más' ) ), $scan['links'] );
		$this->assertSame( 5, $scan['words'], 'script text is not counted' );
	}

	public function test_block_boundaries_separate_words_and_inline_markup_does_not(): void {
		$this->assertSame( 4, RichText::scan( '<p>One two</p><p>three</p><ul><li>four</li></ul>' )['words'] );
		$this->assertSame( 1, RichText::scan( '<p>foo<b>bar</b>baz</p>' )['words'] );
		$this->assertSame( 2, RichText::scan( 'one<br>two' )['words'] );
	}

	public function test_an_empty_fragment_has_nothing(): void {
		$this->assertSame( array( 'headings' => array(), 'images' => array(), 'links' => array(), 'words' => 0 ), RichText::scan( '  ' ) );
	}
}
