<?php
/**
 * Order\DeletionWatcher: deleted orders and lines unlink serials, never delete (SPEC §6.5, F6).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers the order hooks, on the site's order storage.
 */
class DeletionTest extends WP_UnitTestCase {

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
		$this->made[] = $order;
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



	/**
	 * All rows, ordered, without the ids that change.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function snapshot(): array {
		global $wpdb;
		$table = Table::name();
		return $wpdb->get_results( "SELECT id, serial, serial_key, product_id, status, order_id, order_item_id FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	private function linked_to( int $order_id ): int {
		global $wpdb;
		$table = Table::name();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Assert every row is as before except that order links are gone.
	 *
	 * @param array $before Snapshot before.
	 */
	private function assertUnlinked( array $before ): void {
		$after = $this->snapshot();
		$this->assertCount( count( $before ), $after );
		foreach ( $before as $i => $row ) {
			$row['order_id']      = null;
			$row['order_item_id'] = null;
			$this->assertSame( $row, $after[ $i ] );
		}
	}

	/**
	 * Force-deleting an order unlinks its serials and loses none.
	 */
	public function test_deleting_an_order_unlinks_its_serials() {
		list( $order, $items ) = $this->order( array( 3 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 3 ), 10 );
		$before = $this->snapshot();
		$this->assertCount( 3, $before );

		$order->delete( true );
		$this->assertUnlinked( $before );
	}

	/**
	 * The legacy store's post delete does the same.
	 */
	public function test_deleting_the_order_post_unlinks_its_serials() {
		list( $order, $items ) = $this->order( array( 3 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 3 ), 10 );
		$before = $this->snapshot();

		wp_delete_post( $order->get_id(), true );
		$this->assertUnlinked( $before );
	}

	/**
	 * Removing one line unlinks that line only.
	 */
	public function test_removing_a_line_unlinks_that_line_only() {
		list( $order, $items ) = $this->order( array( 2, 2 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 2, 'A' ), 10 );
		$this->repo->insert_for_line( 2, $order->get_id(), $items[1], $this->serials( 2, 'B' ), 10 );

		$order->remove_item( $items[0] );
		$order->save();

		$this->assertSame( 2, $this->linked_to( $order->get_id() ) );
		$this->assertCount( 4, $this->snapshot() );
		$this->assertSame( 0, $this->repo->find_by_line( $items[0], 1 )['total'] ?? 0 );
	}

	/**
	 * Trash and restore change nothing.
	 */
	public function test_trash_and_restore_change_nothing() {
		list( $order, $items ) = $this->order( array( 2 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 2 ), 10 );
		$before = $this->snapshot();

		$order_id = $order->get_id();
		$order->delete( false );
		$this->assertSame( $before, $this->snapshot() );

		wp_untrash_post( $order_id );
		$this->assertSame( $before, $this->snapshot() );
		$this->assertSame( 2, $this->linked_to( $order_id ) );
	}

	/**
	 * Deleting a product changes nothing.
	 */
	public function test_deleting_a_product_changes_nothing() {
		list( $order, $items ) = $this->order( array( 2 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 2 ), 10 );
		$before = $this->snapshot();

		$product_id = (int) $order->get_item( $items[0] )->get_product_id();
		wp_delete_post( $product_id, true );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * Deleting a refund changes nothing.
	 */
	public function test_deleting_a_refund_changes_nothing() {
		list( $order, $items ) = $this->order( array( 2 ) );
		$this->repo->insert_for_line( 1, $order->get_id(), $items[0], $this->serials( 2 ), 10 );
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 10,
				'line_items' => array(
					$items[0] => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$this->assertNotWPError( $refund );
		$before = $this->snapshot();

		$refund->delete( true );
		$this->assertSame( $before, $this->snapshot() );
	}
}
