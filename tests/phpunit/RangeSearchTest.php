<?php
/**
 * Serial\Repository::range() and range_batch(): inclusive key range per product, status filter, paging, index.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * Covers the range query for F11 (SPEC §8, §12 row F11).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Checks on our own table.
 */
class RangeSearchTest extends WP_UnitTestCase {

	/**
	 * The repository under test.
	 *
	 * @var Repository
	 */
	private $repo;

	/**
	 * Counter for the order and line ids the helper invents.
	 *
	 * @var int
	 */
	private $sequence = 0;

	public function set_up() {
		parent::set_up();
		RealTables::on( $this );
		Lifecycle::activate( false );
		$this->repo = new Repository();
	}

	public function tear_down() {
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * Store one serial per order on the product, and return the row ids in the order given.
	 *
	 * @param int               $product Product id.
	 * @param array<int,string> $serials Serials, one order each.
	 * @return array<int,int>
	 */
	private function store( int $product, array $serials ): array {
		$ids = array();
		foreach ( $serials as $serial ) {
			++$this->sequence;
			$stored = $this->repo->insert_for_line( $product, $this->sequence, $this->sequence, array( $serial ), 1000 );
			$ids[]  = $stored['stored'][0]['id'];
		}
		return $ids;
	}

	/**
	 * The serials of a result, in order.
	 *
	 * @param array<string,mixed> $result A range result.
	 * @return array<int,string>
	 */
	private function serials( array $result ): array {
		return array_column( $result['rows'], 'serial' );
	}

	/**
	 * Serials A100 to A199.
	 *
	 * @return array<int,string>
	 */
	private function hundred(): array {
		return array_map( fn( $n ) => 'A' . $n, range( 100, 199 ) );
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

	public function test_range_is_inclusive_sorted_and_product_bound(): void {
		$this->store( 10, $this->hundred() );
		$this->store( 11, array( 'A125', 'A130' ) );
		$result = $this->repo->range( 10, 'a-120', 'A140' );
		$this->assertSame( 'A120', $result['from_key'] );
		$this->assertSame( 'A140', $result['to_key'] );
		$this->assertSame( '', $result['error'] );
		$this->assertSame( 21, $result['total'] );
		$this->assertSame(
			array_map( fn( $n ) => 'A' . $n, range( 120, 140 ) ),
			$this->serials( $result )
		);
	}

	public function test_pages_of_25_in_key_then_id_order(): void {
		$this->store( 10, $this->hundred() );
		$first  = $this->repo->range( 10, 'A120', 'A160' );
		$second = $this->repo->range( 10, 'A120', 'A160', '', 2 );
		$this->assertSame( 41, $first['total'] );
		$this->assertCount( 25, $first['rows'] );
		$this->assertSame( 'A120', $first['rows'][0]['serial'] );
		$this->assertCount( 16, $second['rows'] );
		$this->assertSame( 'A145', $second['rows'][0]['serial'] );
		$this->assertSame( 'A160', end( $second['rows'] )['serial'] );
	}

	public function test_reversed_and_missing_run_no_query(): void {
		$this->store( 10, $this->hundred() );
		$cases = array(
			'reversed'   => array( 'reversed', fn() => $this->repo->range( 10, 'A140', 'A120' ) ),
			'product 0'  => array( 'missing', fn() => $this->repo->range( 0, 'A120', 'A140' ) ),
			'empty from' => array( 'missing', fn() => $this->repo->range( 10, '-', 'A140' ) ),
			'empty to'   => array( 'missing', fn() => $this->repo->range( 10, 'A120', ' ' ) ),
		);
		foreach ( $cases as $name => $case ) {
			list( $error, $run ) = $case;
			$result              = null;
			$seen                = $this->queries_during(
				function () use ( &$result, $run ) {
					$result = $run();
				}
			);
			$this->assertSame( $error, $result['error'], $name );
			$this->assertSame( 0, $result['total'], $name );
			$this->assertSame( array(), $result['rows'], $name );
			$this->assertSame( array(), $seen, $name );
		}
	}

	public function test_status_filter_keeps_only_that_status(): void {
		$ids = $this->store( 10, array( 'A100', 'A110', 'A120', 'A130' ) );
		$this->repo->set_status( $ids[1], 'returned' );
		$this->repo->set_status( $ids[2], 'shipped' );
		$this->assertSame( array( 'A110' ), $this->serials( $this->repo->range( 10, 'A100', 'A130', 'returned' ) ) );
		$this->assertSame( array( 'A100', 'A120', 'A130' ), $this->serials( $this->repo->range( 10, 'A100', 'A130', 'shipped' ) ) );
		$this->assertSame( 4, $this->repo->range( 10, 'A100', 'A130', 'bogus' )['total'] );
	}

	public function test_keys_compare_as_text(): void {
		$this->store( 10, $this->hundred() );
		$this->store( 10, array( 'A9' ) );
		$this->assertSame( 100, $this->repo->range( 10, 'A100', 'A199' )['total'] );
		$this->assertSame( array( 'A9' ), $this->serials( $this->repo->range( 10, 'A9', 'A9' ) ) );
	}

	public function test_batch_reads_are_keyset_and_offset_free(): void {
		$this->store( 10, array_map( fn( $n ) => 'A' . $n, range( 100, 129 ) ) );
		$read  = array();
		$after = array( '', 0 );
		$size  = 0;
		$sqls  = $this->queries_during(
			function () use ( &$read, &$after ) {
				do {
					$rows = $this->repo->range_batch( 10, 'A100', 'A129', '', $after[0], $after[1], 7 );
					foreach ( $rows as $row ) {
						$read[] = $row['serial'];
					}
					$size = count( $rows );
					if ( $size > 0 ) {
						$last  = end( $rows );
						$after = array( $last['serial_key'], (int) $last['id'] );
					}
				} while ( 7 === $size );
			}
		);
		$this->assertSame( array_map( fn( $n ) => 'A' . $n, range( 100, 129 ) ), $read );
		foreach ( $sqls as $sql ) {
			$this->assertStringNotContainsString( 'OFFSET', $sql );
		}
	}
}
