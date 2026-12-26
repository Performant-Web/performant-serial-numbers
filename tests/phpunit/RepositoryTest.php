<?php
/**
 * Serial\Repository: batch insert, reads, bulk changes and the row cap.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * Covers the repository.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Checks on our own table.
 */
class RepositoryTest extends WP_UnitTestCase {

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

	private function serials( int $n ): array {
		return array_map( static fn( $i ) => 'SN' . $i, range( 1, $n ) );
	}

	public function test_room_limits_the_stored_serials() {
		$result = $this->repo->insert_for_line( 10, 100, 1000, array( 'A1', 'A2', 'A3', 'A4', 'A5' ), 2 );
		$this->assertSame( array( 'A1', 'A2' ), array_column( $result['stored'], 'serial' ) );
		$this->assertSame( array( 'over_quantity', 'over_quantity', 'over_quantity' ), array_column( $result['refused'], 'reason' ) );
	}

	public function test_a_mix_gets_each_refused_one_its_reason() {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'TAKEN' ), 5 );
		$result = $this->repo->insert_for_line( 10, 200, 2000, array( '', str_repeat( 'x', 81 ), "a\x01b", 'TAKEN', 'GOOD' ), 5 );
		$this->assertSame( array( 'GOOD' ), array_column( $result['stored'], 'serial' ) );
		$this->assertSame( array( 'empty', 'too_long', 'control', 'duplicate' ), array_column( $result['refused'], 'reason' ) );
	}

	public function test_two_hundred_serials_run_at_most_four_queries_and_fire_once() {
		$fired = array();
		add_action(
			'perfserial_stored',
			static function ( $ids ) use ( &$fired ) {
				$fired[] = $ids;
			}
		);
		$result  = null;
		$queries = $this->queries_during(
			function () use ( &$result ) {
				$result = $this->repo->insert_for_line( 10, 100, 1000, $this->serials( 200 ), 200 );
			}
		);
		$this->assertLessThanOrEqual( 4, count( $queries ) );
		$this->assertCount( 200, $result['stored'] );
		$this->assertCount( 1, $fired );
		$this->assertCount( 200, $fired[0] );
	}

	public function test_count_by_order_is_one_query_and_counts_shipped_only() {
		$a = $this->repo->insert_for_line( 10, 100, 1000, array( 'A1', 'A2' ), 5 );
		$this->repo->insert_for_line( 10, 100, 1001, array( 'B1' ), 5 );
		$this->repo->set_status( $a['stored'][0]['id'], 'returned' );
		$counts = null;
		$sql    = $this->queries_during(
			function () use ( &$counts ) {
				$counts = $this->repo->count_by_order( 100 );
			}
		);
		$this->assertCount( 1, $sql );
		$this->assertSame(
			array(
				1000 => 1,
				1001 => 1,
			),
			$counts
		);
	}

	public function test_find_by_line_pages_by_25_in_id_order() {
		$this->repo->insert_for_line( 10, 100, 1000, $this->serials( 30 ), 30 );
		$one = $this->repo->find_by_line( 1000, 1 );
		$two = $this->repo->find_by_line( 1000, 2 );
		$this->assertSame( 30, $one['total'] );
		$this->assertCount( 25, $one['rows'] );
		$this->assertCount( 5, $two['rows'] );
		$this->assertSame( 'SN1', $one['rows'][0]['serial'] );
		$this->assertSame( 'SN30', $two['rows'][4]['serial'] );
	}

	public function test_mark_order_returned_is_one_update_and_keeps_the_rows() {
		$this->repo->insert_for_line( 10, 100, 1000, $this->serials( 200 ), 200 );
		$changed = null;
		$sql     = $this->queries_during(
			function () use ( &$changed ) {
				$changed = $this->repo->mark_order_returned( 100 );
			}
		);
		$this->assertCount( 1, $sql );
		$this->assertSame( 200, $changed );
		global $wpdb;
		$this->assertSame( '200', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Table::name() . " WHERE status = 'returned' AND active_key IS NULL" ) );
	}

	public function test_unlink_keeps_serial_key_product_and_status() {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'ab-1' ), 5 );
		$this->repo->insert_for_line( 10, 100, 1001, array( 'cd-2' ), 5 );
		$this->repo->unlink_line( 1000 );
		$this->repo->unlink_order( 100 );
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . Table::name() . ' ORDER BY id', ARRAY_A );
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'ab-1', 'AB1', '10', 'shipped' ), array( $rows[0]['serial'], $rows[0]['serial_key'], $rows[0]['product_id'], $rows[0]['status'] ) );
		$this->assertNull( $rows[0]['order_id'] );
		$this->assertNull( $rows[1]['order_item_id'] );
	}

	public function test_the_row_cap_refuses_a_whole_batch() {
		add_filter( 'perfserial_row_cap', static fn() => 10 );
		$this->repo->insert_for_line( 10, 100, 1000, $this->serials( 9 ), 9 );
		$result = $this->repo->insert_for_line( 10, 200, 2000, array( 'X1', 'X2' ), 5 );
		$this->assertSame( array(), $result['stored'] );
		$this->assertSame( array( 'row_cap', 'row_cap' ), array_column( $result['refused'], 'reason' ) );
	}

	public function test_remove_deletes_one_row_and_unknown_status_ids_are_not_found() {
		$r = $this->repo->insert_for_line( 10, 100, 1000, array( 'A1' ), 5 );
		$this->assertTrue( $this->repo->delete( $r['stored'][0]['id'] ) );
		$this->assertNull( $this->repo->get( $r['stored'][0]['id'] ) );
		$this->assertSame( array( 'reason' => 'not_found' ), $this->repo->set_status( 999999, 'returned' ) );
	}

	public function test_no_sql_names_a_woocommerce_or_posts_table() {
		$sql = $this->queries_during(
			function () {
				$this->repo->insert_for_line( 10, 100, 1000, array( 'A1' ), 5 );
				$this->repo->find_by_line( 1000, 1 );
				$this->repo->count_by_order( 100 );
				$this->repo->set_status( 1, 'returned' );
				$this->repo->mark_line_returned( 1000 );
				$this->repo->unlink_line( 1000 );
				$this->repo->delete( 1 );
			}
		);
		$this->assertNotEmpty( $sql );
		foreach ( $sql as $query ) {
			$this->assertDoesNotMatchRegularExpression( '/posts|postmeta|wc_orders|woocommerce_order_items/', $query );
		}
	}
}
