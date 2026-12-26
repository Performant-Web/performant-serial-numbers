<?php
/**
 * Marks serials returned when an order is cancelled or refunded (SPEC §9 #9, F4, §6.5).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Order;

use Performant\SerialNumbers\Serial\Repository;

/**
 * Marks or leaves; never deletes. A failed write is ignored so the order change never fails because of us.
 */
final class ReturnsWatcher {

	/**
	 * Hook the watcher up.
	 */
	public static function register(): void {
		$watcher = new self( new LineResolver(), new Repository() );
		add_action( 'woocommerce_order_status_cancelled', array( $watcher, 'order_returned' ) );
		add_action( 'woocommerce_order_status_refunded', array( $watcher, 'order_returned' ) );
		add_action( 'woocommerce_order_refunded', array( $watcher, 'refund_made' ), 10, 1 );
	}

	/**
	 * Constructor.
	 *
	 * @param LineResolver $lines Tracked lines.
	 * @param Repository   $repo  The serials table.
	 */
	public function __construct( private LineResolver $lines, private Repository $repo ) {}

	/**
	 * An order was cancelled or refunded: one UPDATE by order id.
	 *
	 * @param int $order_id The order.
	 */
	public function order_returned( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order && 'shop_order' === $order->get_type() ) {
			$this->repo->mark_order_returned( (int) $order_id );
		}
	}

	/**
	 * A refund was made: lines refunded in full have their serials marked returned; partial refunds change nothing.
	 *
	 * @param int $order_id The order.
	 */
	public function refund_made( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		foreach ( $this->lines->lines( $order ) as $line ) {
			if ( 0 === $line['expected'] ) {
				$this->repo->mark_line_returned( $line['item_id'] );
			}
		}
	}
}
