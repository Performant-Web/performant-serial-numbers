<?php
/**
 * Serial\Repository::search(): exact and begins-with, status filter, paging, indexes.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * Covers the search query.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Checks on our own table.
 */
class RepositorySearchTest extends WP_UnitTestCase {

	/**
	 * The repository under test.
	 *
	 * @var Repository
	 */
	private $repo;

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
	 * Store serials on a line of the given product.
	 *
	 * @param array<int,string> $serials Serials.
	 * @param int               $product Product id.
	 * @param int               $item    Order item id.
	 */
	private function store( array $serials, int $product = 10, int $item = 1000 ): void {
		$this->repo->insert_for_line( $product, 100, $item, $serials, 1000 );
	}

	/**
	 * The serials of a result, in order.
	 *
	 * @param array<string,mixed> $result A search result.
	 * @return array<int,string>
	 */
	private function serials( array $result ): array {
		return array_column( $result['rows'], 'serial' );
	}

	public function test_begins_with_puts_exact_first(): void {
		$this->store( array( 'AB12345', 'AB1234', 'ZZ9999' ) );
		$result = $this->repo->search( 'ab-12 34' );
		$this->assertSame( array( 'AB1234', 'AB12345' ), $this->serials( $result ) );
		$this->assertTrue( $result['prefix'] );
		$this->assertSame( 2, $result['total'] );
	}

	public function test_short_term_matches_exactly_only(): void {
		$this->store( array( 'AB', 'ABC', 'AB1' ) );
		$result = $this->repo->search( 'AB' );
		$this->assertSame( array( 'AB' ), $this->serials( $result ) );
		$this->assertFalse( $result['prefix'] );
	}

	public function test_empty_key_runs_no_query(): void {
		$seen = $this->queries_during( fn() => $this->assertSame( 0, $this->repo->search( ' - ' )['total'] ) );
		$this->assertSame( array(), $seen );
	}

	public function test_status_filter_and_unknown_status(): void {
		$this->store( array( 'AAA1', 'AAA2' ) );
		$id = (int) $this->repo->search( 'AAA2' )['rows'][0]['id'];
		$this->repo->set_status( $id, 'returned' );

		$this->assertSame( array( 'AAA2' ), $this->serials( $this->repo->search( 'AAA', 'returned' ) ) );
		$this->assertSame( array( 'AAA1' ), $this->serials( $this->repo->search( 'AAA', 'shipped' ) ) );
		$this->assertSame( 2, $this->repo->search( 'AAA', 'bogus' )['total'] );
	}

	public function test_wildcards_are_literal(): void {
		$this->store( array( 'A_1X', 'AB1X', '%%%Q', '%', 'ABCDE' ) );
		$this->assertSame( array( 'A_1X' ), $this->serials( $this->repo->search( 'A_1' ) ) );
		$this->assertSame( array( '%%%Q' ), $this->serials( $this->repo->search( '%%%' ) ) );
		$this->assertSame( array( '%' ), $this->serials( $this->repo->search( '%' ) ) );
	}

	public function test_thirty_matches_page_over_two_pages(): void {
		$serials = array();
		for ( $i = 10; $i < 40; $i++ ) {
			$serials[] = 'PGE' . $i;
		}
		$this->store( $serials );
		$page1 = $this->repo->search( 'PGE', '', 1 );
		$page2 = $this->repo->search( 'PGE', '', 2 );
		$this->assertSame( 30, $page1['total'] );
		$this->assertCount( 25, $page1['rows'] );
		$this->assertCount( 5, $page2['rows'] );
		$this->assertSame( 'PGE10', $page1['rows'][0]['serial'] );
		$this->assertSame( 'PGE39', $page2['rows'][4]['serial'] );
	}

	public function test_same_key_for_several_products_orders_by_id(): void {
		$this->store( array( 'DUP123' ), 10, 1000 );
		$this->store( array( 'DUP123' ), 11, 1001 );
		$ids = array_map( 'intval', array_column( $this->repo->search( 'DUP123' )['rows'], 'id' ) );
		$this->assertCount( 2, $ids );
		$this->assertLessThan( $ids[1], $ids[0] );
	}

	public function test_two_queries_each_on_an_index(): void {
		global $wpdb;
		$this->store( array( 'IDX100', 'IDX101' ) );
		foreach ( array( 'IDX100', 'IDX' ) as $term ) {
			foreach ( array( '', 'shipped' ) as $status ) {
				$seen = $this->queries_during( fn() => $this->repo->search( $term, $status ) );
				$this->assertCount( 2, $seen );
				foreach ( $seen as $sql ) {
					foreach ( $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ) as $plan ) {
						// <derivedN> is the page of at most 25 ids the inner read chose; every read of our table is checked.
						if ( 0 === strpos( (string) $plan['table'], '<derived' ) ) {
							continue;
						}
						$this->assertSame( Table::name(), $plan['table'], $sql );
						$this->assertNotSame( 'ALL', $plan['type'], $sql );
					}
				}
			}
		}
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
