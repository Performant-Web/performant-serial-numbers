<?php
/**
 * Wording and order links for refused serials (SPEC §9 component 7).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Rest;

use Performant\SerialNumbers\Serial\Repository;
use WC_Abstract_Order;
use WC_Order;
use WP_Error;

/**
 * Turns a Repository refusal into the answer's entry. Orders load once per request.
 */
final class Refusals {

	/**
	 * Orders already loaded, by id.
	 *
	 * @var array<int,WC_Abstract_Order|false>
	 */
	private array $orders = array();

	/**
	 * Add message and order link to a refusal.
	 *
	 * @param array<string,mixed> $refusal Reason, serial and maybe order_id.
	 * @param int                 $max     The line's quantity, for over_quantity.
	 * @return array<string,mixed>
	 */
	public function describe( array $refusal, int $max ): array {
		$refusal['message'] = $this->message( $refusal, $max );
		if ( ! empty( $refusal['order_id'] ) ) {
			$url = $this->order_url( (int) $refusal['order_id'] );
			if ( null !== $url ) {
				$refusal['order_url'] = $url;
			}
		}
		return $refusal;
	}

	/**
	 * The words for a refusal reason.
	 *
	 * @param array<string,mixed> $refusal Reason, serial and maybe order_id.
	 * @param int                 $max     The line's quantity.
	 * @return string
	 */
	private function message( array $refusal, int $max ): string {
		switch ( $refusal['reason'] ) {
			case 'repeated':
				return __( 'repeated in this list', 'performant-serial-numbers' );
			case 'over_quantity':
				/* translators: %d: the quantity of the order line. */
				return sprintf( __( "more than the line's quantity (%d)", 'performant-serial-numbers' ), $max );
			case 'duplicate':
				$order = empty( $refusal['order_id'] ) ? null : $this->order( (int) $refusal['order_id'] );
				if ( null === $order ) {
					return __( 'Already shipped (order no longer linked)', 'performant-serial-numbers' );
				}
				/* translators: %s: order number. */
				return sprintf( __( 'Already shipped on order #%s', 'performant-serial-numbers' ), $order->get_order_number() );
			case 'same_line':
				return __( 'already on this line', 'performant-serial-numbers' );
			case 'empty':
				return __( 'empty', 'performant-serial-numbers' );
			case 'too_long':
				return __( 'longer than 80 characters', 'performant-serial-numbers' );
			case 'control':
				return __( 'contains a control character or invalid text', 'performant-serial-numbers' );
			case 'row_cap':
				$cap = (int) apply_filters( 'perfserial_row_cap', Repository::DEFAULT_ROW_CAP );
				/* translators: %s: the row limit. */
				return sprintf( __( 'The serial number limit (%s rows) is reached', 'performant-serial-numbers' ), number_format_i18n( $cap ) );
			case 'busy':
				return __( 'Another save was running; try this one again', 'performant-serial-numbers' );
			default:
				return __( 'could not be saved', 'performant-serial-numbers' );
		}
	}

	/**
	 * Load an order once per request.
	 *
	 * @param int $order_id The order id.
	 * @return WC_Order|null
	 */
	public function order( int $order_id ): ?WC_Order {
		if ( ! array_key_exists( $order_id, $this->orders ) ) {
			$this->orders[ $order_id ] = wc_get_order( $order_id );
		}
		$order = $this->orders[ $order_id ];
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * The order's edit link, only for someone who may edit it.
	 *
	 * @param int $order_id The order id.
	 * @return string|null
	 */
	public function order_url( int $order_id ): ?string {
		$order = $this->order( $order_id );
		if ( null === $order || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			return null;
		}
		return $order->get_edit_order_url();
	}

	/**
	 * Null when the user can edit shop orders; otherwise the 401 or 403.
	 *
	 * @return WP_Error|null
	 */
	public static function deny_unless_manager(): ?WP_Error {
		return current_user_can( 'edit_shop_orders' ) ? null : self::forbidden();
	}

	/**
	 * The 401 (logged out) or 403 error.
	 */
	public static function forbidden(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'performant-serial-numbers' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * The 404.
	 */
	public static function not_found(): WP_Error {
		return new WP_Error( 'perfserial_not_found', __( 'Not found.', 'performant-serial-numbers' ), array( 'status' => 404 ) );
	}

	/**
	 * The error for a refused status change.
	 *
	 * @param array<string,mixed> $refusal From Repository::set_status().
	 * @return WP_Error
	 */
	public static function status_error( array $refusal ): WP_Error {
		switch ( $refusal['reason'] ) {
			case 'duplicate':
				$refusals = new self();
				$data     = array( 'status' => 409 );
				if ( ! empty( $refusal['order_id'] ) ) {
					$data['order_id'] = (int) $refusal['order_id'];
					$url              = $refusals->order_url( (int) $refusal['order_id'] );
					if ( null !== $url ) {
						$data['order_url'] = $url;
					}
				}
				$message = $refusals->describe( $refusal, 0 )['message'];
				return new WP_Error( 'perfserial_duplicate', $message, $data );
			case 'not_found':
				return self::not_found();
			default:
				return new WP_Error( 'perfserial_db_error', __( 'The change could not be saved. Try again.', 'performant-serial-numbers' ), array( 'status' => 500 ) );
		}
	}
}
