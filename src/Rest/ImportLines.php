<?php
/**
 * Maps (order number, SKU) pairs to order lines for the supplier import (SPEC §8 F12, §9 component 7).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Rest;

use Performant\SerialNumbers\Order\LineResolver;
use Performant\SerialNumbers\Serial\Repository;
use WC_Order;

/**
 * Reads only: stores nothing. Orders load through WooCommerce's functions, once per distinct number.
 */
final class ImportLines {

	/**
	 * Line lookups.
	 *
	 * @var LineResolver
	 */
	private LineResolver $lines;

	/**
	 * Serials table access.
	 *
	 * @var Repository
	 */
	private Repository $repo;

	/**
	 * Orders by number: the order, its tracked lines and its shipped counts, or null.
	 *
	 * @var array<string,array{order:WC_Order,lines:array<int,array<string,mixed>>,counts:array<int,int>}|null>
	 */
	private array $cache = array();

	/**
	 * Build with the collaborators.
	 *
	 * @param Repository   $repo  Serials table access.
	 * @param LineResolver $lines Line lookups.
	 */
	public function __construct( Repository $repo, LineResolver $lines ) {
		$this->repo  = $repo;
		$this->lines = $lines;
	}

	/**
	 * Resolve every row, in request order.
	 *
	 * @param array<int,mixed> $rows Each { order, sku }.
	 * @return array<int,array<string,mixed>>
	 */
	public function resolve( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$row   = is_array( $row ) ? $row : array();
			$out[] = $this->resolve_row( (string) ( $row['order'] ?? '' ), (string) ( $row['sku'] ?? '' ) );
		}
		return $out;
	}

	/**
	 * One row's answer.
	 *
	 * @param string $order_cell The order number as given.
	 * @param string $sku_cell   The SKU as given.
	 * @return array<string,mixed>
	 */
	private function resolve_row( string $order_cell, string $sku_cell ): array {
		$sku    = trim( $sku_cell );
		$number = trim( $order_cell );
		if ( str_starts_with( $number, '#' ) ) {
			$number = substr( $number, 1 );
		}
		$base  = array(
			'order'    => $order_cell,
			'sku'      => $sku_cell,
			'item_id'  => null,
			'order_id' => null,
			'entered'  => 0,
			'expected' => 0,
		);
		$found = $this->order_for( $number );
		if ( null === $found ) {
			/* translators: %s: the order number from the file. */
			return $base + $this->refusal( 'no_order', sprintf( __( 'No order #%s', 'performant-serial-numbers' ), $number ) );
		}
		$matches = array_values(
			array_filter(
				$found['lines'],
				static fn( array $line ): bool => '' !== $sku && $line['sku'] === $sku
			)
		);
		if ( 1 !== count( $matches ) ) {
			return $base + ( 0 === count( $matches ) ? $this->no_line( $sku, $number ) : $this->many_lines( $sku, $number ) );
		}
		$item_id = $matches[0]['item_id'];
		return array(
			'order'    => $order_cell,
			'sku'      => $sku_cell,
			'item_id'  => $item_id,
			'order_id' => (int) $found['order']->get_id(),
			'entered'  => $found['counts'][ $item_id ] ?? 0,
			'expected' => $matches[0]['expected'],
		);
	}

	/**
	 * Reason and message for a SKU that is not a tracked line.
	 *
	 * @param string $sku    The SKU.
	 * @param string $number The order number.
	 * @return array<string,string>
	 */
	private function no_line( string $sku, string $number ): array {
		/* translators: 1: SKU, 2: order number. */
		return $this->refusal( 'no_line', sprintf( __( 'SKU %1$s is not a line of order #%2$s that needs serial numbers', 'performant-serial-numbers' ), $sku, $number ) );
	}

	/**
	 * Reason and message for a SKU on several lines.
	 *
	 * @param string $sku    The SKU.
	 * @param string $number The order number.
	 * @return array<string,string>
	 */
	private function many_lines( string $sku, string $number ): array {
		/* translators: 1: SKU, 2: order number. */
		return $this->refusal( 'many_lines', sprintf( __( 'SKU %1$s is on more than one line of order #%2$s: enter these on the order screen', 'performant-serial-numbers' ), $sku, $number ) );
	}

	/**
	 * A refusal's fields.
	 *
	 * @param string $reason  The reason code.
	 * @param string $message The words.
	 * @return array<string,string>
	 */
	private function refusal( string $reason, string $message ): array {
		return array(
			'reason'  => $reason,
			'message' => $message,
		);
	}

	/**
	 * The order for a number, with its lines and counts; null when it is unknown, not ours or not editable.
	 *
	 * @param string $number The order number, digits only.
	 * @return array{order:WC_Order,lines:array<int,array<string,mixed>>,counts:array<int,int>}|null
	 */
	private function order_for( string $number ): ?array {
		if ( array_key_exists( $number, $this->cache ) ) {
			return $this->cache[ $number ];
		}
		$this->cache[ $number ] = $this->load( $number );
		return $this->cache[ $number ];
	}

	/**
	 * Load one order.
	 *
	 * @param string $number The order number.
	 * @return array{order:WC_Order,lines:array<int,array<string,mixed>>,counts:array<int,int>}|null
	 */
	private function load( string $number ): ?array {
		if ( '' === $number || ! ctype_digit( $number ) || (int) $number <= 0 ) {
			return null;
		}
		$order = wc_get_order( (int) $number );
		if ( ! $order instanceof WC_Order
			|| (string) $order->get_order_number() !== $number
			|| in_array( $order->get_status(), array( 'trash', 'checkout-draft' ), true )
			|| ! current_user_can( 'edit_shop_order', $order->get_id() )
		) {
			return null;
		}
		$lines = $this->lines->lines( $order );
		return array(
			'order'  => $order,
			'lines'  => $lines,
			'counts' => $lines ? $this->repo->count_by_order( $order->get_id() ) : array(),
		);
	}
}
