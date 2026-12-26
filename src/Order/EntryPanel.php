<?php
/**
 * The entry panel's script and style, on the order edit screen only (SPEC §9 #6, §10).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Order;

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
	 * Enqueue on the order edit screen (HPOS or legacy) and nowhere else.
	 */
	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! function_exists( 'wc_get_page_screen_id' ) || wc_get_page_screen_id( 'shop-order' ) !== $screen->id ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/entry-panel.css', PERFSERIAL_FILE ), array(), PERFSERIAL_VERSION );
		wp_enqueue_script( self::HANDLE . '-csv', plugins_url( 'assets/js/csv-read.js', PERFSERIAL_FILE ), array( 'wp-i18n' ), PERFSERIAL_VERSION, true );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/entry-panel.js', PERFSERIAL_FILE ), array( 'wp-api-fetch', 'wp-i18n', self::HANDLE . '-csv' ), PERFSERIAL_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'performant-serial-numbers' );
		wp_set_script_translations( self::HANDLE . '-csv', 'performant-serial-numbers' );
	}
}
