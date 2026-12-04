<?php
require __DIR__ . '/tree-diff.php';

function &at( array &$t, array $path ) {
	$ref = &$t;
	foreach ( $path as $i => $k ) {
		if ( 0 === $i ) {
			$ref = &$ref[ $k ];
		} else {
			$ref = &$ref['children'][ $k ];
		}
	}
	return $ref;
}
function remove_at( array &$t, array $path ): array {
	$last = array_pop( $path );
	if ( ! $path ) {
		$n = $t[ $last ];
		array_splice( $t, $last, 1 );
		return $n;
	}
	$p = &at( $t, $path );
	$n = $p['children'][ $last ];
	array_splice( $p['children'], $last, 1 );
	return $n;
}
function insert_at( array &$t, array $parent, int $pos, array $node ): void {
	if ( ! $parent ) {
		array_splice( $t, $pos, 0, array( $node ) );
		return;
	}
	$p = &at( $t, $parent );
	array_splice( $p['children'], $pos, 0, array( $node ) );
}
function set_path( array &$node, string $dotted, $value ): void {
	$ref = &$node['attrs'];
	if ( ! is_array( $ref ) ) {
		$ref = array();
	}
	foreach ( explode( '.', $dotted ) as $k ) {
		if ( ! isset( $ref[ $k ] ) || ! is_array( $ref[ $k ] ) ) {
			$ref[ $k ] = array();
		}
		$ref = &$ref[ $k ];
	}
	$ref = $value;
}
function text_node( string $html ): array {
	return array( 'name' => 'divi/text', 'attrs' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ), 'children' => array() );
}
function button_node( string $label, string $url ): array {
	return array( 'name' => 'divi/button', 'attrs' => array( 'button' => array( 'innerContent' => array( 'desktop' => array( 'value' => array( 'text' => $label, 'linkUrl' => $url ) ) ) ) ), 'children' => array() );
}
function section_node( string $label, array $kids ): array {
	return array( 'name' => 'divi/section', 'attrs' => array( 'module' => array( 'meta' => array( 'adminLabel' => array( 'desktop' => array( 'value' => $label ) ) ) ) ), 'children' => $kids );
}

function run( string $title, array $old, array $new ): void {
	echo "\n### $title\n";
	foreach ( array( 'hybrid', 'path', 'label' ) as $s ) {
		$items = ( new TreeDiff( $s ) )->diff( $old, $new );
		printf( "[%s] %d entradas\n%s", $s, count( $items ), 'hybrid' === $s || in_array( $_SERVER['argv'][1] ?? '', array( 'all' ), true ) ? TreeDiff::render( $items ) : TreeDiff::render( array_slice( $items, 0, 6 ) ) . ( count( $items ) > 6 ? "  … (+" . ( count( $items ) - 6 ) . " más)\n" : '' ) );
	}
}

$which = $argv[1] ?? 'base';
if ( 'base' === $which ) {
	$base = json_decode( file_get_contents( __DIR__ . '/fixtures/page-two-sections.tree.json' ), true );
	echo 'Árbol real (página 1147, TreeSerializer::to_tree): ' . count( $base ) . " secciones\n";

	$t = $base; $n = &at( $t, array( 0, 0, 0, 0 ) ); set_path( $n, 'content.innerContent.desktop.value', '<h2>Nuevo titular</h2>' ); unset( $n );
	run( 'A. texto cambiado', $base, $t );

	$t = $base; insert_at( $t, array( 0, 0, 0 ), 2, button_node( 'Contactar', 'https://example.com/c' ) );
	run( 'B. módulo agregado (botón al final de la columna 1)', $base, $t );

	$t = $base; remove_at( $t, array( 0, 0, 0, 1 ) );
	run( 'C. módulo eliminado (segundo texto de la sección 1)', $base, $t );

	$t = $base; $n = &at( $t, array( 1 ) ); set_path( $n, 'module.decoration.background.desktop.value.color', '#ff0000' ); unset( $n );
	$n = &at( $t, array( 0, 0, 0, 1 ) ); set_path( $n, 'module.decoration.spacing.desktop.value.padding.top', '40px' ); unset( $n );
	run( 'D. atributos: color de fondo de la sección 2 + padding superior de un texto', $base, $t );

	$t = $base; $m = remove_at( $t, array( 1, 0, 0, 1 ) ); insert_at( $t, array( 0, 0, 0 ), 1, $m );
	run( 'E. módulo movido entre secciones (botón «Comprar» de la sección 2 a la 1, posición 2)', $base, $t );

	$t = $base; $m = remove_at( $t, array( 1, 0, 0, 1 ) ); $m['attrs']['button']['innerContent']['desktop']['value']['text'] = 'Comprar ahora'; insert_at( $t, array( 0, 0, 0 ), 1, $m );
	run( 'F. movido Y editado (botón pasa a la sección 1 y cambia de texto)', $base, $t );

	$t = $base; insert_at( $t, array(), 0, section_node( 'Banner', array( array( 'name' => 'divi/row', 'attrs' => array(), 'children' => array( array( 'name' => 'divi/column', 'attrs' => array(), 'children' => array( text_node( '<p>Oferta</p>' ) ) ) ) ) ) ) );
	run( 'G. sección nueva insertada AL PRINCIPIO (desplaza los índices)', $base, $t );

	$t = $base; $s = remove_at( $t, array( 0 ) ); insert_at( $t, array(), 1, $s );
	run( 'H. secciones intercambiadas (reorden)', $base, $t );
} else {
	$base = json_decode( file_get_contents( __DIR__ . '/fixtures/page-five-patterns.tree.json' ), true );
	$cnt = function ( $t ) use ( &$cnt ) { return array_sum( array_map( fn( $n ) => 1 + $cnt( $n['children'] ), $t ) ); };
	echo 'Árbol real (página creada con los 5 patrones de skill/patterns.md, TreeSerializer::to_tree): ' . count( $base ) . ' secciones, ' . $cnt( $base ) . " nodos\n";
	// sections: 0 Hero, 1 Features, 2 Testimonial, 3 Call to action, 4 FAQ

	$t = $base; $h = &at( $t, array( 0, 0, 0, 0 ) ); $old = json_encode( $h['attrs'] ); echo "hero heading attrs: " . substr( $old, 0, 160 ) . "\n"; unset( $h );
	$t = $base; $h = &at( $t, array( 0, 0, 0, 0 ) ); set_path( $h, 'title.innerContent.desktop.value', 'Sitios web que venden mientras duermes' ); unset( $h );
	run( 'R1. titular del Hero reescrito', $base, $t );

	$t = $base; remove_at( $t, array( 2 ) );
	run( 'R2. sección «Testimonial» eliminada', $base, $t );

	$t = $base; insert_at( $t, array(), 2, section_node( 'Logos', array( array( 'name' => 'divi/row', 'attrs' => array(), 'children' => array( array( 'name' => 'divi/column', 'attrs' => array(), 'children' => array( text_node( '<p>Confían en nosotros</p>' ) ) ) ) ) ) ) );
	run( 'R3. sección nueva entre Features y Testimonial', $base, $t );

	$t = $base; $f = remove_at( $t, array( 4 ) ); insert_at( $t, array(), 1, $f );
	run( 'R4. FAQ sube a la posición 2 (reorden)', $base, $t );

	$t = $base; $s = &at( $t, array( 0 ) ); set_path( $s, 'module.decoration.background.desktop.value.color', '#0b1f3a' ); unset( $s );
	$b = &at( $t, array( 3, 0, 0, 1 ) ); echo "CTA node 3.0.0.1 = {$b['name']}\n"; unset( $b );
	run( 'R5. color de fondo del Hero', $base, $t );

	$t = $base; $m = remove_at( $t, array( 1, 0, 0, 0 ) ); insert_at( $t, array( 0, 0, 0 ), 2, $m );
	run( 'R6. primer elemento de Features movido al Hero', $base, $t );

	$t = $base; $h = &at( $t, array( 0, 0, 0, 0 ) ); set_path( $h, 'title.innerContent.desktop.value', 'Otro titular' ); unset( $h ); remove_at( $t, array( 2 ) ); insert_at( $t, array(), 0, section_node( 'Aviso', array() ) );
	run( 'R7. varios cambios a la vez: aviso nuevo arriba + titular + sin testimonio', $base, $t );
}
