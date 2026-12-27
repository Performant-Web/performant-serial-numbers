<?php
/**
 * Status\Header and Compat\WooCommerce: the F9 checks, Repair, the cap, short lines, totals.
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown,WordPress.WP.GlobalVariablesOverride,WordPress.DB.DirectDatabaseQuery,WordPress.Security,WordPress.DB.PreparedSQL -- Test setup.
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Plugin;
use Performant\SerialNumbers\Serial\Key;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use Performant\SerialNumbers\Status\Header;
use RuntimeException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers what the header says in each state.
 */
class StatusTest extends WP_UnitTestCase {

	use OrderStorage;

	/**
	 * Remove every order: the table DDL these tests run commits, so an order would outlive its test.
	 */
	private function remove_orders(): void {
		foreach ( wc_get_orders( array( 'limit' => -1 ) ) as $order ) {
			$order->delete( true );
		}
	}

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->remove_orders();
		// The short-line count is cached for an hour and outlives the test that filled it; a stale value made
		// "1 lines" read "3 lines" when another test ran first (random order, #73).
		delete_transient( Header::TRANSIENT );
		RealTables::on( $this );
		Lifecycle::activate( false );
		ShopRoles::grant();
		get_role( 'administrator' )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET  = array();
		$_POST = array();
		remove_all_filters( 'perfserial_row_cap' );
		remove_all_filters( 'wp_redirect' );
		$this->restore_order_storage();
		$this->remove_orders();
		RealTables::clean_site();
		parent::tear_down();
	}

	private function html(): string {
		ob_start();
		( new Header( new Repository() ) )->render();
		return (string) ob_get_clean();
	}

	private function insert( string $serial, string $status = 'shipped', ?int $order_id = null, ?int $item_id = null, string $created = '' ): void {
		global $wpdb;
		$created = '' !== $created ? $created : gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			Table::name(),
			array(
				'serial'        => $serial,
				'serial_key'    => Key::of( $serial ),
				'active_key'    => 'shipped' === $status ? Key::of( $serial ) : null,
				'product_id'    => 1,
				'order_id'      => $order_id,
				'order_item_id' => $item_id,
				'status'        => $status,
				'created_gmt'   => $created,
				'status_gmt'    => $created,
			)
		);
	}

	public function test_without_woocommerce_boot_adds_only_the_tools_screen_and_shows_red(): void {
		$hooks  = array( 'rest_api_init', 'add_meta_boxes', 'admin_post_perfserial_keep_data', 'admin_post_perfserial_repair', 'perfserial_stored' );
		$count  = static fn( $h ) => isset( $GLOBALS['wp_filter'][ $h ] ) ? count( $GLOBALS['wp_filter'][ $h ]->callbacks, COUNT_RECURSIVE ) : 0;
		$before = array_map( $count, $hooks );
		Plugin::register_components( false );
		$this->assertSame( $before, array_map( $count, $hooks ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new Header( new Repository(), false ) )->render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'WooCommerce is needed.', $html );
		$this->assertStringContainsString( 'plugins.php', $html );
	}

	public function test_missing_table_is_red_with_repair_and_repair_fixes_it(): void {
		global $wpdb;
		$name = Table::name();
		$wpdb->query( "DROP TABLE IF EXISTS {$name}" );
		$html = $this->html();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Repair', $html );
		$this->assertStringContainsString( 'perfserial_repair', $html );

		$_REQUEST['_wpnonce'] = wp_create_nonce( Header::ACTION );
		add_filter(
			'wp_redirect',
			static function () {
				throw new RuntimeException( 'redirected' );
			}
		);
		try {
			( new Header( new Repository() ) )->handle_repair();
			$this->fail( 'Expected a redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
		$this->assertTrue( Table::is_current() );
		$this->assertStringContainsString( 'notice-success', $this->html() );
	}

	public function test_repair_refuses_a_user_without_the_capability_and_a_bad_nonce(): void {
		global $wpdb;
		$name = Table::name();
		$wpdb->query( "DROP TABLE IF EXISTS {$name}" );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Header::ACTION );
		try {
			( new Header( new Repository() ) )->handle_repair();
			$this->fail( 'Expected a refusal.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $this->die_status( $e ) );
		}
		$this->assertFalse( Table::exists() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			( new Header( new Repository() ) )->handle_repair();
			$this->fail( 'Expected a refusal.' );
		} catch ( \WPDieException $e ) {
			$this->assertFalse( Table::exists() );
		}
	}

	private function die_status( \WPDieException $e ): int {
		return (int) $e->getCode();
	}

	public function test_row_cap_reached_is_amber_and_refuses_new_serials(): void {
		add_filter( 'perfserial_row_cap', static fn() => 2 );
		$this->insert( 'AAA111' );
		$this->insert( 'BBB222' );
		$html = $this->html();
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'holds its limit of 2 rows', $html );

		$result = ( new Repository() )->insert_for_line( 1, 0, 0, array( 'CCC333' ), 5 );
		$this->assertSame( 'row_cap', $result['refused'][0]['reason'] );
	}

	/**
	 * A completed order with a short line is amber, links the order and clears when filled.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_short_line_is_amber_links_the_order_and_clears_when_filled( string $mode ): void {
		$this->use_order_storage( $mode );
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->save();
		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 3 );
		$item->set_total( 30 );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();
		$order->set_status( 'completed' );
		$order->set_date_completed( time() - 5 * DAY_IN_SECONDS );
		$order->save();
		$this->track_order( $order );
		$item_id = (int) array_keys( $order->get_items() )[0];

		$repo = new Repository();
		$repo->insert_for_line( $product->get_id(), $order->get_id(), $item_id, array( 'S-ONE' ), 3 );
		$html = $this->html();
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( '1 lines on 1 completed orders', $html );
		$this->assertStringContainsString( esc_url( $order->get_edit_order_url() ), $html );
		$this->assertNotFalse( get_transient( Header::TRANSIENT ) );

		$repo->insert_for_line( $product->get_id(), $order->get_id(), $item_id, array( 'S-TWO', 'S-THREE' ), 2 );
		$this->assertFalse( get_transient( Header::TRANSIENT ) );
		$this->assertStringContainsString( 'notice-success', $this->html() );
	}

	public function test_row_cap_refuses_a_save_through_the_rest_route(): void {
		ShopRoles::grant();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->save();
		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 3 );
		$order->add_item( $item );
		$order->save();
		$this->track_order( $order );
		$item_id = (int) array_keys( $order->get_items() )[0];

		$this->insert( 'AAA111' );
		$count = $this->row_count();
		add_filter( 'perfserial_row_cap', fn() => $count );

		$request = new \WP_REST_Request( 'POST', '/performant-serial/v1/items/' . $item_id . '/serials' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'serials' => array( 'NEW-1', 'NEW-2' ) ) ) );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'NEW-1', 'NEW-2' ), array_column( $data['refused'], 'serial' ) );
		$this->assertSame( array( 'row_cap', 'row_cap' ), array_column( $data['refused'], 'reason' ) );
		$this->assertSame( $count, $this->row_count() );
	}

	private function row_count(): int {
		global $wpdb;
		$name = Table::name();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$name}" );
	}

	public function test_repair_refuses_a_shop_manager_without_manage_woocommerce(): void {
		update_option( Lifecycle::VERSION_OPTION, '0.0.1' );
		$user = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$user = new \WP_User( $user );
		$user->remove_cap( 'manage_woocommerce' );
		$user->add_cap( 'manage_woocommerce', false );
		wp_set_current_user( $user->ID );
		$this->assertFalse( user_can( $user, 'manage_woocommerce' ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Header::ACTION );
		try {
			( new Header( new Repository() ) )->handle_repair();
			$this->fail( 'Expected a refusal.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $this->die_status( $e ) );
		}
		$this->assertSame( '0.0.1', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_healthy_install_is_green_with_totals(): void {
		$this->insert( 'AAA111' );
		$this->insert( 'BBB222' );
		$this->insert( 'CCC333' );
		$this->insert( 'DDD444', 'returned', null, null, '2020-01-01 00:00:00' );
		$html = $this->html();
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'Recording serial numbers.', $html );
		$this->assertStringContainsString( 'Total 4, shipped 3, returned 1, entered this month 3.', $html );
	}
}
