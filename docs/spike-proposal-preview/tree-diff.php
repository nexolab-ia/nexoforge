<?php
/**
 * THROWAWAY spike prototype (pure PHP, no WordPress): human-readable per-module diff of two Divi
 * trees as produced by TreeSerializer::to_tree() ([{name, attrs, children}, ...]).
 *
 * Matching = hierarchical alignment of sibling lists:
 *   1. exact: LCS over subtree hashes (identical subtrees are never reported),
 *   2. residual: inside each gap between exact anchors, pair nodes with the same module name by a
 *      soft similarity score (own attrs + children, adminLabel equality as strong hint),
 *      1:1 gaps of the same module are paired regardless of score (edit in place),
 *   3. moves: leftovers removed here / added there with an identical subtree (or a very similar
 *      leaf) are reported as "moved" instead of removed + added.
 * Strategy 'path' (index at each level) and 'label' (adminLabel, else index) are kept only to
 * show their failure modes.
 */
final class TreeDiff {

	private const NAMES = array(
		'section' => 'Sección', 'row' => 'Fila', 'column' => 'Columna', 'text' => 'Texto', 'button' => 'Botón',
		'heading' => 'Encabezado', 'blurb' => 'Blurb', 'image' => 'Imagen', 'testimonial' => 'Testimonio',
		'accordion' => 'Acordeón', 'accordion-item' => 'Elemento de acordeón', 'cta' => 'Llamada a la acción',
	);

	/** @var list<array<string,mixed>> */
	private array $out = array();
	/** @var list<array<string,mixed>> removed candidates (wrapped old nodes) */
	private array $removed = array();
	/** @var list<array<string,mixed>> added candidates (wrapped new nodes) */
	private array $added = array();
	private string $strategy;

	public function __construct( string $strategy = 'hybrid' ) {
		$this->strategy = $strategy;
	}

	/** @return list<array{kind:string,where:string,text:string}> */
	public function diff( array $old, array $new ): array {
		$this->out = $this->removed = $this->added = array();
		$o = $this->wrap_list( $old, array() );
		$n = $this->wrap_list( $new, array() );
		$this->align( $o, $n, 'raíz' );
		if ( 'hybrid' === $this->strategy ) {
			$this->moves();
		}
		foreach ( $this->removed as $r ) {
			$this->out[] = array( 'kind' => 'Eliminado', 'where' => $this->parent_path( $r['path'] ), 'text' => $this->describe( $r ) . ' (posición ' . ( $r['idx'] + 1 ) . ')', 'ord' => $r['ord'] );
		}
		foreach ( $this->added as $a ) {
			$this->out[] = array( 'kind' => 'Agregado', 'where' => $this->parent_path( $a['path'] ), 'text' => $this->describe( $a ) . ' (posición ' . ( $a['idx'] + 1 ) . ')', 'ord' => $a['ord'] );
		}
		usort( $this->out, static fn( $x, $y ) => $x['ord'] <=> $y['ord'] );
		return array_map( static fn( $e ) => array_intersect_key( $e, array_flip( array( 'kind', 'where', 'text' ) ) ), $this->out );
	}

	/** @param list<array<string,mixed>> $items */
	public static function render( array $items ): string {
		$lines = array();
		foreach ( $items as $i ) {
			$lines[] = sprintf( '  %-9s %s%s', $i['kind'], $i['where'], '' === $i['text'] ? '' : ': ' . $i['text'] );
		}
		return implode( "\n", $lines ) . ( $lines ? "\n" : "  (sin cambios)\n" );
	}

	/* ---------- wrapping: hashes, labels, positions ---------- */

	private int $seq = 0;

	/**
	 * @param array<int,mixed> $nodes
	 * @param list<string>     $trail human labels of the ancestors
	 * @return list<array<string,mixed>>
	 */
	private function wrap_list( array $nodes, array $trail ): array {
		$nodes   = array_values( $nodes );
		$counter = array();
		$wrapped = array();
		foreach ( $nodes as $i => $node ) {
			$name = (string) $node['name'];
			$counter[ $name ] = ( $counter[ $name ] ?? 0 ) + 1;
			$attrs  = is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array();
			$flat   = array();
			$this->flatten( $attrs, '', $flat );
			$label  = $flat['module.meta.adminLabel.desktop.value'] ?? '';
			$text   = $this->leaf_text( $flat );
			$short  = self::short_name( $name );
			$human  = $short . ' ' . $counter[ $name ] . ( '' !== $label ? " '" . $label . "'" : ( '' !== $text ? ' «' . $this->cut( $text, 28 ) . '»' : '' ) );
			$mytrail = array_merge( $trail, array( $human ) );
			$kids   = $this->wrap_list( (array) ( $node['children'] ?? array() ), $mytrail );
			$self   = md5( $name . json_encode( $this->ksorted( $flat ) ) );
			$wrapped[] = array(
				'name' => $name, 'flat' => $flat, 'label' => $label, 'text' => $text, 'kids' => $kids,
				'self' => $self, 'hash' => md5( $self . implode( '', array_column( $kids, 'hash' ) ) ),
				'idx' => $i, 'human' => $human, 'path' => implode( ' › ', $mytrail ), 'ord' => ++$this->seq,
			);
		}
		return $wrapped;
	}

	/* ---------- alignment ---------- */

	/**
	 * @param list<array<string,mixed>> $o
	 * @param list<array<string,mixed>> $n
	 */
	private function align( array $o, array $n, string $where ): void {
		if ( 'path' === $this->strategy || 'label' === $this->strategy ) {
			$this->align_positional( $o, $n );
			return;
		}
		// 1. exact anchors (LCS on subtree hashes)
		$anchors = $this->lcs( array_column( $o, 'hash' ), array_column( $n, 'hash' ) );
		$io = 0;
		$in = 0;
		$anchors[] = array( count( $o ), count( $n ) );
		foreach ( $anchors as [ $ao, $an ] ) {
			$this->gap( array_slice( $o, $io, $ao - $io ), array_slice( $n, $in, $an - $in ) );
			$io = $ao + 1;
			$in = $an + 1;
		}
	}

	/** Positional (path) and adminLabel-first strategies, for comparison only. */
	private function align_positional( array $o, array $n ): void {
		$used = array();
		foreach ( $o as $i => $a ) {
			$j = null;
			if ( 'label' === $this->strategy && '' !== $a['label'] ) {
				foreach ( $n as $k => $b ) {
					if ( ! isset( $used[ $k ] ) && $b['label'] === $a['label'] && $b['name'] === $a['name'] ) {
						$j = $k;
						break;
					}
				}
			}
			if ( null === $j && isset( $n[ $i ] ) && ! isset( $used[ $i ] ) ) {
				$j = $i;
			}
			if ( null === $j ) {
				$this->removed[] = $a;
				continue;
			}
			$used[ $j ] = true;
			$this->pair( $a, $n[ $j ] );
		}
		foreach ( $n as $k => $b ) {
			if ( ! isset( $used[ $k ] ) ) {
				$this->added[] = $b;
			}
		}
	}

	/**
	 * @param list<array<string,mixed>> $go
	 * @param list<array<string,mixed>> $gn
	 */
	private function gap( array $go, array $gn ): void {
		$pairs = array();
		$to    = array_keys( $go );
		$tn    = array_keys( $gn );
		// big gaps: positional (soft scoring is quadratic)
		if ( count( $go ) * count( $gn ) > 2500 ) {
			foreach ( $go as $i => $a ) {
				if ( isset( $gn[ $i ] ) && $gn[ $i ]['name'] === $a['name'] ) {
					$pairs[] = array( $i, $i );
				}
			}
		} else {
			$scores = array();
			foreach ( $go as $i => $a ) {
				foreach ( $gn as $j => $b ) {
					if ( $a['name'] === $b['name'] ) {
						$s = $this->score( $a, $b );
						if ( $s >= 0.5 ) {
							$scores[] = array( $s, $i, $j );
						}
					}
				}
			}
			usort( $scores, static fn( $x, $y ) => $y[0] <=> $x[0] );
			$tk_o = array();
			$tk_n = array();
			foreach ( $scores as [ $s, $i, $j ] ) {
				if ( ! isset( $tk_o[ $i ], $tk_n[ $j ] ) && ! isset( $tk_o[ $i ] ) && ! isset( $tk_n[ $j ] ) ) {
					$tk_o[ $i ] = $tk_n[ $j ] = true;
					$pairs[]    = array( $i, $j );
				}
			}
			// leftovers with the same module name and the same relative order: edit in place
			$lo = array_values( array_filter( $to, static fn( $i ) => ! isset( $tk_o[ $i ] ) ) );
			$ln = array_values( array_filter( $tn, static fn( $j ) => ! isset( $tk_n[ $j ] ) ) );
			if ( 1 === count( $lo ) && 1 === count( $ln ) && $go[ $lo[0] ]['name'] === $gn[ $ln[0] ]['name'] ) {
				$pairs[] = array( $lo[0], $ln[0] );
			}
		}
		$po = array();
		$pn = array();
		foreach ( $pairs as [ $i, $j ] ) {
			$po[ $i ] = $pn[ $j ] = true;
			$this->pair( $go[ $i ], $gn[ $j ] );
		}
		foreach ( $go as $i => $a ) {
			if ( ! isset( $po[ $i ] ) ) {
				$this->removed[] = $a;
			}
		}
		foreach ( $gn as $j => $b ) {
			if ( ! isset( $pn[ $j ] ) ) {
				$this->added[] = $b;
			}
		}
	}

	/** Soft similarity 0..1 of two nodes with the same module name. */
	private function score( array $a, array $b ): float {
		$own = $this->attr_similarity( $a['flat'], $b['flat'] );
		if ( '' !== $a['label'] && $a['label'] === $b['label'] ) {
			$own = max( $own, 0.9 );
		}
		if ( ! $a['kids'] && ! $b['kids'] ) {
			return $own;
		}
		// children: average best-match score of the larger side
		$ka = $a['kids'];
		$kb = $b['kids'];
		$tot = 0.0;
		$taken = array();
		foreach ( $ka as $x ) {
			$best = 0.0;
			$bj   = null;
			foreach ( $kb as $j => $y ) {
				if ( isset( $taken[ $j ] ) || $x['name'] !== $y['name'] ) {
					continue;
				}
				$s = $x['hash'] === $y['hash'] ? 1.0 : $this->score( $x, $y );
				if ( $s > $best ) {
					$best = $s;
					$bj   = $j;
				}
			}
			if ( null !== $bj ) {
				$taken[ $bj ] = true;
				$tot         += $best;
			}
		}
		$kids = $tot / max( count( $ka ), count( $kb ) );
		return 0.3 * $own + 0.7 * $kids;
	}

	/** @param array<string,string> $x @param array<string,string> $y */
	private function attr_similarity( array $x, array $y ): float {
		unset( $x['module.meta.adminLabel.desktop.value'], $y['module.meta.adminLabel.desktop.value'] );
		$keys = array_unique( array_merge( array_keys( $x ), array_keys( $y ) ) );
		if ( ! $keys ) {
			return 1.0;
		}
		$sum = 0.0;
		foreach ( $keys as $k ) {
			if ( isset( $x[ $k ], $y[ $k ] ) ) {
				if ( $x[ $k ] === $y[ $k ] ) {
					$sum += 1;
				} else {
					similar_text( strip_tags( $x[ $k ] ), strip_tags( $y[ $k ] ), $pct );
					$sum += $pct / 100;
				}
			}
		}
		return $sum / count( $keys );
	}

	/* ---------- pairing = "same module, maybe edited" ---------- */

	private function pair( array $a, array $b ): void {
		$details = $this->attr_changes( $a, $b );
		$where   = $b['path'] . ( $a['path'] !== $b['path'] ? '  (antes: ' . $a['path'] . ')' : '' );
		if ( $details ) {
			$this->out[] = array( 'kind' => 'Cambiado', 'where' => $b['path'], 'text' => implode( '; ', $details ), 'ord' => $b['ord'] );
		}
		$this->align( $a['kids'], $b['kids'], $b['path'] );
	}

	/** @return list<string> */
	private function attr_changes( array $a, array $b ): array {
		$out  = array();
		$keys = array_unique( array_merge( array_keys( $a['flat'] ), array_keys( $b['flat'] ) ) );
		sort( $keys );
		foreach ( $keys as $k ) {
			$x = $a['flat'][ $k ] ?? null;
			$y = $b['flat'][ $k ] ?? null;
			if ( $x === $y ) {
				continue;
			}
			$what = $this->attr_label( $k );
			if ( null === $x ) {
				$out[] = sprintf( 'se agregó %s: %s', $what, $this->val( $y ) );
			} elseif ( null === $y ) {
				$out[] = sprintf( 'se quitó %s (era %s)', $what, $this->val( $x ) );
			} else {
				$out[] = sprintf( '%s cambió de %s a %s', $what, $this->val( $x ), $this->val( $y ) );
			}
		}
		return $out;
	}

	/* ---------- moves ---------- */

	private function moves(): void {
		$still_removed = array();
		$added         = $this->added;
		foreach ( $this->removed as $r ) {
			$match = null;
			foreach ( $added as $k => $a ) {
				if ( $a['hash'] === $r['hash'] ) { // identical subtree
					$match = $k;
					break;
				}
			}
			if ( null === $match ) { // moved and edited leaf (text-like) with a very similar body
				foreach ( $added as $k => $a ) {
					if ( $a['name'] === $r['name'] && ! $r['kids'] && ! $a['kids'] && '' !== $r['text'] && $this->score( $r, $a ) >= 0.8 ) {
						$match = $k;
						break;
					}
				}
			}
			if ( null === $match ) {
				$still_removed[] = $r;
				continue;
			}
			$a = $added[ $match ];
			unset( $added[ $match ] );
			$edit = $r['hash'] === $a['hash'] ? '' : '; ' . implode( '; ', $this->attr_changes( $r, $a ) );
			$from = $this->parent_path( $r['path'] );
			$to   = $this->parent_path( $a['path'] );
			$move = $from === $to ? 'de la posición ' . ( $r['idx'] + 1 ) . ' a la ' . ( $a['idx'] + 1 ) : 'de ' . $from . ' (pos. ' . ( $r['idx'] + 1 ) . ') a ' . $to . ' (pos. ' . ( $a['idx'] + 1 ) . ')';
			$this->out[] = array( 'kind' => 'Movido', 'where' => $a['path'], 'text' => $move . $edit, 'ord' => $a['ord'] );
		}
		$this->removed = $still_removed;
		$this->added   = array_values( $added );
	}

	private function parent_path( string $path ): string {
		$p = explode( ' › ', $path );
		array_pop( $p );
		return $p ? implode( ' › ', $p ) : 'raíz';
	}

	/* ---------- helpers ---------- */

	private function describe( array $n ): string {
		$extra = '' !== $n['label'] ? " '" . $n['label'] . "'" : ( '' !== $n['text'] ? ' «' . $this->cut( $n['text'], 40 ) . '»' : '' );
		$cnt   = $this->count( $n ) - 1;
		return self::short_name( $n['name'] ) . $extra . ( $cnt > 0 ? " con $cnt módulos dentro" : '' );
	}

	private function count( array $n ): int {
		return 1 + array_sum( array_map( fn( $k ) => $this->count( $k ), $n['kids'] ) );
	}

	private static function short_name( string $name ): string {
		$s = preg_replace( '#^divi/#', '', $name );
		return self::NAMES[ $s ] ?? ucfirst( str_replace( '-', ' ', $s ) );
	}

	/** @param array<mixed> $a @param array<string,string> $out */
	private function flatten( array $a, string $prefix, array &$out ): void {
		foreach ( $a as $k => $v ) {
			$p = '' === $prefix ? (string) $k : $prefix . '.' . $k;
			if ( 'builderVersion' === $k && '' === $prefix ) {
				continue;
			}
			if ( is_array( $v ) && ( ! array_is_list( $v ) || ! $v || is_array( $v[0] ?? null ) ) ) {
				$this->flatten( $v, $p, $out );
			} else {
				$out[ $p ] = is_scalar( $v ) ? (string) $v : json_encode( $v, JSON_UNESCAPED_UNICODE );
			}
		}
	}

	/** First human text of a module: title / content / button text. */
	private function leaf_text( array $flat ): string {
		foreach ( $flat as $k => $v ) {
			if ( preg_match( '/(innerContent\.desktop\.value|\.text)$/', $k ) && '' !== trim( strip_tags( $v ) ) && ! str_contains( $k, 'url' ) ) {
				return trim( preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( $v ) ) ) );
			}
		}
		return '';
	}

	private function attr_label( string $path ): string {
		$bp = '';
		if ( preg_match( '/\.(tablet|phone)\./', $path, $m ) ) {
			$bp = ' (' . ( 'phone' === $m[1] ? 'móvil' : 'tablet' ) . ')';
		}
		if ( str_contains( $path, '.hover.' ) ) {
			$bp .= ' (hover)';
		}
		$map = array(
			'/adminLabel/'                   => 'etiqueta',
			'/background.*\.color$/'          => 'color de fondo',
			'/background.*\.image/'          => 'imagen de fondo',
			'/spacing.*padding\.(\w+)$/'     => 'espaciado interno ($1)',
			'/spacing.*margin\.(\w+)$/'      => 'margen ($1)',
			'/button.*\.text$/'              => 'texto del botón',
			'/linkUrl$|\.url$/'              => 'enlace',
			'/(title|content|heading)\.innerContent\.\w+\.value$/' => 'texto',
			'/innerContent\.\w+\.value$/'    => 'texto',
			'/columnStructure|flexColumnStructure|\.type\.|flexType/' => 'estructura',
			'/font.*size/i'                  => 'tamaño de fuente',
			'/\.color$/'                     => 'color',
		);
		foreach ( $map as $re => $label ) {
			if ( preg_match( $re, $path, $m ) ) {
				return preg_replace_callback( '/\$1/', static fn() => $m[1] ?? '', $label ) . $bp;
			}
		}
		$parts = array_values( array_filter( explode( '.', $path ), static fn( $p ) => ! in_array( $p, array( 'desktop', 'value', 'tablet', 'phone', 'hover' ), true ) ) );
		return implode( ' › ', array_slice( $parts, -3 ) ) . $bp;
	}

	private function val( ?string $v ): string {
		if ( null === $v ) {
			return '—';
		}
		if ( preg_match( '/"name":"(gcid-[a-z0-9-]+|gvid-[a-z0-9-]+)"/', $v, $m ) ) {
			return 'variable global ' . $m[1];
		}
		return '«' . $this->cut( trim( preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( $v ) ) ) ), 50 ) . '»';
	}

	private function cut( string $s, int $n ): string {
		return mb_strlen( $s ) > $n ? mb_substr( $s, 0, $n - 1 ) . '…' : $s;
	}

	/** @param array<string,string> $a @return array<string,string> */
	private function ksorted( array $a ): array {
		ksort( $a );
		return $a;
	}

	/** @return list<array{0:int,1:int}> index pairs of the longest common subsequence */
	private function lcs( array $a, array $b ): array {
		$n = count( $a );
		$m = count( $b );
		$t = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$t[ $i ][ $j ] = $a[ $i ] === $b[ $j ] ? $t[ $i + 1 ][ $j + 1 ] + 1 : max( $t[ $i + 1 ][ $j ], $t[ $i ][ $j + 1 ] );
			}
		}
		$out = array();
		$i = $j = 0;
		while ( $i < $n && $j < $m ) {
			if ( $a[ $i ] === $b[ $j ] ) {
				$out[] = array( $i, $j );
				++$i;
				++$j;
			} elseif ( $t[ $i + 1 ][ $j ] >= $t[ $i ][ $j + 1 ] ) {
				++$i;
			} else {
				++$j;
			}
		}
		return $out;
	}
}
