<?php
/**
 * Unlinks serials when an order or a line is deleted (SPEC §9 #10, F6, §6.5).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Order;

use Performant\SerialNumbers\Serial\Repository;

/**
 * Unlinks; never deletes. A failed write is ignored so WooCommerce's delete never fails because of us.
 * Trash, restore and deleted products have no hook: nothing changes.
 */
final class DeletionWatcher {

	/**
	 * Hook the watcher up.
	 */
	public static function register(): void {
		$watcher = new self( new Repository() );
		add_action( 'woocommerce_before_delete_order', array( $watcher, 'order_deleted' ), 10, 1 );
		add_action( 'before_delete_post', array( $watcher, 'post_deleted' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order_item', array( $watcher, 'line_deleted' ), 10, 1 );
	}

	/**
	 * Constructor.
	 *
	 * @param Repository $repo The serials table.
	 */
	public function __construct( private Repository $repo ) {}

	/**
	 * An order is being deleted (HPOS, or legacy through the order object).
	 *
	 * @param int            $order_id The order.
	 * @param \WC_Order|null $order    The order, when passed.
	 */
	public function order_deleted( $order_id, $order = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( (int) $order_id );
		}
		if ( ! $order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		$this->repo->unlink_order( (int) $order_id );
	}

	/**
	 * A post is being deleted: only a legacy shop_order matters; the type comes from the argument.
	 *
	 * @param int           $post_id The post.
	 * @param \WP_Post|null $post    The post.
	 */
	public function post_deleted( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && 'shop_order' === $post->post_type ) {
			$this->repo->unlink_order( (int) $post_id );
		}
	}

	/**
	 * A line is being removed from an order.
	 *
	 * @param int $item_id The order line.
	 */
	public function line_deleted( $item_id ): void {
		$this->repo->unlink_line( (int) $item_id );
	}
}
