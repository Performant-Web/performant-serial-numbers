<?php
/**
 * The personal-data exporter for serial numbers.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Privacy;

use Performant\SerialNumbers\Serial\Repository;

/**
 * Exports the serials of a person's orders (SPEC F7, CORE C13). A serial is personal data only through its
 * order's customer, so the person's orders are found first, through WooCommerce's own functions (§6.3),
 * 20 a page; the Eraser pages the same way.
 */
final class Exporter {

	public const KEY = 'performant-serial-numbers';

	public const ORDERS_PER_PAGE = 20;

	/**
	 * Hook into WordPress's exporters.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add' ) );
	}

	/**
	 * Add ours to the list.
	 *
	 * @param mixed $exporters The exporters.
	 * @return array<string,mixed>
	 */
	public static function add( $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Serial numbers', 'performant-serial-numbers' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * One page of the person's serials.
	 *
	 * @param string $email The person's email.
	 * @param int    $page  1-based page.
	 * @return array{data: list<array<string,mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$orders = self::order_ids( (string) $email, (int) $page );
		$data   = array();
		foreach ( ( new Repository() )->find_by_orders( $orders['ids'] ) as $row ) {
			$data[] = array(
				'group_id'    => 'perfserial-serials',
				'group_label' => __( 'Serial numbers', 'performant-serial-numbers' ),
				'item_id'     => 'perfserial-' . (int) $row['id'],
				'data'        => self::fields( $row ),
			);
		}
		return array(
			'data' => $data,
			'done' => $orders['done'],
		);
	}

	/**
	 * The ids of one page of the person's orders: by billing email and, for a registered customer, by
	 * customer id, each 20 a page, every status. An order matching both is kept once, in the email list.
	 *
	 * @param string $email The person's email.
	 * @param int    $page  1-based page.
	 * @return array{ids: list<int>, done: bool}
	 */
	public static function order_ids( string $email, int $page ): array {
		$email = trim( $email );
		if ( '' === $email ) {
			return array(
				'ids'  => array(),
				'done' => true,
			);
		}
		$by_email = self::orders( array( 'billing_email' => $email ), $page, 'ids' );
		$ids      = array_map( 'intval', $by_email );
		$done     = count( $by_email ) < self::ORDERS_PER_PAGE;

		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$by_customer = self::orders( array( 'customer_id' => $user->ID ), $page, 'objects' );
			$done        = $done && count( $by_customer ) < self::ORDERS_PER_PAGE;
			foreach ( $by_customer as $order ) {
				// Those with this billing email come through the email list, on its own page.
				if ( $order instanceof \WC_Order && 0 !== strcasecmp( $order->get_billing_email(), $email ) ) {
					$ids[] = (int) $order->get_id();
				}
			}
		}
		return array(
			'ids'  => array_values( array_unique( $ids ) ),
			'done' => $done,
		);
	}

	/**
	 * One page of orders matching a query, oldest id first, in any status including trash.
	 *
	 * @param array<string,mixed> $criteria billing_email or customer_id.
	 * @param int                 $page     1-based page.
	 * @param string              $shape    'ids' or 'objects'.
	 * @return array<int, mixed>
	 */
	private static function orders( array $criteria, int $page, string $shape ): array {
		$orders = wc_get_orders(
			array_merge(
				array(
					'type'    => 'shop_order',
					'status'  => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
					'limit'   => self::ORDERS_PER_PAGE,
					'page'    => max( 1, $page ),
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => $shape,
				),
				$criteria
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * The exported fields of one row.
	 *
	 * @param array<string,mixed> $row The row.
	 * @return list<array{name:string, value:string}>
	 */
	private static function fields( array $row ): array {
		$product = wc_get_product( (int) $row['product_id'] );
		$order   = wc_get_order( (int) $row['order_id'] );
		return array(
			array(
				'name'  => __( 'Serial', 'performant-serial-numbers' ),
				'value' => (string) $row['serial'],
			),
			array(
				'name'  => __( 'Product', 'performant-serial-numbers' ),
				/* translators: %d: product id */
				'value' => $product ? $product->get_name() : sprintf( __( 'deleted product #%d', 'performant-serial-numbers' ), (int) $row['product_id'] ),
			),
			array(
				'name'  => __( 'Order', 'performant-serial-numbers' ),
				'value' => $order instanceof \WC_Order ? $order->get_order_number() : (string) $row['order_id'],
			),
			array(
				'name'  => __( 'Status', 'performant-serial-numbers' ),
				'value' => 'returned' === $row['status'] ? __( 'Returned', 'performant-serial-numbers' ) : __( 'Shipped', 'performant-serial-numbers' ),
			),
		);
	}
}
