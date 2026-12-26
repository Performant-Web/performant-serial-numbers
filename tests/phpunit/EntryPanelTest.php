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

	use OrderStorage;

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wc_get_page_screen_id' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		wp_dequeue_script( EntryPanel::HANDLE );
		wp_deregister_script( EntryPanel::HANDLE );
	}

	public function tear_down() {
		$this->restore_order_storage();
		RealTables::clean_site();
		unset( $GLOBALS['current_screen'], $_GET['action'] );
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
			// On HPOS the edit screen is told apart from the list by its action.
			$_GET['action'] = 'edit';
		}
		if ( '' !== $screen_id ) {
			set_current_screen( $screen_id );
		}
		( new EntryPanel() )->enqueue();
		$this->assertSame( $expected, wp_script_is( EntryPanel::HANDLE, 'enqueued' ) );
	}

	/**
	 * HPOS shares one screen id between the orders list and the edit screen; the action tells them apart.
	 *
	 * @return array<string, array{0:string,1:string,2:string,3:bool,4:bool}>
	 */
	public static function order_screens(): array {
		$hpos = 'woocommerce_page_wc-orders';
		return array(
			'hpos edit'           => array( $hpos, $hpos, 'edit', true, true ),
			'hpos new order'      => array( $hpos, $hpos, 'new', true, true ),
			'hpos orders list'    => array( $hpos, $hpos, '', true, false ),
			'hpos list with list' => array( $hpos, $hpos, 'list', true, false ),
			'legacy order edit'   => array( 'shop_order', 'shop_order', '', false, true ),
			'legacy orders list'  => array( 'edit-shop_order', 'shop_order', '', false, false ),
			'dashboard'           => array( 'dashboard', 'shop_order', '', false, false ),
		);
	}

	/**
	 * Only the order edit and new-order screens count as the order screen.
	 *
	 * @dataProvider order_screens
	 * @param string $screen_id       The current screen id.
	 * @param string $order_screen_id The order screen id for this store (legacy or HPOS).
	 * @param string $action          The request's action, or '' when none.
	 * @param bool   $hpos            Whether WooCommerce's authoritative store is HPOS.
	 * @param bool   $expected        Whether the panel belongs on this screen.
	 */
	public function test_order_edit_screen_is_told_apart_from_the_list( string $screen_id, string $order_screen_id, string $action, bool $hpos, bool $expected ) {
		$this->assertSame( $expected, EntryPanel::is_order_edit( $screen_id, $order_screen_id, $action, $hpos ) );
	}

	/**
	 * Through enqueue(), the screen ids and the store come from WooCommerce, not from literals: the panel
	 * loads on the edit screen in both stores, and not on the orders list.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_enqueue_follows_the_store_in_use( string $mode ): void {
		$this->use_order_storage( $mode );
		$edit = wc_get_page_screen_id( 'shop-order' );
		$list = 'legacy' === $mode ? 'edit-shop_order' : $edit;
		$this->assertTrue( $this->enqueued_on( $edit, 'edit' ), "$mode: edit screen" );
		$this->assertFalse( $this->enqueued_on( $list, '' ), "$mode: orders list" );
	}

	/**
	 * Run enqueue() on one screen and action, and report whether the script was enqueued.
	 *
	 * @param string $screen_id The screen id.
	 * @param string $action    The action query arg, or '' for none.
	 * @return bool
	 */
	private function enqueued_on( string $screen_id, string $action ): bool {
		set_current_screen( $screen_id );
		if ( '' === $action ) {
			unset( $_GET['action'] );
		} else {
			$_GET['action'] = $action;
		}
		wp_dequeue_script( EntryPanel::HANDLE );
		wp_deregister_script( EntryPanel::HANDLE );
		( new EntryPanel() )->enqueue();
		return (bool) wp_script_is( EntryPanel::HANDLE, 'enqueued' );
	}
}
