<?php
/**
 * The entry panel's script and style, on the order edit screen only (SPEC §9 #6, §10).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Order;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Enqueues the panel's assets. The panel itself is built in the browser from the box's buttons.
 */
final class EntryPanel {

	public const HANDLE = 'perfserial-entry-panel';

	/**
	 * Hook the assets up.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( new self(), 'enqueue' ) );
	}

	/**
	 * Whether this screen is an order edit or new-order screen (HPOS or legacy).
	 *
	 * @param string $screen_id       The current screen id.
	 * @param string $order_screen_id The order screen id for this store.
	 * @param string $action          The request's action, or '' when none.
	 * @param bool   $hpos            Whether WooCommerce's authoritative store is HPOS.
	 */
	public static function is_order_edit( string $screen_id, string $order_screen_id, string $action, bool $hpos ): bool {
		if ( $screen_id !== $order_screen_id ) {
			return false;
		}
		// HPOS uses one screen for the orders list and the edit screen; only the action tells them apart.
		if ( ! $hpos ) {
			return true;
		}
		return in_array( $action, array( 'edit', 'new' ), true );
	}

	/**
	 * Enqueue on the order edit screen (HPOS or legacy) and nowhere else.
	 */
	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! function_exists( 'wc_get_page_screen_id' ) ) {
			return;
		}
		// Read-only: the action only picks which screen this is; nothing is changed by it.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		// WooCommerce's own answer, as SearchScreen and Diagnostics ask it: no screen id is hard-coded here.
		$hpos = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
		if ( ! self::is_order_edit( $screen->id, wc_get_page_screen_id( 'shop-order' ), $action, $hpos ) ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/entry-panel.css', PERFSERIAL_FILE ), array(), PERFSERIAL_VERSION );
		wp_enqueue_script( self::HANDLE . '-csv', plugins_url( 'assets/js/csv-read.js', PERFSERIAL_FILE ), array( 'wp-i18n' ), PERFSERIAL_VERSION, true );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/entry-panel.js', PERFSERIAL_FILE ), array( 'wp-api-fetch', 'wp-i18n', self::HANDLE . '-csv' ), PERFSERIAL_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'performant-serial-numbers' );
		wp_set_script_translations( self::HANDLE . '-csv', 'performant-serial-numbers' );
	}
}
