<?php
/**
 * Serial\Table: the schema and the verify checks (SPEC §9, STANDARDS §5.1).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * Covers Table::create(), exists(), is_current() and the indexes.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Schema checks on our own table.
 */
class TableTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		RealTables::on( $this );
		Lifecycle::activate( false );
	}

	public function tear_down() {
		RealTables::clean_site();
		parent::tear_down();
	}

	public function test_activation_creates_the_ten_columns() {
		global $wpdb;
		$this->assertTrue( Table::exists() );
		$this->assertTrue( Table::is_current() );
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Table::name() );
		$this->assertSame(
			array( 'id', 'serial', 'serial_key', 'active_key', 'product_id', 'order_id', 'order_item_id', 'status', 'created_gmt', 'status_gmt' ),
			$columns
		);
	}

	public function test_the_four_indexes_and_the_unique_one() {
		global $wpdb;
		$indexes = array();
		foreach ( (array) $wpdb->get_results( 'SHOW INDEX FROM ' . Table::name() ) as $row ) {
			// SHOW INDEX lists each index's columns in order.
			$indexes[ $row->Key_name ]['unique']    = '0' === (string) $row->Non_unique; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's column names.
			$indexes[ $row->Key_name ]['columns'][] = $row->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's column names.
		}
		$expected = array(
			'PRIMARY'        => array( true, array( 'id' ) ),
			'product_active' => array( true, array( 'product_id', 'active_key' ) ),
			'key_product'    => array( false, array( 'serial_key', 'product_id' ) ),
			'order_item'     => array( false, array( 'order_id', 'order_item_id' ) ),
			'status_key'     => array( false, array( 'status', 'serial_key' ) ),
		);
		$this->assertSameSets( array_keys( $expected ), array_keys( $indexes ) );
		foreach ( $expected as $name => list( $unique, $columns ) ) {
			$this->assertSame( $unique, $indexes[ $name ]['unique'], $name );
			$this->assertSame( $columns, $indexes[ $name ]['columns'], $name );
		}
	}

	public function test_the_same_active_key_twice_on_a_product_is_refused() {
		$this->assertSame( 1, $this->insert_row( 7, 'ABC1' ) );
		$this->assertFalse( $this->insert_row( 7, 'ABC1' ) );
		$this->assertSame( 1, $this->insert_row( 8, 'ABC1' ), 'another product may use the key' );
	}

	public function test_null_active_keys_do_not_collide() {
		$this->assertSame( 1, $this->insert_row( 7, null ) );
		$this->assertSame( 1, $this->insert_row( 7, null ) );
	}

	public function test_create_is_idempotent() {
		$this->assertTrue( Table::create() );
		$this->assertTrue( Table::repair() );
		$this->assertTrue( Table::is_current() );
	}

	public function test_is_current_is_false_without_the_table_or_with_an_old_version() {
		update_option( Lifecycle::VERSION_OPTION, 0, false );
		$this->assertFalse( Table::is_current() );
		RealTables::clean_site();
		$this->assertFalse( Table::exists() );
		$this->assertFalse( Table::is_current() );
		$this->assertTrue( Table::repair() );
	}

	/**
	 * Insert one row; the result of $wpdb->insert().
	 *
	 * @param int         $product_id Product id.
	 * @param string|null $active_key Active key, or null.
	 * @return int|false
	 */
	private function insert_row( int $product_id, ?string $active_key ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$result   = $wpdb->insert(
			Table::name(),
			array(
				'serial'      => 'abc-1',
				'serial_key'  => 'ABC1',
				'active_key'  => $active_key,
				'product_id'  => $product_id,
				'status'      => 'shipped',
				'created_gmt' => '2026-12-26 00:00:00',
				'status_gmt'  => '2026-12-26 00:00:00',
			)
		);
		$wpdb->suppress_errors( $suppress );
		return $result;
	}
}
