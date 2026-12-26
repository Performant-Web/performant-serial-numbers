<?php
/**
 * Lookup\Filter: perfserial_lookup answers by serial key with no customer data (SPEC F8, §10, §14).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Lookup\Filter;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers the perfserial_lookup filter, on the site's order storage.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Checks on our own table.
 */
class LookupFilterTest extends WP_UnitTestCase {

	use OrderStorage;

	/**
	 * The repository under test.
	 *
	 * @var Repository
	 */
	private Repository $repo;

	/**
	 * Orders to remove in tear_down.
	 *
	 * @var WC_Order[]
	 */
	private array $made = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
		$this->repo = new Repository();
	}

	public function tear_down() {
		// Dropping the table commits the transaction, so remove what this test made first.
		foreach ( $this->made as $order ) {
			$order->delete( true );
		}
		$this->restore_order_storage();
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * A processing order with a fixed creation date, saved.
	 *
	 * @return WC_Order
	 */
	private function order(): WC_Order {
		$order = new WC_Order();
		$order->set_status( 'processing' );
		$order->set_date_created( '2026-03-04 05:06:07' );
		$order->save();
		$this->made[] = $order;
		return $order;
	}

	/**
	 * Call the filter the way another plugin does.
	 *
	 * @param string $serial     What the caller typed.
	 * @param int    $product_id The product, 0 for any.
	 * @return mixed
	 */
	private function lookup( $serial, int $product_id = 0 ) {
		return apply_filters( 'perfserial_lookup', null, $serial, $product_id );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_shipped_serial_returns_one_match_with_order_and_date( string $mode ): void {
		$this->use_order_storage( $mode );
		$order = $this->order();
		$this->repo->insert_for_line( 10, $order->get_id(), 1000, array( 'AB1234' ), 1000 );

		$result = $this->lookup( 'ab-12 34' );

		$this->assertCount( 1, $result );
		$this->assertSame( 'AB1234', $result[0]['serial'] );
		$this->assertSame( 10, $result[0]['product_id'] );
		$this->assertSame( $order->get_id(), $result[0]['order_id'] );
		$this->assertSame( 'shipped', $result[0]['status'] );
		$this->assertSame( $order->get_date_created()->format( DATE_ATOM ), $result[0]['order_date'] );
		$this->assertMatchesRegularExpression( '/^2026-03-04T05:06:07[+-]\d{2}:\d{2}$/', $result[0]['order_date'] );
	}

	public function test_product_id_limits_the_match(): void {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'AB1234' ), 1000 );

		$this->assertSame( array(), $this->lookup( 'AB1234', 11 ) );
		$this->assertCount( 1, $this->lookup( 'AB1234', 10 ) );
		$this->assertCount( 1, $this->lookup( 'AB1234', 0 ) );
	}

	public function test_unknown_or_unusable_serial_returns_empty_array(): void {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'AB1234' ), 1000 );

		$this->assertSame( array(), $this->lookup( 'NOPE999' ) );
		foreach ( array( 123, null, array(), ' - ' ) as $serial ) {
			$this->assertSame( array(), $this->lookup( $serial ), 'serial of type ' . gettype( $serial ) );
		}
	}

	public function test_returns_newest_twenty_across_products(): void {
		for ( $product = 10; $product <= 34; $product++ ) {
			$this->repo->insert_for_line( $product, 100, 1000 + $product, array( 'DUP123' ), 1000 );
		}
		// Day 1 for product 10 up to day 25 for product 34, so the newest are the highest products.
		global $wpdb;
		$table = Table::name();
		for ( $product = 10; $product <= 34; $product++ ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_gmt = %s WHERE product_id = %d", sprintf( '2026-01-%02d 00:00:00', $product - 9 ), $product ) );
		}

		$result = $this->lookup( 'DUP123' );

		$this->assertCount( 20, $result );
		$this->assertSame( range( 34, 15 ), array_column( $result, 'product_id' ) );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_unlinked_row_has_null_order_fields( string $mode ): void {
		$this->use_order_storage( $mode );
		$order = $this->order();
		$this->repo->insert_for_line( 10, $order->get_id(), 1000, array( 'UNL123' ), 1000 );
		$this->repo->unlink_order( $order->get_id() );

		$result = $this->lookup( 'UNL123' );

		$this->assertCount( 1, $result );
		$this->assertNull( $result[0]['order_id'] );
		$this->assertNull( $result[0]['order_date'] );
	}

	public function test_missing_order_gives_null_date_but_keeps_the_match(): void {
		$this->repo->insert_for_line( 10, 987654, 1000, array( 'GONE01' ), 1000 );

		$result = $this->lookup( 'GONE01' );

		$this->assertSame( 987654, $result[0]['order_id'] );
		$this->assertNull( $result[0]['order_date'] );
	}

	public function test_each_match_has_exactly_the_five_keys(): void {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'KEY001' ), 1000 );

		$this->assertSame(
			array( 'serial', 'product_id', 'order_id', 'order_date', 'status' ),
			array_keys( $this->lookup( 'KEY001' )[0] )
		);
	}

	public function test_one_query_on_our_table_per_call(): void {
		$this->repo->insert_for_line( 10, 100, 1000, array( 'IDX100' ), 1000 );

		$seen = $this->queries_during( fn() => $this->lookup( 'IDX100' ) );

		$this->assertCount( 1, $seen );
	}

	public function test_registered_on_every_load(): void {
		$this->assertNotFalse( has_filter( 'perfserial_lookup', array( Filter::class, 'lookup' ) ) );
	}

	public function test_without_our_callback_the_caller_gets_null(): void {
		remove_all_filters( 'perfserial_lookup' );

		$this->assertNull( $this->lookup( 'AB1234' ) );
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
