<?php
/**
 * Test helper: switch WooCommerce's order storage for one test.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;

/**
 * Same approach as WooCommerce's own HPOSToggleTrait (11.4): create the order tables if missing, then set
 * the two options that choose the authoritative store and the compatibility sync. Both are restored after.
 * The using test calls RealTables::on() first (set_up), so the tables are real.
 */
trait OrderStorage {

	/**
	 * Options as found, restored in restore_order_storage().
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $saved_storage = null;

	/**
	 * Orders made by the test, removed in restore_order_storage().
	 *
	 * @var array<int, \WC_Order>
	 */
	private array $storage_orders = array();

	/**
	 * The modes: HPOS authoritative, the legacy posts store, and HPOS with compatibility sync on.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function storage_modes(): array {
		return array(
			'hpos'   => array( 'hpos' ),
			'legacy' => array( 'legacy' ),
			'sync'   => array( 'sync' ),
		);
	}

	/**
	 * Use one order storage for the rest of the test.
	 *
	 * @param string $mode hpos, legacy or sync.
	 */
	protected function use_order_storage( string $mode ): void {
		if ( ! in_array( $mode, array( 'hpos', 'legacy', 'sync' ), true ) ) {
			$this->fail( "Unknown order storage {$mode}." );
		}
		$names = array( 'woocommerce_custom_orders_table_enabled', 'woocommerce_custom_orders_table_data_sync_enabled' );
		if ( null === $this->saved_storage ) {
			$this->saved_storage = array();
			foreach ( $names as $name ) {
				$this->saved_storage[ $name ] = get_option( $name, null );
			}
		}
		$synchronizer = wc_get_container()->get( DataSynchronizer::class );
		if ( ! $synchronizer->check_orders_table_exists() ) {
			$synchronizer->create_database_tables();
		}
		$this->assertTrue( $synchronizer->check_orders_table_exists(), 'The HPOS tables exist.' );

		$this->clear_stale_order_rows();
		$this->set_storage_options(
			array(
				'woocommerce_custom_orders_table_enabled' => 'legacy' === $mode ? 'no' : 'yes',
				'woocommerce_custom_orders_table_data_sync_enabled' => in_array( $mode, array( 'legacy', 'sync' ), true ) ? 'yes' : 'no',
			)
		);
	}

	/**
	 * Remove order rows that earlier tests committed. With HPOS authoritative WooCommerce refuses to delete a
	 * post whose id is also a row in the orders table, so a stale row can make a later product undeletable.
	 * This runs inside the test's transaction, so it is rolled back with the test.
	 */
	private function clear_stale_order_rows(): void {
		global $wpdb;
		foreach ( array( 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'wc_orders' ) as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB -- Test setup on WooCommerce's own tables.
		}
	}

	/**
	 * Remember an order so tear_down removes it: creating the order tables commits, so the test's
	 * rollback no longer removes it.
	 *
	 * @param \WC_Order $order A saved order.
	 */
	protected function track_order( \WC_Order $order ): void {
		$this->storage_orders[] = $order;
	}

	/**
	 * Remove tracked orders, then put the options back; call from tear_down, before RealTables::clean_site().
	 */
	protected function restore_order_storage(): void {
		foreach ( $this->storage_orders as $order ) {
			$order->delete( true );
		}
		$this->storage_orders = array();
		if ( null === $this->saved_storage ) {
			return;
		}
		$this->set_storage_options( $this->saved_storage );
		$this->saved_storage = null;
	}

	/**
	 * Set the options (null deletes). WooCommerce refuses to change the authoritative store while orders
	 * are out of sync; a test switches storage on purpose, so it allows that, as WooCommerce's filter intends.
	 *
	 * @param array<string, mixed> $options Option values.
	 */
	private function set_storage_options( array $options ): void {
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		foreach ( $options as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		wp_cache_flush();
	}
}
