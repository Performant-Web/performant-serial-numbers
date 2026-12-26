<?php
/**
 * Order\EntryPanel: the script loads on the order edit screen only (SPEC §10).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Order\EntryPanel;
use WP_UnitTestCase;

/**
 * Covers where the assets are enqueued.
 */
class EntryPanelTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wc_get_page_screen_id' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		wp_dequeue_script( EntryPanel::HANDLE );
		wp_deregister_script( EntryPanel::HANDLE );
	}

	public function tear_down() {
		unset( $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	/**
	 * Screens that get the script and screens that do not.
	 *
	 * @return array<string, array{0:string,1:bool}>
	 */
	public static function screens(): array {
		return array(
			'legacy order edit screen' => array( 'shop_order', true ),
			'hpos order edit screen'   => array( 'woocommerce_page_wc-orders', true ),
			'dashboard'                => array( 'dashboard', false ),
			'posts list'               => array( 'edit-post', false ),
			'front end'                => array( '', false ),
		);
	}

	/**
	 * The script is enqueued only on the order screens.
	 *
	 * @dataProvider screens
	 * @param string $screen_id The screen id.
	 * @param bool   $expected  Whether the script is enqueued.
	 */
	public function test_enqueued_only_on_order_screen( string $screen_id, bool $expected ) {
		if ( 'shop_order' === $screen_id || 'woocommerce_page_wc-orders' === $screen_id ) {
			// Match whichever one this site's WooCommerce uses as the order screen.
			$screen_id = wc_get_page_screen_id( 'shop-order' );
		}
		if ( '' !== $screen_id ) {
			set_current_screen( $screen_id );
		}
		( new EntryPanel() )->enqueue();
		$this->assertSame( $expected, wp_script_is( EntryPanel::HANDLE, 'enqueued' ) );
	}
}
