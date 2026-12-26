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
		add_filter(
			'query',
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
}
