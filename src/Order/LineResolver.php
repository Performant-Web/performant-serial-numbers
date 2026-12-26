<?php
/**
 * Which lines of an order take serials, how many, and under which product id (SPEC §9 #8, §8).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Order;

use WC_Abstract_Order;
use WC_Order_Item_Product;
use WC_Product;

/**
 * Reads orders only through WooCommerce's functions (SPEC §6.3); no database access of its own.
 */
final class LineResolver {

	/**
	 * The lines of an order that list serials. Anything but a shop_order gives an empty list.
	 *
	 * @param WC_Abstract_Order $order The order.
	 * @return list<array{ item_id:int, product_id:int, name:string, sku:string, expected:int, accepts_new:bool }>
	 */
	public function lines( WC_Abstract_Order $order ): array {
		if ( 'shop_order' !== $order->get_type() ) {
			return array();
		}
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$line = $this->line_for( $order, $item );
			if ( null !== $line ) {
				$lines[] = $line;
			}
		}
		return $lines;
	}

	/**
	 * One line by its order item id, plus its order id; null when it takes no serials.
	 *
	 * A line whose product was deleted is still returned (with accepts_new false).
	 *
	 * @param int $order_item_id The order item id.
	 * @return array{ item_id:int, product_id:int, name:string, sku:string, expected:int, accepts_new:bool, order_id:int }|null
	 */
	public function line( int $order_item_id ): ?array {
		$order_id = (int) wc_get_order_id_by_order_item_id( $order_item_id );
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Abstract_Order ) {
			return null;
		}
		foreach ( $this->lines( $order ) as $line ) {
			if ( $line['item_id'] === $order_item_id ) {
				$line['order_id'] = $order_id;
				return $line;
			}
		}
		return null;
	}

	/**
	 * The line's data, or null when it is not tracked.
	 *
	 * @param WC_Abstract_Order     $order The order.
	 * @param WC_Order_Item_Product $item  The line item.
	 * @return array{ item_id:int, product_id:int, name:string, sku:string, expected:int, accepts_new:bool }|null
	 */
	private function line_for( WC_Abstract_Order $order, WC_Order_Item_Product $item ): ?array {
		$variation_id = (int) $item->get_variation_id();
		$product_id   = $variation_id > 0 ? $variation_id : (int) $item->get_product_id();
		// WooCommerce returns the refunded quantity as a negative number.
		$expected = max( 0, (int) $item->get_quantity() - (int) abs( $order->get_qty_refunded_for_item( $item->get_id() ) ) );
		$product  = $item->get_product();

		if ( $product instanceof WC_Product ) {
			$tracked = ! $product->is_virtual();
			/**
			 * Whether a product's order lines take serials. Virtual products are off by default.
			 *
			 * @param bool       $tracked Whether the line is tracked.
			 * @param WC_Product $product The product (the variation for a variation line).
			 */
			if ( ! apply_filters( 'perfserial_tracked_product', $tracked, $product ) ) {
				return null;
			}
			$name = (string) $item->get_name();
			$sku  = (string) $product->get_sku();
			$new  = true;
		} else {
			$name = (string) $item->get_name();
			$sku  = '';
			$new  = false;
		}

		return array(
			'item_id'     => (int) $item->get_id(),
			'product_id'  => $product_id,
			'name'        => $name,
			'sku'         => $sku,
			'expected'    => $expected,
			'accepts_new' => $new,
		);
	}
}
