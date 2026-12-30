<?php
/**
 * Search and lookup on a large table: every query on an index (SPEC §10).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * 100,000 rows in the gate (the plan only); PERFSERIAL_LARGE=1 gives 1,000,000 rows and also the time.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Fixture and checks on our own table.
 */
class LargeTableSearchTest extends WP_UnitTestCase {

	private const SEED_ROWS = 100;

	/**
	 * Rows in the fixture.
	 *
	 * @var int
	 */
	private $rows = 100000;

	public function set_up() {
		parent::set_up();
		if ( is_multisite() ) {
			$this->markTestSkipped( 'large fixture: single site only' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
		if ( '1' === getenv( 'PERFSERIAL_LARGE' ) ) {
			$this->rows = 1000000;
		}
		$this->fill();
	}

	public function tear_down() {
		global $wpdb;
		if ( ! is_multisite() ) {
			$wpdb->query( 'TRUNCATE TABLE ' . Table::name() );
			RealTables::clean_site();
		}
		parent::tear_down();
	}

	/**
	 * Seed 100 rows over 50 products and two statuses, then double the table with INSERT ... SELECT.
	 */
	private function fill(): void {
		global $wpdb;
		$table = Table::name();
		$now   = '2026-01-01 00:00:00';
		for ( $n = 0; $n < self::SEED_ROWS; $n++ ) {
			$key    = sprintf( 'SN%04d', $n );
			$status = intdiv( $n, 50 ) % 2 ? 'returned' : 'shipped';
			$active = 'shipped' === $status ? "'{$key}'" : 'NULL';
			$wpdb->query(
				"INSERT INTO {$table} (serial, serial_key, active_key, product_id, status, created_gmt, status_gmt)
				VALUES ('{$key}', '{$key}', {$active}, " . ( $n % 50 + 1 ) . ", '{$status}', '{$now}', '{$now}')"
			);
		}
		$round = 0;
		$count = self::SEED_ROWS;
		while ( $count < $this->rows ) {
			++$round;
			$limit = $this->rows - $count;
			$new   = "CONCAT(LEFT(serial_key, 6), id, 'x{$round}')";
			$wpdb->query(
				"INSERT INTO {$table} (serial, serial_key, active_key, product_id, status, created_gmt, status_gmt)
				SELECT {$new}, {$new}, IF(active_key IS NULL, NULL, {$new}), product_id, status, created_gmt, status_gmt
				FROM {$table} ORDER BY id LIMIT {$limit}"
			);
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		$wpdb->query( "ANALYZE TABLE {$table}" );
		$this->assertSame( $this->rows, $count );
	}

	/**
	 * Assert every SELECT on our table uses a key.
	 *
	 * @param array<int,string> $seen Queries on our table.
	 */
	private function assert_indexed( array $seen ): void {
		$this->assertSame( array(), $this->unindexed( $seen ) );
	}

	/**
	 * SELECTs on our table whose plan scans the table or has no key.
	 *
	 * @param array<int,string> $seen Queries on our table.
	 * @return list<string>
	 */
	private function unindexed( array $seen ): array {
		global $wpdb;
		$bad = array();
		foreach ( $seen as $sql ) {
			if ( 0 !== stripos( ltrim( $sql ), 'SELECT' ) ) {
				continue;
			}
			foreach ( $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ) as $plan ) {
				if ( Table::name() === $plan['table'] && ( 'ALL' === $plan['type'] || empty( $plan['key'] ) ) ) {
					$bad[] = $sql;
				}
			}
		}
		return $bad;
	}

	/**
	 * The plan check must be able to fail. The serial column has no index, so a filter on it scans.
	 * (status has an index, status_key, so a filter on status would pass and prove nothing.)
	 */
	public function test_plan_check_detects_a_scan(): void {
		$sql = 'SELECT id FROM ' . Table::name() . " WHERE serial = 'x'";
		$this->assertSame( array( $sql ), $this->unindexed( array( $sql ) ) );
	}

	public function test_search_queries_use_an_index(): void {
		$repo = new Repository();
		// Exact, begins-with of 3 characters, begins-with of 6 characters.
		foreach ( array( 'SN0042', 'SN0', 'SN004' ) as $term ) {
			foreach ( array( '', 'shipped', 'returned' ) as $status ) {
				$seen = $this->queries_during( fn() => $repo->search( $term, $status ) );
				$this->assertLessThanOrEqual( 3, count( $seen ) );
				$this->assert_indexed( $seen );
			}
		}
	}

	public function test_range_queries_use_an_index(): void {
		$repo = new Repository();
		// The (serial_key, product_id) index (SPEC F11): the page read and the count, with and without a status.
		foreach ( array( '', 'shipped', 'returned' ) as $status ) {
			$seen = $this->queries_during( fn() => $repo->range( 7, 'SN0040', 'SN0060', $status ) );
			$this->assertLessThanOrEqual( 2, count( $seen ) );
			$this->assert_indexed( $seen );
		}
	}

	public function test_lookup_queries_use_an_index(): void {
		foreach ( array( 0, 7 ) as $product ) {
			$seen = $this->queries_during( fn() => apply_filters( 'perfserial_lookup', array(), 'SN0042', $product ) );
			$this->assertNotEmpty( $seen );
			$this->assert_indexed( $seen );
		}
	}

	public function test_search_time_at_one_million_rows(): void {
		if ( 1000000 !== $this->rows ) {
			$this->markTestSkipped( 'Timing runs only with PERFSERIAL_LARGE=1.' );
		}
		$repo  = new Repository();
		$times = array();
		$seen  = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$start   = microtime( true );
			$seen    = $this->queries_during( fn() => $repo->search( 'SN004' ) );
			$times[] = ( microtime( true ) - $start ) * 1000;
		}
		sort( $times );
		fwrite( STDERR, sprintf( "\nLARGE: %d rows, %d queries, median %.1f ms\n", $this->rows, count( $seen ), $times[2] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions, WordPress.WP.AlternativeFunctions
		$this->assertLessThanOrEqual( 3, count( $seen ) );
		$this->assertLessThan( 200, $times[2] );
	}

	/**
	 * Queries on our table while $run executes.
	 *
	 * @param callable $run What to run.
	 * @return list<string>
	 */
	private function queries_during( callable $run ): array {
		$seen   = array();
		$filter = static function ( $sql ) use ( &$seen ) {
			if ( false !== strpos( $sql, Table::name() ) ) {
				$seen[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$run();
		remove_filter( 'query', $filter );
		return $seen;
	}
}
