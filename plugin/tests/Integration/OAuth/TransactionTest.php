<?php

namespace NexoForge\Tests\Integration\OAuth;

use NexoForge\OAuth\TokenStore;
use WP_UnitTestCase;

/**
 * TokenStore::transaction() has two branches. The WordPress test case keeps autocommit off, so the
 * rest of the suite only ever runs the savepoint branch; the production branch (autocommit on)
 * is proven here by swapping `$wpdb` for a double that records the statements it is sent.
 */
final class TransactionTest extends WP_UnitTestCase {

	/** @var mixed */
	private $real_wpdb;

	public function set_up(): void {
		parent::set_up();
		$this->real_wpdb = $GLOBALS['wpdb'];
	}

	public function tear_down(): void {
		$GLOBALS['wpdb'] = $this->real_wpdb;
		parent::tear_down();
	}

	private function double( int $autocommit ): object {
		$GLOBALS['wpdb'] = new class( $autocommit ) {
			/** @var list<string> */
			public array $queries = array();

			public function __construct( private int $autocommit ) {}

			public function get_var( string $sql ) {
				$this->queries[] = $sql;
				return (string) $this->autocommit;
			}

			public function query( string $sql ) {
				$this->queries[] = $sql;
				return true;
			}
		};
		return $GLOBALS['wpdb'];
	}

	public function test_with_autocommit_on_the_work_runs_between_start_transaction_and_commit(): void {
		$db     = $this->double( 1 );
		$result = ( new TokenStore() )->transaction( static function () use ( $db ) {
			$db->query( 'UPDATE work' );
			return 'done';
		} );

		$this->assertSame( 'done', $result );
		$this->assertSame( array( 'SELECT @@autocommit', 'START TRANSACTION', 'UPDATE work', 'COMMIT' ), $db->queries );
	}

	public function test_with_autocommit_on_a_failure_rolls_back_and_rethrows_without_committing(): void {
		$db = $this->double( 1 );
		try {
			( new TokenStore() )->transaction( static function () use ( $db ): void {
				$db->query( 'UPDATE work' );
				throw new \RuntimeException( 'issue failed' );
			} );
			$this->fail( 'the exception must propagate' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'issue failed', $e->getMessage() );
		}
		$this->assertSame( array( 'SELECT @@autocommit', 'START TRANSACTION', 'UPDATE work', 'ROLLBACK' ), $db->queries );
		$this->assertNotContains( 'COMMIT', $db->queries );
	}

	public function test_inside_a_transaction_somebody_else_owns_only_a_savepoint_is_used(): void {
		$db = $this->double( 0 );
		( new TokenStore() )->transaction( static fn() => $db->query( 'UPDATE work' ) );
		$this->assertSame( array( 'SELECT @@autocommit', 'SAVEPOINT nexoforge_oauth', 'UPDATE work', 'RELEASE SAVEPOINT nexoforge_oauth' ), $db->queries );

		$db = $this->double( 0 );
		try {
			( new TokenStore() )->transaction( static function (): void {
				throw new \RuntimeException( 'x' );
			} );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'x', $e->getMessage() );
		}
		$this->assertSame( array( 'SELECT @@autocommit', 'SAVEPOINT nexoforge_oauth', 'ROLLBACK TO SAVEPOINT nexoforge_oauth' ), $db->queries );
		foreach ( $db->queries as $sql ) {
			$this->assertNotSame( 'COMMIT', $sql, 'the outer transaction is never committed' );
			$this->assertNotSame( 'ROLLBACK', $sql, 'nor rolled back' );
		}
	}

	public function test_a_failure_while_committing_is_not_swallowed_as_success(): void {
		// The work returned fine but COMMIT itself reports failure: the caller must not be told "done".
		$db = $this->double( 1 );
		$GLOBALS['wpdb'] = new class( $db ) {
			public function __construct( private object $inner ) {}

			public function get_var( string $sql ) {
				return $this->inner->get_var( $sql );
			}

			public function query( string $sql ) {
				$this->inner->queries[] = $sql;
				return 'COMMIT' === $sql ? false : true;
			}
		};
		$this->expectException( \RuntimeException::class );
		( new TokenStore() )->transaction( static fn() => 'issued' );
	}

	public function test_a_transaction_that_cannot_start_never_runs_the_work(): void {
		$db = $this->double( 1 );
		$GLOBALS['wpdb'] = new class( $db ) {
			public function __construct( private object $inner ) {}

			public function get_var( string $sql ) {
				return $this->inner->get_var( $sql );
			}

			public function query( string $sql ) {
				$this->inner->queries[] = $sql;
				return false;
			}
		};
		$ran = false;
		try {
			( new TokenStore() )->transaction( static function () use ( &$ran ): void {
				$ran = true;
			} );
			$this->fail( 'must throw' );
		} catch ( \RuntimeException $e ) {
			$this->assertFalse( $ran );
		}
	}
}
