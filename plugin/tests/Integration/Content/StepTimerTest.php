<?php

namespace NexoForge\Tests\Integration\Content;

use NexoForge\Content\StepTimer;
use WP_UnitTestCase;

/** S12.1: the benchmark seam records only while enabled and never changes what a step returns. */
final class StepTimerTest extends WP_UnitTestCase {

	public function tear_down(): void {
		StepTimer::disable();
		parent::tear_down();
	}

	public function test_it_records_nothing_by_default_and_returns_the_step_result(): void {
		$this->assertSame( 42, StepTimer::measure( 'x', static fn() => 42 ) );
		$this->assertSame( array(), StepTimer::disable() );
	}

	public function test_it_accumulates_per_step_while_enabled_and_stops_after_disable(): void {
		StepTimer::enable();
		StepTimer::measure( 'a', static fn() => usleep( 1000 ) );
		StepTimer::measure( 'a', static fn() => usleep( 1000 ) );
		StepTimer::measure( 'b', static fn() => null );
		$steps = StepTimer::disable();

		$this->assertSame( array( 'a', 'b' ), array_keys( $steps ) );
		$this->assertGreaterThanOrEqual( 2000000, $steps['a'] );
		$this->assertSame( array(), StepTimer::disable() );
		StepTimer::measure( 'c', static fn() => null );
		$this->assertSame( array(), StepTimer::disable() );
	}

	public function test_it_records_a_step_that_throws_and_rethrows(): void {
		StepTimer::enable();
		try {
			StepTimer::measure( 'boom', static function () {
				throw new \RuntimeException( 'x' );
			} );
			$this->fail( 'must rethrow' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'x', $e->getMessage() );
		}
		$this->assertArrayHasKey( 'boom', StepTimer::disable() );
	}
}
