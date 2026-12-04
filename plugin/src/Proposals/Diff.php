<?php

namespace NexoForge\Proposals;

use NexoForge\Content\Posts;
use NexoForge\Content\TreeSerializer;
use NexoForge\Divi\Gateway;
use WP_Post;

/**
 * Change summary of a proposal: what differs between two content trees (TreeSerializer::to_tree()
 * shape: [{name, attrs, children}, ...]), as a structured list the admin UI and the AI can read.
 *
 * Matching is a hierarchical alignment of sibling lists (spike: docs/spike-proposal-preview.md §4):
 *  1. exact: longest common subsequence over subtree hashes, so identical subtrees are never reported;
 *  2. residual: inside each gap between exact anchors, nodes with the same module name are paired by
 *     a soft similarity (own attributes and children; an equal adminLabel is a strong hint);
 *  3. moves: what was removed in one place and added in another with an identical subtree (or a very
 *     similar text leaf) is reported as moved instead of removed + added.
 * Path matching and adminLabel matching were measured and fail on insertions, removals and reorders.
 *
 * Work is bounded deterministically (not by the clock): every similarity computation is counted
 * against MAX_WORK, the exact-anchor table and the pairing matrix have size caps, and past a cap the
 * affected siblings are paired by position. The result then says `approximate`: still a correct list
 * of differences, only less compact (a change may show as removed + added).
 *
 * The diff is on the tree (attributes), that is, what the AI changed; what it looks like is the preview's job.
 */
final class Diff {

	public const ADDED   = 'added';
	public const REMOVED = 'removed';
	public const CHANGED = 'changed';
	public const MOVED   = 'moved';

	/** Similarity work units per comparison: a node score costs 1, a text comparison costs TEXT_COST. */
	public const MAX_WORK = 20000;
	private const TEXT_COST = 5;
	/** Cells of the exact-anchor table (LCS) for one sibling list, after common prefix and suffix are trimmed. */
	private const MAX_LCS_CELLS = 250000;
	/** Old × new nodes of one gap that are scored pairwise; larger gaps are paired by position. */
	private const MAX_GAP_PAIRS = 2500;
	/** Removed × added nodes compared for a moved-and-edited text leaf. */
	private const MAX_MOVE_PAIRS = 10000;
	/** Bytes of a text compared by similarity. */
	private const MAX_COMPARED_TEXT = 300;
	/** Characters of a before/after excerpt and of the text shown in a label. */
	private const EXCERPT        = 80;
	private const LABEL_EXCERPT  = 28;
	/** Entries and attribute changes per entry kept by summarize() (the AI's compact view). */
	public const SUMMARY_ENTRIES = 30;
	public const SUMMARY_CHANGES = 8;

	private const LABEL_KEY = 'module.meta.adminLabel.desktop.value';

	/** @var list<array<string,mixed>> */
	private array $out = array();
	/** @var list<array<string,mixed>> */
	private array $removed = array();
	/** @var list<array<string,mixed>> */
	private array $added = array();
	private int $seq         = 0;
	private int $work        = 0;
	private bool $approximate = false;

	/**
	 * @param array<int,mixed> $old Current tree.
	 * @param array<int,mixed> $new Proposed tree.
	 * @return array{entries:list<array<string,mixed>>,approximate:bool}
	 */
	public function compare( array $old, array $new ): array {
		$this->out         = array();
		$this->removed     = array();
		$this->added       = array();
		$this->work        = 0;
		$this->approximate = false;

		$this->seq = 0;
		$o         = $this->wrap_list( $old, array() );
		$this->seq = 0;
		$n         = $this->wrap_list( $new, array() );
		$this->align( $o, $n );
		$this->moves();

		foreach ( $this->removed as $node ) {
			$this->out[] = $this->entry( self::REMOVED, $node );
		}
		foreach ( $this->added as $node ) {
			$this->out[] = $this->entry( self::ADDED, $node );
		}
		// Document order of the proposed tree; removals (no place there) follow in the order of the current one.
		usort( $this->out, static fn( $x, $y ) => array( self::REMOVED === $x['kind'] ? 1 : 0, $x['ord'] ) <=> array( self::REMOVED === $y['kind'] ? 1 : 0, $y['ord'] ) );
		$entries = array_map(
			static function ( array $e ): array {
				unset( $e['ord'] );
				return $e;
			},
			$this->out
		);
		return array( 'entries' => $entries, 'approximate' => $this->approximate );
	}

	/** Similarity work the last compare() spent (never above MAX_WORK by more than one step). */
	public function work(): int {
		return $this->work;
	}

	/**
	 * The compact view: counts per kind, the first SUMMARY_ENTRIES entries (each with at most
	 * SUMMARY_CHANGES attribute changes) and how many were left out.
	 *
	 * @param array<int,mixed> $old
	 * @param array<int,mixed> $new
	 * @return array{counts:array<string,int>,changes:list<array<string,mixed>>,omitted:int,approximate:bool}
	 */
	public static function summarize( array $old, array $new ): array {
		$result = ( new self() )->compare( $old, $new );
		$counts = array_fill_keys( array( self::ADDED, self::REMOVED, self::CHANGED, self::MOVED ), 0 );
		foreach ( $result['entries'] as $entry ) {
			++$counts[ $entry['kind'] ];
		}
		$shown = array_slice( $result['entries'], 0, self::SUMMARY_ENTRIES );
		foreach ( $shown as $i => $entry ) {
			if ( isset( $entry['changes'] ) && count( $entry['changes'] ) > self::SUMMARY_CHANGES ) {
				$shown[ $i ]['changes_omitted'] = count( $entry['changes'] ) - self::SUMMARY_CHANGES;
				$shown[ $i ]['changes']         = array_slice( $entry['changes'], 0, self::SUMMARY_CHANGES );
			}
		}
		return array(
			'counts'      => $counts,
			'changes'     => $shown,
			'omitted'     => max( 0, count( $result['entries'] ) - self::SUMMARY_ENTRIES ),
			'approximate' => $result['approximate'],
		);
	}

	/**
	 * The change summary of a proposal against the content it would replace: the target's current
	 * tree (a new page starts empty) versus the proposed one. Null when the proposal carries no
	 * content (a deletion, or an update of only the title or status).
	 *
	 * @return array{counts:array<string,int>,changes:list<array<string,mixed>>,omitted:int,approximate:bool,base_is_divi5:bool}|null
	 */
	public static function for_proposal( WP_Post $proposal ): ?array {
		$data = ( new Proposals() )->data( $proposal );
		if ( Proposals::DELETE === $data['operation'] || ! str_contains( $proposal->post_content, Posts::DIVI5_MARKER ) ) {
			return null;
		}
		$version = ( new Gateway() )->version();
		$target  = $data['target'] > 0 ? get_post( $data['target'] ) : null;
		$divi5   = $target && str_contains( $target->post_content, Posts::DIVI5_MARKER );
		$old     = $divi5 ? TreeSerializer::to_tree( $target->post_content, $version ) : array();
		$summary = self::summarize( $old, TreeSerializer::to_tree( $proposal->post_content, $version ) );
		return $summary + array( 'base_is_divi5' => ! $target || $divi5 );
	}

	/**
	 * Human-readable rendering of compare()['entries'], one line per entry, translated.
	 *
	 * @param list<array<string,mixed>> $entries
	 */
	public static function render( array $entries ): string {
		if ( array() === $entries ) {
			return __( 'No changes.', 'nexoforge' );
		}
		$lines = array();
		foreach ( $entries as $entry ) {
			$lines[] = self::render_entry( $entry );
		}
		return implode( "\n", $lines );
	}

	/** @param array<string,mixed> $e */
	private static function render_entry( array $e ): string {
		$details = array();
		foreach ( (array) ( $e['changes'] ?? array() ) as $change ) {
			$before = $change['before'];
			$after  = $change['after'];
			if ( null === $before ) {
				/* translators: 1: attribute (for example "text" or "background color"), 2: the new value. */
				$details[] = sprintf( __( '%1$s added: “%2$s”', 'nexoforge' ), $change['attribute'], $after );
			} elseif ( null === $after ) {
				/* translators: 1: attribute (for example "text" or "background color"), 2: the previous value. */
				$details[] = sprintf( __( '%1$s removed (was “%2$s”)', 'nexoforge' ), $change['attribute'], $before );
			} else {
				/* translators: 1: attribute (for example "text" or "background color"), 2: previous value, 3: new value. */
				$details[] = sprintf( __( '%1$s changed from “%2$s” to “%3$s”', 'nexoforge' ), $change['attribute'], $before, $after );
			}
		}
		$tail   = array() === $details ? '' : ' — ' . implode( '; ', $details );
		$parent = '' === ( $e['parent'] ?? '' ) ? __( 'the page root', 'nexoforge' ) : $e['parent'];
		switch ( $e['kind'] ) {
			case self::ADDED:
				/* translators: 1: module (for example “Button” or “Section with 3 modules inside”), 2: where it was added, 3: position. */
				return sprintf( __( 'Added: %1$s in %2$s (position %3$d)', 'nexoforge' ), $e['label'], $parent, $e['position'] );
			case self::REMOVED:
				/* translators: 1: module, 2: where it was, 3: position it had. */
				return sprintf( __( 'Removed: %1$s from %2$s (position %3$d)', 'nexoforge' ), $e['label'], $parent, $e['position'] );
			case self::MOVED:
				$from = '' === $e['from']['parent'] ? __( 'the page root', 'nexoforge' ) : $e['from']['parent'];
				if ( $from === $parent ) {
					/* translators: 1: module path, 2: previous position, 3: new position. */
					return sprintf( __( 'Moved: %1$s from position %2$d to %3$d', 'nexoforge' ), $e['path'], $e['from']['position'], $e['position'] ) . $tail;
				}
				/* translators: 1: module path, 2: previous place, 3: previous position, 4: new place, 5: new position. */
				return sprintf( __( 'Moved: %1$s from %2$s (position %3$d) to %4$s (position %5$d)', 'nexoforge' ), $e['path'], $from, $e['from']['position'], $parent, $e['position'] ) . $tail;
		}
		/* translators: 1: module path, 2: what changed. */
		return sprintf( __( 'Changed: %1$s — %2$s', 'nexoforge' ), $e['path'], implode( '; ', $details ) );
	}

	/* ---------- wrapping: hashes, labels, positions ---------- */

	/**
	 * @param array<int,mixed> $nodes
	 * @param list<string>     $trail Labels of the ancestors.
	 * @return list<array<string,mixed>>
	 */
	private function wrap_list( array $nodes, array $trail ): array {
		$counter = array();
		$wrapped = array();
		foreach ( array_values( $nodes ) as $i => $node ) {
			$node = (array) $node;
			$name = (string) ( $node['name'] ?? '' );
			$counter[ $name ] = ( $counter[ $name ] ?? 0 ) + 1;
			$attrs = $node['attrs'] ?? array();
			$flat  = array();
			$this->flatten( is_array( $attrs ) || is_object( $attrs ) ? (array) $attrs : array(), '', $flat );
			$label = $flat[ self::LABEL_KEY ] ?? '';
			$text  = $this->leaf_text( $flat );
			$human = $this->module_name( $name ) . ' ' . $counter[ $name ] . ( '' !== $label ? ' “' . $label . '”' : ( '' !== $text ? ' “' . $this->cut( $text, self::LABEL_EXCERPT ) . '”' : '' ) );
			$mine  = array_merge( $trail, array( $human ) );
			$kids  = $this->wrap_list( (array) ( $node['children'] ?? array() ), $mine );
			$self  = md5( $name . wp_json_encode( $this->ksorted( $flat ) ) );
			$wrapped[] = array(
				'name'  => $name,
				'flat'  => $flat,
				'label' => $label,
				'text'  => $text,
				'kids'  => $kids,
				'hash'  => md5( $self . implode( '', array_column( $kids, 'hash' ) ) ),
				'idx'   => $i,
				'trail' => $mine,
				'ord'   => ++$this->seq,
			);
		}
		return $wrapped;
	}

	/* ---------- alignment ---------- */

	/**
	 * @param list<array<string,mixed>> $o
	 * @param list<array<string,mixed>> $n
	 */
	private function align( array $o, array $n ): void {
		$anchors = $this->anchors( array_column( $o, 'hash' ), array_column( $n, 'hash' ) );
		$io      = 0;
		$in      = 0;
		$anchors[] = array( count( $o ), count( $n ) );
		foreach ( $anchors as list( $ao, $an ) ) {
			$this->gap( array_slice( $o, $io, $ao - $io, true ), array_slice( $n, $in, $an - $in, true ) );
			$io = $ao + 1;
			$in = $an + 1;
		}
	}

	/**
	 * @param list<array<string,mixed>> $go
	 * @param list<array<string,mixed>> $gn
	 */
	private function gap( array $go, array $gn ): void {
		$pairs = array();
		if ( array() !== $go && array() !== $gn ) {
			if ( count( $go ) * count( $gn ) > self::MAX_GAP_PAIRS || $this->work >= self::MAX_WORK ) {
				$this->approximate = true;
				$pairs             = $this->positional( $go, $gn );
			} else {
				$pairs = $this->scored( $go, $gn );
			}
		}
		$po = array();
		$pn = array();
		foreach ( $pairs as list( $i, $j ) ) {
			$po[ $i ] = $pn[ $j ] = true;
			$this->pair( $go[ $i ], $gn[ $j ] );
		}
		foreach ( $go as $i => $node ) {
			if ( ! isset( $po[ $i ] ) ) {
				$this->removed[] = $node;
			}
		}
		foreach ( $gn as $j => $node ) {
			if ( ! isset( $pn[ $j ] ) ) {
				$this->added[] = $node;
			}
		}
	}

	/**
	 * Pairs by position: the k-th node of each side when both are the same module.
	 *
	 * @param array<int,array<string,mixed>> $go
	 * @param array<int,array<string,mixed>> $gn
	 * @return list<array{0:int,1:int}>
	 */
	private function positional( array $go, array $gn ): array {
		$pairs = array();
		$ko    = array_keys( $go );
		$kn    = array_keys( $gn );
		foreach ( $ko as $k => $i ) {
			if ( isset( $kn[ $k ] ) && $go[ $i ]['name'] === $gn[ $kn[ $k ] ]['name'] ) {
				$pairs[] = array( $i, $kn[ $k ] );
			}
		}
		return $pairs;
	}

	/**
	 * Pairs same-module nodes by similarity (best first, at least 0.5); what is left over is paired in order
	 * when both sides have the same number of leftovers of the same modules (edited in place).
	 *
	 * @param array<int,array<string,mixed>> $go
	 * @param array<int,array<string,mixed>> $gn
	 * @return list<array{0:int,1:int}>
	 */
	private function scored( array $go, array $gn ): array {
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
		$taken_o = array();
		$taken_n = array();
		$pairs   = array();
		foreach ( $scores as list( , $i, $j ) ) {
			if ( ! isset( $taken_o[ $i ] ) && ! isset( $taken_n[ $j ] ) ) {
				$taken_o[ $i ] = $taken_n[ $j ] = true;
				$pairs[]       = array( $i, $j );
			}
		}
		$left_o = array_values( array_filter( array_keys( $go ), static fn( $i ) => ! isset( $taken_o[ $i ] ) ) );
		$left_n = array_values( array_filter( array_keys( $gn ), static fn( $j ) => ! isset( $taken_n[ $j ] ) ) );
		if ( array() !== $left_o && count( $left_o ) === count( $left_n ) ) {
			$same = true;
			foreach ( $left_o as $k => $i ) {
				$same = $same && $go[ $i ]['name'] === $gn[ $left_n[ $k ] ]['name'];
			}
			if ( $same ) {
				foreach ( $left_o as $k => $i ) {
					$pairs[] = array( $i, $left_n[ $k ] );
				}
			}
		}
		return $pairs;
	}

	/**
	 * Soft similarity 0..1 of two nodes with the same module name: own attributes (30%) and the best
	 * matches among the children (70%). Every call is counted; once the budget is spent only identical
	 * subtrees match.
	 *
	 * @param array<string,mixed> $a
	 * @param array<string,mixed> $b
	 */
	private function score( array $a, array $b ): float {
		if ( $a['hash'] === $b['hash'] ) {
			return 1.0;
		}
		if ( $this->work >= self::MAX_WORK ) {
			$this->approximate = true;
			return 0.0;
		}
		++$this->work;
		$own = $this->attr_similarity( $a['flat'], $b['flat'] );
		if ( '' !== $a['label'] && $a['label'] === $b['label'] ) {
			$own = max( $own, 0.9 );
		}
		if ( ! $a['kids'] && ! $b['kids'] ) {
			return $own;
		}
		$total = 0.0;
		$taken = array();
		foreach ( $a['kids'] as $x ) {
			$best = 0.0;
			$at   = null;
			foreach ( $b['kids'] as $j => $y ) {
				if ( isset( $taken[ $j ] ) || $x['name'] !== $y['name'] ) {
					continue;
				}
				$s = $this->score( $x, $y );
				if ( $s > $best ) {
					$best = $s;
					$at   = $j;
				}
			}
			if ( null !== $at ) {
				$taken[ $at ] = true;
				$total       += $best;
			}
		}
		return 0.3 * $own + 0.7 * ( $total / max( count( $a['kids'] ), count( $b['kids'] ) ) );
	}

	/**
	 * @param array<string,string> $x
	 * @param array<string,string> $y
	 */
	private function attr_similarity( array $x, array $y ): float {
		unset( $x[ self::LABEL_KEY ], $y[ self::LABEL_KEY ] );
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
					$this->work += self::TEXT_COST;
					similar_text( substr( wp_strip_all_tags( $x[ $k ] ), 0, self::MAX_COMPARED_TEXT ), substr( wp_strip_all_tags( $y[ $k ] ), 0, self::MAX_COMPARED_TEXT ), $pct );
					$sum += $pct / 100;
				}
			}
		}
		return $sum / count( $keys );
	}

	/**
	 * Exact anchors: index pairs of a longest common subsequence of the hashes, after the common
	 * prefix and suffix (the usual case: one edit in a long list) are taken off. A middle too big for
	 * the table has no anchors and is paired by position.
	 *
	 * @param list<string> $a
	 * @param list<string> $b
	 * @return list<array{0:int,1:int}>
	 */
	private function anchors( array $a, array $b ): array {
		$n      = count( $a );
		$m      = count( $b );
		$prefix = 0;
		while ( $prefix < $n && $prefix < $m && $a[ $prefix ] === $b[ $prefix ] ) {
			++$prefix;
		}
		$suffix = 0;
		while ( $suffix < $n - $prefix && $suffix < $m - $prefix && $a[ $n - 1 - $suffix ] === $b[ $m - 1 - $suffix ] ) {
			++$suffix;
		}
		$out = array();
		for ( $k = 0; $k < $prefix; $k++ ) {
			$out[] = array( $k, $k );
		}
		$mid_a = array_slice( $a, $prefix, $n - $prefix - $suffix );
		$mid_b = array_slice( $b, $prefix, $m - $prefix - $suffix );
		if ( count( $mid_a ) * count( $mid_b ) > self::MAX_LCS_CELLS ) {
			$this->approximate = true;
		} else {
			foreach ( $this->lcs( $mid_a, $mid_b ) as list( $i, $j ) ) {
				$out[] = array( $prefix + $i, $prefix + $j );
			}
		}
		for ( $k = $suffix; $k > 0; $k-- ) {
			$out[] = array( $n - $k, $m - $k );
		}
		return $out;
	}

	/**
	 * @param list<string> $a
	 * @param list<string> $b
	 * @return list<array{0:int,1:int}>
	 */
	private function lcs( array $a, array $b ): array {
		$n = count( $a );
		$m = count( $b );
		if ( 0 === $n || 0 === $m ) {
			return array();
		}
		$t = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$t[ $i ][ $j ] = $a[ $i ] === $b[ $j ] ? $t[ $i + 1 ][ $j + 1 ] + 1 : max( $t[ $i + 1 ][ $j ], $t[ $i ][ $j + 1 ] );
			}
		}
		$out = array();
		$i   = 0;
		$j   = 0;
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

	/* ---------- pairing = "same module, maybe edited" ---------- */

	/**
	 * @param array<string,mixed> $a
	 * @param array<string,mixed> $b
	 */
	private function pair( array $a, array $b ): void {
		$changes = $this->attr_changes( $a, $b );
		if ( $changes ) {
			$entry            = $this->entry( self::CHANGED, $b );
			$entry['changes'] = $changes;
			$this->out[]      = $entry;
		}
		$this->align( $a['kids'], $b['kids'] );
	}

	/**
	 * @param array<string,mixed> $a
	 * @param array<string,mixed> $b
	 * @return list<array{attribute:string,key:string,before:?string,after:?string}>
	 */
	private function attr_changes( array $a, array $b ): array {
		$out  = array();
		$keys = array_unique( array_merge( array_keys( $a['flat'] ), array_keys( $b['flat'] ) ) );
		sort( $keys );
		foreach ( $keys as $k ) {
			$x = $a['flat'][ $k ] ?? null;
			$y = $b['flat'][ $k ] ?? null;
			if ( $x !== $y ) {
				$out[] = array(
					'attribute' => $this->attr_label( $k ),
					'key'       => $k,
					'before'    => null === $x ? null : $this->value( $x ),
					'after'     => null === $y ? null : $this->value( $y ),
				);
			}
		}
		return $out;
	}

	/* ---------- moves ---------- */

	private function moves(): void {
		$by_hash = array();
		foreach ( $this->added as $k => $node ) {
			$by_hash[ $node['hash'] ][] = $k;
		}
		$leaf_pairs = count( $this->removed ) * count( $this->added ) <= self::MAX_MOVE_PAIRS;
		if ( ! $leaf_pairs ) {
			$this->approximate = true;
		}
		$still_removed = array();
		$added         = $this->added;
		foreach ( $this->removed as $r ) {
			$match = null;
			while ( ! empty( $by_hash[ $r['hash'] ] ) ) { // identical subtree
				$k = array_shift( $by_hash[ $r['hash'] ] );
				if ( isset( $added[ $k ] ) ) {
					$match = $k;
					break;
				}
			}
			if ( null === $match && $leaf_pairs && ! $r['kids'] && '' !== $r['text'] ) { // moved and edited text leaf
				$best = 0.8;
				foreach ( $added as $k => $a ) {
					if ( $a['name'] === $r['name'] && ! $a['kids'] ) {
						$s = $this->score( $r, $a );
						if ( $s >= $best ) {
							$best  = $s;
							$match = $k;
						}
					}
				}
			}
			if ( null === $match ) {
				$still_removed[] = $r;
				continue;
			}
			$a = $added[ $match ];
			unset( $added[ $match ] );
			$entry         = $this->entry( self::MOVED, $a );
			$entry['from'] = array( 'parent' => $this->parent_path( $r ), 'position' => $r['idx'] + 1 );
			$changes       = $this->attr_changes( $r, $a );
			if ( $changes ) {
				$entry['changes'] = $changes;
			}
			$this->out[] = $entry;
		}
		$this->removed = $still_removed;
		$this->added   = array_values( $added );
	}

	/* ---------- entries and labels ---------- */

	/**
	 * @param array<string,mixed> $node
	 * @return array<string,mixed>
	 */
	private function entry( string $kind, array $node ): array {
		$entry = array(
			'kind'     => $kind,
			'module'   => $node['name'],
			'path'     => implode( ' › ', $node['trail'] ),
			'parent'   => $this->parent_path( $node ),
			'position' => $node['idx'] + 1,
			'ord'      => $node['ord'],
		);
		if ( self::ADDED === $kind || self::REMOVED === $kind ) {
			$entry['label'] = $this->describe( $node );
		}
		return $entry;
	}

	/** @param array<string,mixed> $node */
	private function parent_path( array $node ): string {
		return implode( ' › ', array_slice( $node['trail'], 0, -1 ) );
	}

	/** @param array<string,mixed> $n */
	private function describe( array $n ): string {
		$extra = '' !== $n['label'] ? ' “' . $n['label'] . '”' : ( '' !== $n['text'] ? ' “' . $this->cut( $n['text'], 40 ) . '”' : '' );
		$inner = $this->count( $n ) - 1;
		$base  = $this->module_name( $n['name'] ) . $extra;
		if ( $inner > 0 ) {
			/* translators: 1: module (for example "Section “Hero”"), 2: number of modules inside it. */
			return sprintf( _n( '%1$s with %2$d module inside', '%1$s with %2$d modules inside', $inner, 'nexoforge' ), $base, $inner );
		}
		return $base;
	}

	/** @param array<string,mixed> $n */
	private function count( array $n ): int {
		return 1 + array_sum( array_map( fn( $k ) => $this->count( $k ), $n['kids'] ) );
	}

	private function module_name( string $name ): string {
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
	 * Human label of an attribute path, from its meaning ("text", "background color"…), else its last parts.
	 */
	private function attr_label( string $path ): string {
		$suffix = '';
		if ( preg_match( '/\.(tablet|phone)\./', $path, $m ) ) {
			$suffix = 'phone' === $m[1] ? ' ' . __( '(mobile)', 'nexoforge' ) : ' ' . __( '(tablet)', 'nexoforge' );
		}
		if ( str_contains( $path, '.hover.' ) ) {
			$suffix .= ' ' . __( '(hover)', 'nexoforge' );
		}
		if ( str_contains( $path, 'adminLabel' ) ) {
			return __( 'label', 'nexoforge' ) . $suffix;
		}
		if ( preg_match( '/background.*\.color$/', $path ) ) {
			return __( 'background color', 'nexoforge' ) . $suffix;
		}
		if ( preg_match( '/background.*\.image/', $path ) ) {
			return __( 'background image', 'nexoforge' ) . $suffix;
		}
		if ( preg_match( '/spacing.*padding\.(\w+)$/', $path, $m ) ) {
			/* translators: %s: side (top, right, bottom or left). */
			return sprintf( __( 'padding (%s)', 'nexoforge' ), $this->side( $m[1] ) ) . $suffix;
		}
		if ( preg_match( '/spacing.*margin\.(\w+)$/', $path, $m ) ) {
			/* translators: %s: side (top, right, bottom or left). */
			return sprintf( __( 'margin (%s)', 'nexoforge' ), $this->side( $m[1] ) ) . $suffix;
		}
		if ( preg_match( '/button.*\.text$/', $path ) ) {
			return __( 'button text', 'nexoforge' ) . $suffix;
		}
		if ( preg_match( '/linkUrl$|\.url$/', $path ) ) {
			return __( 'link', 'nexoforge' ) . $suffix;
		}
		if ( preg_match( '/innerContent\.\w+\.value$/', $path ) ) {
			return __( 'text', 'nexoforge' ) . $suffix;
		}
		if ( preg_match( '/columnStructure|flexColumnStructure|\.type\.|flexType/', $path ) ) {
			return __( 'structure', 'nexoforge' ) . $suffix;
		}
		if ( preg_match( '/font.*size/i', $path ) ) {
			return __( 'font size', 'nexoforge' ) . $suffix;
		}
		if ( preg_match( '/\.color$/', $path ) ) {
			return __( 'color', 'nexoforge' ) . $suffix;
		}
		$parts = array_values( array_filter( explode( '.', $path ), static fn( $p ) => ! in_array( $p, array( 'desktop', 'value', 'tablet', 'phone', 'hover' ), true ) ) );
		return implode( ' › ', array_slice( $parts, -3 ) ) . $suffix;
	}

	private function side( string $side ): string {
		switch ( $side ) {
			case 'top':
				return __( 'top', 'nexoforge' );
			case 'right':
				return __( 'right', 'nexoforge' );
			case 'bottom':
				return __( 'bottom', 'nexoforge' );
			case 'left':
				return __( 'left', 'nexoforge' );
		}
		return $side;
	}

	/** A value as a short plain-text excerpt (the UI escapes it); a global variable is named. */
	private function value( string $v ): string {
		if ( preg_match( '/"name":"((?:gcid|gvid)-[a-z0-9-]+)"/', $v, $m ) ) {
			/* translators: %s: name of a Divi global color or variable. */
			return sprintf( __( 'global variable %s', 'nexoforge' ), $m[1] );
		}
		return $this->cut( $this->plain( $v ), self::EXCERPT );
	}

	private function plain( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	private function cut( string $s, int $n ): string {
		return mb_strlen( $s ) > $n ? mb_substr( $s, 0, $n - 1 ) . '…' : $s;
	}

	/**
	 * First human text of a module: its title, content or button text.
	 *
	 * @param array<string,string> $flat
	 */
	private function leaf_text( array $flat ): string {
		foreach ( $flat as $k => $v ) {
			if ( preg_match( '/(innerContent\.desktop\.value|\.text)$/', $k ) && ! str_contains( $k, 'url' ) && '' !== trim( wp_strip_all_tags( $v ) ) ) {
				return $this->plain( $v );
			}
		}
		return '';
	}

	/**
	 * @param array<mixed>         $a
	 * @param array<string,string> $out
	 */
	private function flatten( array $a, string $prefix, array &$out ): void {
		foreach ( $a as $k => $v ) {
			if ( 'builderVersion' === $k && '' === $prefix ) {
				continue;
			}
			$p = '' === $prefix ? (string) $k : $prefix . '.' . $k;
			if ( is_object( $v ) ) {
				$v = (array) $v;
			}
			if ( is_array( $v ) && ( ! array_is_list( $v ) || ! $v || is_array( $v[0] ?? null ) ) ) {
				$this->flatten( $v, $p, $out );
			} else {
				$out[ $p ] = is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE );
			}
		}
	}

	/**
	 * @param array<string,string> $a
	 * @return array<string,string>
	 */
	private function ksorted( array $a ): array {
		ksort( $a );
		return $a;
	}
}
