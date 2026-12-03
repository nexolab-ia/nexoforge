<?php
/**
 * Turns the JSON lines of content-bench.php (stdin) into a Markdown table: median / p90 in ms.
 * Plain PHP, no WordPress needed.
 */
$steps = array( 'setup', 'validate', 'unsafe_urls', 'sanitize', 'serialize', 'trial_render', 'snapshot', 'save' );
$cells = array();
while ( false !== ( $line = fgets( STDIN ) ) ) {
	$row = json_decode( trim( $line ), true );
	if ( ! is_array( $row ) ) {
		continue;
	}
	$key                       = $row['size'] . '|' . $row['op'];
	$cells[ $key ]['nodes']    = $row['nodes'];
	$cells[ $key ]['bytes']    = $row['bytes'];
	$cells[ $key ]['peak'][]   = $row['peak_mb'];
	$cells[ $key ]['total'][]  = $row['total_ns'];
	$known                     = 0;
	foreach ( $steps as $step ) {
		$ns                          = $row['steps_ns'][ $step ] ?? 0;
		$cells[ $key ][ $step ][]    = $ns;
		$known                      += $ns;
	}
	$cells[ $key ]['other'][] = $row['total_ns'] - $known;
}
if ( array() === $cells ) {
	fwrite( STDERR, "no benchmark data: stdin had no valid result lines (did every measure run fail?)\n" );
	exit( 1 );
}
function fmt_stat( array $v ): string {
	sort( $v );
	$n      = count( $v );
	$median = ( $v[ (int) floor( ( $n - 1 ) / 2 ) ] + $v[ (int) ceil( ( $n - 1 ) / 2 ) ] ) / 2;
	$p90    = $v[ min( $n - 1, (int) ceil( 0.9 * $n ) - 1 ) ];
	return number_format( $median / 1e6, 1 ) . ' / ' . number_format( $p90 / 1e6, 1 );
}
echo '| tree | op | nodes | markup KB | runs | total |';
foreach ( $steps as $step ) {
	echo " $step |";
}
echo " other |\n|---|---|---:|---:|---:|---:|" . str_repeat( '---:|', count( $steps ) + 1 ) . "\n";
foreach ( array( 'small', 'medium', 'large' ) as $size ) {
	foreach ( array( 'create', 'update', 'update-identical' ) as $op ) {
		$c = $cells[ "$size|$op" ] ?? null;
		if ( ! $c ) {
			continue;
		}
		printf( '| %s | %s | %d | %.0f | %d | %s |', $size, $op, $c['nodes'], $c['bytes'] / 1024, count( $c['total'] ), fmt_stat( $c['total'] ) );
		foreach ( $steps as $step ) {
			echo ' ' . fmt_stat( $c[ $step ] ) . ' |';
		}
		echo ' ' . fmt_stat( $c['other'] ) . " |\n";
	}
}
echo "\nms, median / p90 over the runs of each row. Peak memory (MB) of the largest run: " . max( array_merge( ...array_column( $cells, 'peak' ) ) ) . "\n";
