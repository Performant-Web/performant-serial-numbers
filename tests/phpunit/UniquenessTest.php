<?php
/**
 * Serial\Repository: uniqueness across lines and statuses (SPEC F3).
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
class UniquenessTest extends WP_UnitTestCase {

	/**
	 * The repository under test.
	 *
	 * @var Repository
	 */
	private $repo;

	/**
	 * The query filter this test added, removed in tear_down so it cannot leak into the next test.
	 *
	 * @var callable|null
	 */
	private $query_hook = null;

	public function set_up() {
		parent::set_up();
		RealTables::on( $this );
		Lifecycle::activate( false );
		$this->repo = new Repository();
	}

	public function tear_down() {
		if ( null !== $this->query_hook ) {
			remove_filter( 'query', $this->query_hook );
			$this->query_hook = null;
		}
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * Add a 'query' filter for this test only.
	 *
	 * @param callable $callback Receives and returns the SQL.
	 */
	private function hook_query( callable $callback ): void {
		$this->query_hook = $callback;
		add_filter( 'query', $callback );
	}

	public function test_a_shipped_key_on_another_order_is_refused_with_that_order() {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'ab-123 4' ), 5 );
		$result = $this->repo->insert_for_line( 10, 200, 2000, array( 'AB1234' ), 5 );
		$this->assertSame( array(), $result['stored'] );
		$this->assertSame(
			array(
				array(
					'serial'   => 'AB1234',
					'reason'   => 'duplicate',
					'order_id' => 100,
				),
			),
			$result['refused']
		);
	}

	public function test_another_product_accepts_the_key() {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'ab-123 4' ), 5 );
		$result = $this->repo->insert_for_line( 11, 200, 2000, array( 'AB1234' ), 5 );
		$this->assertCount( 1, $result['stored'] );
	}

	public function test_a_minus_sign_serial_is_refused_when_the_dash_serial_is_shipped() {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'AB-1234' ), 5 );
		$result = $this->repo->insert_for_line( 10, 200, 2000, array( "AB\u{2212}1234" ), 5 );
		$this->assertSame( array(), $result['stored'] );
		$this->assertSame( 'duplicate', $result['refused'][0]['reason'] );
		$this->assertSame( 100, $result['refused'][0]['order_id'] );
		$other = $this->repo->insert_for_line( 11, 300, 3000, array( "AB\u{2212}1234" ), 5 );
		$this->assertCount( 1, $other['stored'] );
	}

	public function test_a_returned_key_can_be_stored_again_and_both_rows_stay() {
		$first = $this->repo->insert_for_line( 10, 100, 1000, array( 'AB1234' ), 5 );
		$this->assertTrue( $this->repo->set_status( $first['stored'][0]['id'], 'returned' ) );
		$again = $this->repo->insert_for_line( 10, 200, 2000, array( 'AB1234' ), 5 );
		$this->assertCount( 1, $again['stored'] );
		global $wpdb;
		$this->assertSame( '2', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Table::name() ) );
	}

	public function test_an_unlinked_other_row_gives_a_null_order() {
		$first = $this->repo->insert_for_line( 10, 100, 1000, array( 'AB1234' ), 5 );
		$this->repo->unlink_order( 100 );
		$result = $this->repo->insert_for_line( 10, 200, 2000, array( 'AB1234' ), 5 );
		$this->assertSame( 'duplicate', $result['refused'][0]['reason'] );
		$this->assertNull( $result['refused'][0]['order_id'] );
		$this->assertCount( 1, $first['stored'] );
	}

	public function test_the_same_line_gives_same_line_even_when_returned() {
		$first = $this->repo->insert_for_line( 10, 100, 1000, array( 'AB1234' ), 5 );
		$this->repo->set_status( $first['stored'][0]['id'], 'returned' );
		$result = $this->repo->insert_for_line( 10, 100, 1000, array( 'ab 1234' ), 5 );
		$this->assertSame( 'same_line', $result['refused'][0]['reason'] );
	}

	public function test_returning_to_shipped_is_refused_while_another_row_holds_the_key() {
		$first = $this->repo->insert_for_line( 10, 100, 1000, array( 'AB1234' ), 5 );
		$id    = $first['stored'][0]['id'];
		$this->repo->set_status( $id, 'returned' );
		$this->repo->insert_for_line( 10, 200, 2000, array( 'AB1234' ), 5 );
		$result = $this->repo->set_status( $id, 'shipped' );
		$this->assertSame(
			array(
				'reason'   => 'duplicate',
				'order_id' => 200,
			),
			$result
		);
		$this->assertSame( 'returned', $this->repo->get( $id )['status'] );
	}

	public function test_a_row_inserted_between_the_select_and_the_insert_is_a_duplicate() {
		$fired = false;
		$repo  = $this->repo;
		$this->hook_query(
			static function ( $sql ) use ( &$fired, $repo ) {
				if ( ! $fired && 0 === strpos( $sql, 'INSERT INTO ' . Table::name() ) ) {
					$fired = true;
					$repo->insert_for_line( 10, 300, 3000, array( 'RACE1' ), 5 );
				}
				return $sql;
			}
		);
		$result = $this->repo->insert_for_line( 10, 100, 1000, array( 'RACE-1', 'OTHER' ), 5 );
		$this->assertSame( array( 'OTHER' ), array_column( $result['stored'], 'serial' ) );
		$this->assertSame( 'duplicate', $result['refused'][0]['reason'] );
		$this->assertSame( 300, $result['refused'][0]['order_id'] );
	}

	/**
	 * A clash that the re-check cannot see: the statement itself fails on the unique key on both attempts.
	 * A visible clashing row would be re-checked and refused as 'duplicate', so the test makes the INSERT
	 * carry the same row twice and leaves nothing behind (the whole statement is rolled back).
	 */
	public function test_a_clash_on_both_attempts_gives_busy_and_stores_nothing() {
		$this->hook_query(
			static function ( $sql ) {
				if ( 0 !== strpos( $sql, 'INSERT INTO ' . Table::name() ) ) {
					return $sql;
				}
				$row = "('BUSY','BUSY','BUSY',10,0,0,'shipped','2000-01-01 00:00:00','2000-01-01 00:00:00')";
				return 'INSERT INTO ' . Table::name()
					. ' (serial, serial_key, active_key, product_id, order_id, order_item_id, status, created_gmt, status_gmt) VALUES '
					. $row . ',' . $row;
			}
		);
		$stored_before = did_action( 'perfserial_stored' );

		$result = $this->repo->insert_for_line( 10, 100, 1000, array( 'BUSY-1', 'BUSY-2' ), 5 );

		$this->assertSame( array(), $result['stored'] );
		$this->assertSame( array( 'busy', 'busy' ), array_column( $result['refused'], 'reason' ) );
		$this->assertSame( array( 'BUSY-1', 'BUSY-2' ), array_column( $result['refused'], 'serial' ) );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Table::name() ) );
		$this->assertSame( $stored_before, did_action( 'perfserial_stored' ) );
	}

	/**
	 * A failure that is not a duplicate key: the rows are refused as 'db_error', nothing is stored, nothing throws.
	 */
	public function test_a_failing_insert_gives_db_error_and_stores_nothing() {
		$this->hook_query(
			static function ( $sql ) {
				if ( 0 !== strpos( $sql, 'INSERT INTO ' . Table::name() ) ) {
					return $sql;
				}
				return 'INSERT INTO ' . Table::name() . ' (no_such_column) VALUES (1)';
			}
		);
		$stored_before = did_action( 'perfserial_stored' );

		$result = $this->repo->insert_for_line( 10, 100, 1000, array( 'DBERR-1' ), 5 );

		$this->assertSame( array(), $result['stored'] );
		$this->assertSame( array( 'db_error' ), array_column( $result['refused'], 'reason' ) );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Table::name() ) );
		$this->assertSame( $stored_before, did_action( 'perfserial_stored' ) );
	}
}
