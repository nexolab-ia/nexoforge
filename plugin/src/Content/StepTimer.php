<?php

namespace NexoForge\Content;

/**
 * Test/benchmark seam: records how long each step of create-content / update-content takes
 * (hrtime, nanoseconds). Off by default: measure() then only calls the callback, nothing is
 * stored or logged. bin/bench-content.sh turns it on; production code never does.
 */
final class StepTimer {

	/** @var array<string,int>|null Accumulated nanoseconds per step; null while disabled. */
	private static ?array $steps = null;

	/** Starts recording (and clears earlier measurements). */
	public static function enable(): void {
		self::$steps = array();
	}

	/**
	 * Stops recording.
	 *
	 * @return array<string,int> Nanoseconds per step since enable().
	 */
	public static function disable(): array {
		$steps       = self::$steps ?? array();
		self::$steps = null;
		return $steps;
	}

	/**
	 * Runs $step and, while enabled, adds its duration to $name (a step may run more than once).
	 *
	 * @template T
	 * @param callable():T $step
	 * @return T
	 */
	public static function measure( string $name, callable $step ) {
		if ( null === self::$steps ) {
			return $step();
		}
		$start = hrtime( true );
		try {
			return $step();
		} finally {
			self::$steps[ $name ] = ( self::$steps[ $name ] ?? 0 ) + ( hrtime( true ) - $start );
		}
	}
}
