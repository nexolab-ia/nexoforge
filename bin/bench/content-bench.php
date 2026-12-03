<?php
/**
 * One step of the create-content / update-content benchmark (S12.1). Run by bin/bench-content.sh
 * through `wp eval-file` inside the stack; never shipped (the release zip is built from plugin/ only).
 *
 * Args: prepare | cleanup | measure SIZE OP   (SIZE: small|medium|large; OP: create|update|update-identical)
 *   prepare  creates the AI user if missing and remembers the state to restore.
 *   measure  runs ONE timed call in this process (like one MCP request: Divi keeps every render in
 *            memory, so repeating large renders in one process is not what a request does) after an
 *            untimed small create that warms autoloading and Divi's registries. Prints one JSON line.
 *   cleanup  deletes every page the benchmark made and restores what prepare changed.
 */

use NexoForge\Access\AiUser;
use NexoForge\Content\Abilities;
use NexoForge\Content\StepTimer;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

const NF_BENCH_STEPS = array( 'setup', 'validate', 'unsafe_urls', 'sanitize', 'serialize', 'trial_render', 'snapshot', 'save' );
const NF_BENCH_SIZES = array( 'small' => 10, 'medium' => 200, 'large' => 1900 );

/** @return list<array<string,mixed>> Sections taken from the skill's verified ```json tree examples. */
function nf_bench_pool(): array {
	$pool = array();
	foreach ( array( 'patterns.md', 'modules.md' ) as $file ) {
		$text = (string) file_get_contents( trailingslashit( NEXOFORGE_DIR ) . 'skill/' . $file );
		preg_match_all( '/^```json tree\n(.*?)\n```$/ms', $text, $m );
		foreach ( $m[1] as $json ) {
			$tree = json_decode( $json, true );
			if ( ! is_array( $tree ) ) {
				continue;
			}
			foreach ( $tree as $section ) {
				// Only sections made of the modules the benchmark is about.
				$names = nf_bench_names( $section );
				if ( array() === array_diff( $names, array( 'divi/section', 'divi/row', 'divi/column', 'divi/text', 'divi/heading', 'divi/image', 'divi/button' ) ) ) {
					$pool[] = $section;
				}
			}
		}
	}
	return $pool;
}

/** @return list<string> */
function nf_bench_names( array $node ): array {
	$names = array( (string) $node['name'] );
	foreach ( $node['children'] ?? array() as $child ) {
		$names = array_merge( $names, nf_bench_names( $child ) );
	}
	return $names;
}

function nf_bench_count( array $node ): int {
	return count( nf_bench_names( $node ) );
}

/** Tree with at most $target nodes made of whole pool sections (small: image + heading/text/button sections). */
function nf_bench_tree( array $pool, int $target, string $variant ): array {
	$tree  = array();
	$count = 0;
	$i     = 0;
	$stuck = 0;
	while ( $stuck < count( $pool ) ) {
		$section = $pool[ $i++ % count( $pool ) ];
		$size    = nf_bench_count( $section );
		if ( $count + $size > $target ) {
			++$stuck;
			continue;
		}
		$stuck   = 0;
		$tree[]  = $section;
		$count  += $size;
	}
	return nf_bench_vary( $tree, $variant );
}

/** Changes the first heading's text so the tree differs from the same tree built with another variant. */
function nf_bench_vary( array $tree, string $variant ): array {
	$done = false;
	$walk = static function ( array &$nodes ) use ( &$walk, &$done, $variant ): void {
		foreach ( $nodes as &$node ) {
			if ( ! $done && 'divi/heading' === $node['name'] ) {
				$node['attrs']['title']['innerContent']['desktop']['value'] = 'Variant ' . $variant;
				$done = true;
			}
			if ( ! empty( $node['children'] ) ) {
				$walk( $node['children'] );
			}
		}
	};
	$walk( $tree );
	return $tree;
}

const NF_BENCH_STATE = 'nexoforge_bench_state';
const NF_BENCH_TITLE = 'NexoForge bench';

/** Meta key on every page the benchmark creates: cleanup deletes by it, never by title. */
const NF_BENCH_META = '_nexoforge_bench';

/** Marks a page just created by create_content() as the benchmark's. */
function nf_bench_tag( $result ): void {
	if ( is_array( $result ) && isset( $result['id'] ) ) {
		update_post_meta( (int) $result['id'], NF_BENCH_META, '1' );
	}
}

function nf_bench_delete_pages(): void {
	$ids = get_posts(
		array(
			'post_type'   => 'page',
			'post_status' => 'any',
			'meta_key'    => NF_BENCH_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'  => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	);
	foreach ( $ids as $id ) {
		wp_delete_post( (int) $id, true ); // before_delete_post removes the snapshots.
	}
}

$mode = (string) ( $args[0] ?? '' );
$ai   = new AiUser();

if ( 'prepare' === $mode ) {
	// A saved state means an earlier run was killed before cleanup: keep that original, never overwrite it
	// with the benchmark's own settings. The next cleanup restores it.
	if ( is_array( get_option( NF_BENCH_STATE, null ) ) ) {
		fwrite( STDERR, "prepare: keeping the restore state of an earlier interrupted run.\n" );
	} else {
		$state = array(
			'had_user' => $ai->get_ai_user_id() > 0 && get_userdata( $ai->get_ai_user_id() ),
			'access'   => get_option( AiUser::ACCESS_OPTION, null ),
			'draft'    => get_option( AiUser::DRAFT_OPTION, null ),
		);
		update_option( NF_BENCH_STATE, $state, false );
	}
	$id = $ai->create_ai_user();
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, 'prepare failed: ' . $id->get_error_message() . "\n" );
		exit( 1 );
	}
	update_option( AiUser::ACCESS_OPTION, '1' );
	update_option( AiUser::DRAFT_OPTION, '0' );
	exit( 0 );
}

if ( 'cleanup' === $mode ) {
	nf_bench_delete_pages();
	$state = get_option( NF_BENCH_STATE, null );
	if ( is_array( $state ) ) {
		foreach ( array( AiUser::ACCESS_OPTION => $state['access'], AiUser::DRAFT_OPTION => $state['draft'] ) as $option => $value ) {
			null === $value ? delete_option( $option ) : update_option( $option, $value );
		}
		if ( ! $state['had_user'] ) {
			$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
			$ai->delete_ai_user( (int) ( $admin[0] ?? 1 ) );
		}
		delete_option( NF_BENCH_STATE );
	}
	exit( 0 );
}

if ( 'measure' !== $mode || ! isset( NF_BENCH_SIZES[ $args[1] ?? '' ] ) || ! in_array( $args[2] ?? '', array( 'create', 'update', 'update-identical' ), true ) ) {
	fwrite( STDERR, "usage: prepare | cleanup | measure SIZE OP\n" );
	exit( 2 );
}
list( , $size, $op ) = $args;

wp_set_current_user( $ai->get_ai_user_id() );
$pool      = nf_bench_pool();
$abilities = new Abilities();
$base      = nf_bench_tree( $pool, NF_BENCH_SIZES[ $size ], 'base' );
$nodes     = array_sum( array_map( 'nf_bench_count', $base ) );
$new       = static function ( array $tree ) use ( $abilities ) {
	$result = $abilities->create_content( array( 'type' => 'page', 'title' => NF_BENCH_TITLE, 'status' => 'draft', 'tree' => $tree ) );
	nf_bench_tag( $result );
	return $result;
};

$status = 0;
try {
	// Untimed warm-up: loads classes and Divi's module registry like any earlier request would.
	$warm = $new( nf_bench_tree( $pool, 10, 'warm' ) );
	if ( is_wp_error( $warm ) ) {
		throw new RuntimeException( 'warm-up failed: ' . $warm->get_error_message() );
	}
	if ( 'create' === $op ) {
		$call = static fn() => $abilities->create_content( array( 'type' => 'page', 'title' => NF_BENCH_TITLE, 'status' => 'draft', 'tree' => $base ) ); // Tagged after the timer stops.
	} else {
		$made = $new( $base ); // Untimed: the stored page.
		if ( is_wp_error( $made ) ) {
			throw new RuntimeException( 'setup create failed: ' . $made->get_error_message() );
		}
		$tree = 'update' === $op ? nf_bench_vary( $base, 'changed' ) : $base;
		$call = static fn() => $abilities->update_content( array( 'id' => $made['id'], 'title' => NF_BENCH_TITLE . ' 2', 'tree' => $tree ) );
	}
	StepTimer::enable();
	$start  = hrtime( true );
	$result = $call();
	$total  = hrtime( true ) - $start;
	$timed  = StepTimer::disable();
	nf_bench_tag( $result ); // Outside the timed region.
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( "$op $size failed: " . $result->get_error_code() . ' ' . substr( $result->get_error_message(), 0, 300 ) );
	}
	echo wp_json_encode(
		array(
			'size'      => $size,
			'op'        => $op,
			'nodes'     => $nodes,
			'bytes'     => strlen( (string) get_post_field( 'post_content', $result['id'] ) ),
			'total_ns'  => $total,
			'steps_ns'  => $timed,
			'peak_mb'   => round( memory_get_peak_usage( true ) / 1048576 ),
		)
	) . "\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, 'bench failed: ' . $e->getMessage() . "\n" );
	$status = 1;
} finally {
	StepTimer::disable();
	nf_bench_delete_pages();
}
exit( $status );
