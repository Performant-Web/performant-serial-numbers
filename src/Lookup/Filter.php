<?php
/**
 * The perfserial_lookup filter: other plugins look a serial up by key (SPEC F8, §9 #12).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Lookup;

use Performant\SerialNumbers\Serial\Key;
use Performant\SerialNumbers\Serial\Repository;

/**
 * Answers the filter from our table. Returns only the fields in SPEC F8: never a name, email, address or
 * order item id, because the callers are other plugins and their screens.
 */
final class Filter {

	public const LIMIT = 20;

	/**
	 * Hook the filter up. Runs on every load, so a caller learns the plugin is there even without WooCommerce.
	 */
	public static function register(): void {
		add_filter( 'perfserial_lookup', array( self::class, 'lookup' ), 10, 3 );
	}

	/**
	 * Matches for a serial, newest first, at most 20.
	 *
	 * @param mixed $result     What an earlier callback returned. Replaced: this plugin owns the data.
	 * @param mixed $serial     What the caller typed; anything but a usable string gives no matches.
	 * @param mixed $product_id The product, or 0 for any.
	 * @return list<array{serial:string, product_id:int, order_id:int|null, order_date:string|null, status:string}>
	 */
	public static function lookup( $result = null, $serial = '', $product_id = 0 ): array {
		if ( ! is_string( $serial ) ) {
			return array();
		}
		$key = Key::of( $serial );
		if ( '' === $key ) {
			return array();
		}

		$rows = ( new Repository() )->find_by_key( $key, absint( $product_id ), self::LIMIT );
		return array_map( fn( array $row ) => self::to_match( $row ), $rows );
	}

	/**
	 * One row as the filter's documented match.
	 *
	 * @param array<string,mixed> $row A row from Repository::find_by_key().
	 * @return array{serial:string, product_id:int, order_id:int|null, order_date:string|null, status:string}
	 */
	private static function to_match( array $row ): array {
		$order_id = null === $row['order_id'] ? null : (int) $row['order_id'];
		return array(
			'serial'     => (string) $row['serial'],
			'product_id' => (int) $row['product_id'],
			'order_id'   => $order_id,
			'order_date' => self::order_date( $order_id ),
			'status'     => (string) $row['status'],
		);
	}

	/**
	 * The order's creation date in ISO 8601 with the site's offset; null when there is no such order.
	 *
	 * @param int|null $order_id The order, or null for an unlinked serial.
	 * @return string|null
	 */
	private static function order_date( ?int $order_id ): ?string {
		if ( null === $order_id || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order   = wc_get_order( $order_id );
		$created = $order instanceof \WC_Order ? $order->get_date_created() : null;
		return $created ? $created->format( DATE_ATOM ) : null;
	}
}
