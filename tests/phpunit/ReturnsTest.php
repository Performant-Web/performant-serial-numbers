<?php
/**
 * Order\ReturnsWatcher: cancel and refund mark serials returned, never delete (SPEC §6.5, F4).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Order\LineResolver;
use Performant\SerialNumbers\Order\SerialsBox;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers the order hooks, under each order storage.
 */
class ReturnsTest extends WP_UnitTestCase {

	use OrderStorage;

	/**
	 * The serials table.
	 *
	 * @var Repository
	 */
	private Repository $repo;

	/**
	 * Orders and products to remove in tear_down.
	 *
	 * @var array<int, \WC_Data>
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
		$this->restore_order_storage();
		foreach ( $this->made as $object ) {
			$object->delete( true );
		}
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * An order with lines of the given quantities.
	 *
	 * @param int[] $qtys Quantity per line.
	 * @return array{0:WC_Order,1:int[]}
	 */
	private function order( array $qtys ): array {
		$order = new WC_Order();
		foreach ( $qtys as $qty ) {
			$product = new WC_Product_Simple();
			$product->set_name( 'Widget' );
			$product->save();
			$this->made[] = $product;
			$item         = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( $qty );
			$item->set_total( 10 * $qty );
			$order->add_item( $item );
		}
		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();
		$this->track_order( $order );
		return array( $order, array_map( 'intval', array_keys( $order->get_items() ) ) );
	}

	private function serials( int $n, string $prefix = 'S' ): array {
		$out = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$out[] = $prefix . $i;
		}
		return $out;
	}

	private function rows(): int {
		global $wpdb;
		$table = Table::name();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	private function status_count( string $status, int $item_id ): int {
		global $wpdb;
		$table = Table::name();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s AND order_item_id = %d", $status, $item_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Cancelled or refunded: one UPDATE, no row lost.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_cancel_and_refund_status_mark_all_in_one_update( string $mode ) {
		$this->use_order_storage( $mode );
		foreach ( array( 'cancelled', 'refunded' ) as $status ) {
			list( $order, $items ) = $this->order( array( 200 ) );
			$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 200, $status ), 300 );
			$before  = $this->rows();
			$updates = 0;
			$counter = function ( $sql ) use ( &$updates ) {
				if ( 0 === stripos( ltrim( $sql ), 'UPDATE ' . Table::name() ) ) {
					++$updates;
				}
				return $sql;
			};
			add_filter( 'query', $counter );
			$order->set_status( $status );
			$order->save();
			remove_filter( 'query', $counter );

			$this->assertSame( 1, $updates, $status );
			$this->assertSame( 200, $this->status_count( 'returned', $items[0] ), $status );
			$this->assertSame( $before, $this->rows(), $status );
		}
	}

	/**
	 * A partial refund changes nothing; a full line refund marks that line only.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_line_refunds( string $mode ) {
		$this->use_order_storage( $mode );
		list( $order, $items ) = $this->order( array( 3, 2 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 3, 'A' ), 10 );
		$this->repo->insert_for_line( 2, $order->get_id(), $items[1], $this->serials( 2, 'B' ), 10 );
		$before = $this->rows();

		$this->refund( $order, $items[0], 1 );
		$this->assertSame( 3, $this->status_count( 'shipped', $items[0] ) );

		$this->refund( $order, $items[0], 2 );
		$this->assertSame( 3, $this->status_count( 'returned', $items[0] ) );
		$this->assertSame( 2, $this->status_count( 'shipped', $items[1] ) );
		$this->assertSame( $before, $this->rows() );
	}

	/**
	 * Counts how often each hook fires, with a spy after the watcher's own handlers (priority 99).
	 *
	 * @param string[] $hooks Hook names.
	 * @return \ArrayObject<string,int>
	 */
	private function spy( array $hooks ): \ArrayObject {
		$counts = new \ArrayObject();
		foreach ( $hooks as $hook ) {
			$counts[ $hook ] = 0;
			add_action(
				$hook,
				function () use ( $counts, $hook ) {
					++$counts[ $hook ];
				},
				99
			);
		}
		return $counts;
	}

	/**
	 * Each change fires each watched hook once, and still writes with one UPDATE.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_each_hook_fires_once_per_change( string $mode ) {
		$this->use_order_storage( $mode );
		$hooks = array( 'woocommerce_order_status_cancelled', 'woocommerce_order_status_refunded', 'woocommerce_order_refunded' );
		$zero  = array_fill_keys( $hooks, 0 );

		// Cancel.
		list( $order, $items ) = $this->order( array( 2 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 2, 'C' ), 10 );
		$counts = $this->spy( $hooks );
		$order->set_status( 'cancelled' );
		$order->save();
		$this->assertSame( array_merge( $zero, array( 'woocommerce_order_status_cancelled' => 1 ) ), $counts->getArrayCopy(), 'cancel' );

		// Partial refund, then a full refund of one line of two.
		list( $order, $items ) = $this->order( array( 3, 2 ) );
		$counts                = $this->spy( $hooks );
		$this->refund( $order, $items[0], 1 );
		$this->assertSame( array_merge( $zero, array( 'woocommerce_order_refunded' => 1 ) ), $counts->getArrayCopy(), 'partial refund' );
		$this->remove_spies( $hooks );

		$counts = $this->spy( $hooks );
		$this->refund( $order, $items[0], 2 );
		$this->assertSame( array_merge( $zero, array( 'woocommerce_order_refunded' => 1 ) ), $counts->getArrayCopy(), 'line refund' );
		$this->remove_spies( $hooks );

		// Full refund of the order.
		list( $order, $items ) = $this->order( array( 2 ) );
		$this->repo->insert_for_line( 2, $order->get_id(), $items[0], $this->serials( 2, 'F' ), 10 );
		$updates = 0;
		$counter = function ( $sql ) use ( &$updates ) {
			if ( 0 === stripos( ltrim( $sql ), 'UPDATE ' . Table::name() ) ) {
				++$updates;
			}
			return $sql;
		};
		$counts  = $this->spy( $hooks );
		add_filter( 'query', $counter );
		$this->refund( $order, $items[0], 2 );
		remove_filter( 'query', $counter );
		$this->assertSame( 'refunded', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame(
			array_merge(
				$zero,
				array(
					'woocommerce_order_status_refunded' => 1,
					'woocommerce_order_refunded'        => 1,
				)
			),
			$counts->getArrayCopy(),
			'full refund'
		);
		$this->assertSame( 2, $this->status_count( 'returned', $items[0] ) );
		// Two different hooks each fire once and each writes once (order, then line); neither repeats.
		$this->assertSame( 2, $updates, 'one UPDATE per hook for the full refund' );
	}

	/**
	 * Remove the spies added by spy(), so the next change is counted alone.
	 *
	 * @param string[] $hooks Hook names.
	 */
	private function remove_spies( array $hooks ): void {
		global $wp_filter;
		foreach ( $hooks as $hook ) {
			if ( isset( $wp_filter[ $hook ] ) ) {
				unset( $wp_filter[ $hook ]->callbacks[99] );
			}
		}
	}

	private function refund( WC_Order $order, int $item, int $qty ): void {
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 10 * $qty,
				'line_items' => array(
					$item => array(
						'qty'          => $qty,
						'refund_total' => 10 * $qty,
					),
				),
			)
		);
		$this->assertNotWPError( $refund );
	}

	/**
	 * Setting a cancelled order back keeps the rows returned, and the box says so.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_status_set_back_keeps_rows_and_box_notes_it( string $mode ) {
		$this->use_order_storage( $mode );
		list( $order, $items ) = $this->order( array( 2 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 2 ), 10 );
		$before = $this->rows();
		$note   = 'Some serials on this order are marked returned';

		$order->set_status( 'cancelled' );
		$order->save();
		$this->assertStringNotContainsString( $note, $this->box( $order->get_id() ) );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'processing' );
		$order->save();
		$this->assertSame( 2, $this->status_count( 'returned', $items[0] ) );
		$this->assertSame( $before, $this->rows() );
		$this->assertStringContainsString( $note, $this->box( $order->get_id() ) );
	}

	private function box( int $order_id ): string {
		ob_start();
		( new SerialsBox( new LineResolver(), new Repository() ) )->render( wc_get_order( $order_id ) );
		return (string) ob_get_clean();
	}
}
