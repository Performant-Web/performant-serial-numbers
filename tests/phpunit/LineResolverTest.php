<?php
/**
 * Order\LineResolver: tracked lines, expected counts and product ids.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Order\LineResolver;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WP_UnitTestCase;

/**
 * Covers the line resolver.
 */
class LineResolverTest extends WP_UnitTestCase {

	use OrderStorage;

	/**
	 * Orders and products to remove in tear_down.
	 *
	 * @var array<int, \WC_Data>
	 */
	private array $made = array();

	/**
	 * The refund hooks as found, put back in tear_down so later classes see them.
	 *
	 * @var array<string, mixed>
	 */
	private array $saved_hooks = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		// These tests have no serials table; refunds here must not reach the returns watcher.
		global $wp_filter;
		foreach ( array( 'woocommerce_order_refunded', 'woocommerce_order_status_refunded' ) as $hook ) {
			$this->saved_hooks[ $hook ] = isset( $wp_filter[ $hook ] ) ? clone $wp_filter[ $hook ] : null;
			remove_all_actions( $hook );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
	}

	public function tear_down() {
		// Creating the HPOS tables commits, so remove what the test made before the storage is restored.
		foreach ( $this->made as $object ) {
			$object->delete( true );
		}
		$this->made = array();
		$this->restore_order_storage();
		global $wp_filter;
		foreach ( $this->saved_hooks as $hook => $saved ) {
			if ( null === $saved ) {
				unset( $wp_filter[ $hook ] );
			} else {
				$wp_filter[ $hook ] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Putting back what set_up removed.
			}
		}
		$this->saved_hooks = array();
		RealTables::clean_site();
		parent::tear_down();
	}

	private function simple_product(): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_regular_price( '10' );
		$product->save();
		$this->made[] = $product;
		return $product;
	}

	/**
	 * Make a pending order with one line per product and quantity.
	 *
	 * @param array<int, array{0:\WC_Product,1:int}> $lines Product and quantity pairs.
	 * @return WC_Order
	 */
	private function order( array $lines ): WC_Order {
		$order = new WC_Order();
		foreach ( $lines as $line ) {
			$item = new WC_Order_Item_Product();
			$item->set_product( $line[0] );
			$item->set_quantity( $line[1] );
			$item->set_total( 10 * $line[1] );
			$order->add_item( $item );
		}
		$order->calculate_totals();
		$order->save();
		$this->made[] = $order;
		return $order;
	}

	/**
	 * Refund units of one line, at 10 each.
	 *
	 * @param WC_Order $order   The order.
	 * @param int      $item_id The line item id.
	 * @param int      $qty     Units to refund.
	 * @return \WC_Order_Refund|\WP_Error
	 */
	private function refund( WC_Order $order, int $item_id, int $qty ) {
		return wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 10 * $qty,
				'line_items' => array(
					$item_id => array(
						'qty'          => $qty,
						'refund_total' => 10 * $qty,
					),
				),
			)
		);
	}

	private function first_item_id( WC_Order $order ): int {
		$items = $order->get_items( 'line_item' );
		return (int) array_key_first( $items );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_simple_line_has_quantity_and_product_id( string $mode ): void {
		$this->use_order_storage( $mode );
		$product = $this->simple_product();
		$order   = $this->order( array( array( $product, 20 ) ) );

		$lines = ( new LineResolver() )->lines( $order );

		$this->assertCount( 1, $lines );
		$this->assertSame( 20, $lines[0]['expected'] );
		$this->assertSame( $product->get_id(), $lines[0]['product_id'] );
		$this->assertSame( $this->first_item_id( $order ), $lines[0]['item_id'] );
		$this->assertTrue( $lines[0]['accepts_new'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_variation_line_uses_the_variation_id( string $mode ): void {
		$this->use_order_storage( $mode );
		$variable = new WC_Product_Variable();
		$variable->set_name( 'Variable' );
		$variable->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $variable->get_id() );
		$variation->set_regular_price( '5' );
		$variation->save();
		$order = $this->order( array( array( $variation, 2 ) ) );

		$lines = ( new LineResolver() )->lines( $order );

		$this->assertSame( $variation->get_id(), $lines[0]['product_id'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_virtual_fee_and_shipping_lines_are_absent( string $mode ): void {
		$this->use_order_storage( $mode );
		$virtual = $this->simple_product();
		$virtual->set_virtual( true );
		$virtual->save();
		$order = $this->order( array( array( $virtual, 1 ) ) );
		$order->add_item( new WC_Order_Item_Fee() );
		$order->add_item( new WC_Order_Item_Shipping() );
		$order->save();

		$this->assertSame( array(), ( new LineResolver() )->lines( $order ) );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_refunds_reduce_expected( string $mode ): void {
		$this->use_order_storage( $mode );
		$product = $this->simple_product();
		$order   = $this->order( array( array( $product, 3 ) ) );
		$item_id = $this->first_item_id( $order );

		$this->refund( $order, $item_id, 1 );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 2, ( new LineResolver() )->lines( $order )[0]['expected'] );

		$this->refund( $order, $item_id, 2 );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 0, ( new LineResolver() )->lines( $order )[0]['expected'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_filter_can_drop_and_add_lines( string $mode ): void {
		$this->use_order_storage( $mode );
		$product = $this->simple_product();
		$virtual = $this->simple_product();
		$virtual->set_virtual( true );
		$virtual->save();
		$order = $this->order( array( array( $product, 1 ), array( $virtual, 1 ) ) );

		$drop = static function ( $tracked, $p ) use ( $product ) {
			return $p->get_id() === $product->get_id() ? false : $tracked;
		};
		add_filter( 'perfserial_tracked_product', $drop, 10, 2 );
		$lines = ( new LineResolver() )->lines( $order );
		remove_filter( 'perfserial_tracked_product', $drop, 10 );
		$this->assertCount( 0, $lines );

		add_filter( 'perfserial_tracked_product', '__return_true' );
		$lines = ( new LineResolver() )->lines( $order );
		remove_filter( 'perfserial_tracked_product', '__return_true' );
		$this->assertCount( 2, $lines );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_deleted_product_line_accepts_no_new_serials( string $mode ): void {
		$this->use_order_storage( $mode );
		$product = $this->simple_product();
		$order   = $this->order( array( array( $product, 2 ) ) );
		wp_delete_post( $product->get_id(), true );
		$order = wc_get_order( $order->get_id() );

		$lines = ( new LineResolver() )->lines( $order );

		$this->assertCount( 1, $lines );
		$this->assertFalse( $lines[0]['accepts_new'] );
		$this->assertSame( '', $lines[0]['sku'] );
		$this->assertSame( 2, $lines[0]['expected'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_refund_object_and_unknown_item_give_nothing( string $mode ): void {
		$this->use_order_storage( $mode );
		$product = $this->simple_product();
		$order   = $this->order( array( array( $product, 3 ) ) );
		$refund  = $this->refund( $order, $this->first_item_id( $order ), 1 );

		$this->assertNotWPError( $refund );
		$resolver = new LineResolver();
		$this->assertSame( array(), $resolver->lines( $refund ) );
		$this->assertNull( $resolver->line( 999999 ) );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_line_returns_the_row_with_order_id( string $mode ): void {
		$this->use_order_storage( $mode );
		$product = $this->simple_product();
		$order   = $this->order( array( array( $product, 4 ) ) );
		$item_id = $this->first_item_id( $order );

		$line = ( new LineResolver() )->line( $item_id );

		$this->assertNotNull( $line );
		$this->assertSame( $order->get_id(), $line['order_id'] );
		$this->assertSame( 4, $line['expected'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_line_is_null_for_an_untracked_line( string $mode ): void {
		$this->use_order_storage( $mode );
		$virtual = $this->simple_product();
		$virtual->set_virtual( true );
		$virtual->save();
		$order = $this->order( array( array( $virtual, 1 ) ) );

		$this->assertNull( ( new LineResolver() )->line( $this->first_item_id( $order ) ) );
	}
}
