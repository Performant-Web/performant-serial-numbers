<?php
/**
 * Proves the order storage helper really moves orders between HPOS and the posts store.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\SerialNumbers\Lifecycle;
use WC_Order;
use WP_UnitTestCase;

/**
 * Without these checks, the storage cases in the other classes could pass while every order lands in the
 * same store. Each mode is checked against WooCommerce's own answer and against the rows it writes.
 */
class OrderStorageTest extends WP_UnitTestCase {

	use OrderStorage;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
	}

	public function tear_down() {
		$this->restore_order_storage();
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * WooCommerce reports HPOS as the authoritative store for hpos and sync, and not for legacy.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode hpos, legacy or sync.
	 */
	public function test_mode_sets_the_authoritative_store( string $mode ): void {
		$this->use_order_storage( $mode );

		$this->assertSame(
			'legacy' !== $mode,
			OrderUtil::custom_orders_table_usage_is_enabled(),
			"WooCommerce's answer for {$mode}."
		);
	}

	/**
	 * An order saved in a mode has a row in wc_orders for hpos and sync, and a shop_order post for legacy and sync.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode hpos, legacy or sync.
	 */
	public function test_order_is_written_to_the_stores_of_its_mode( string $mode ): void {
		$this->use_order_storage( $mode );
		$order = new WC_Order();
		$order->save();
		$this->track_order( $order );
		$id = $order->get_id();

		$in_hpos  = $this->hpos_row_count( $id ) > 0;
		$in_posts = 'shop_order' === get_post_type( $id );

		$this->assertSame( in_array( $mode, array( 'hpos', 'sync' ), true ), $in_hpos, "HPOS row for {$mode}." );
		$this->assertSame( in_array( $mode, array( 'legacy', 'sync' ), true ), $in_posts, "shop_order post for {$mode}." );
	}

	/**
	 * After restore_order_storage(), no order the test made remains in either store.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode hpos, legacy or sync.
	 */
	public function test_restore_removes_the_orders_the_test_made( string $mode ): void {
		$this->use_order_storage( $mode );
		$order = new WC_Order();
		$order->save();
		$this->track_order( $order );
		$id = $order->get_id();

		$this->restore_order_storage();

		$this->assertSame( 0, $this->hpos_row_count( $id ), "No wc_orders row left for {$mode}." );
		// With HPOS authoritative and sync off, WooCommerce keeps a `shop_order_placehold` post for the order id
		// (DataSynchronizer::PLACEHOLDER_ORDER_POST_TYPE). It reserves the id and is not an order, so it may stay.
		// Only a real `shop_order` post counts as a leftover.
		$this->assertNotSame( 'shop_order', get_post_type( $id ), "No shop_order post left for {$mode}." );
	}

	/**
	 * Count rows in WooCommerce's orders table for one id.
	 *
	 * @param int $id Order id.
	 * @return int
	 */
	private function hpos_row_count( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB -- Reads WooCommerce's own orders table in a test; the table name comes from $wpdb->prefix.
	}
}
