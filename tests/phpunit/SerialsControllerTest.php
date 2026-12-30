<?php
/**
 * Rest\SerialsController: list, save, status and Remove.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the controller as a shop manager.
 */
class SerialsControllerTest extends WP_UnitTestCase {

	use OrderStorage;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		ShopRoles::grant();
		RealTables::on( $this );
		Lifecycle::activate( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
	}

	public function tear_down() {
		$this->restore_order_storage();
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * An order with one line.
	 *
	 * @param int  $qty     Quantity.
	 * @param bool $virtual Whether the product is virtual.
	 * @return array{0:WC_Order,1:int} Order and line id.
	 */
	private function order( int $qty = 20, bool $virtual = false ): array {
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_virtual( $virtual );
		$product->save();
		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( $qty );
		$order->add_item( $item );
		$order->save();
		$this->track_order( $order );
		$ids = array_keys( $order->get_items() );
		return array( $order, (int) $ids[0] );
	}

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/performant-serial/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		}
		return rest_do_request( $request );
	}

	private function serials( string $prefix, int $n ): array {
		$out = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$out[] = $prefix . $i;
		}
		return $out;
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_twenty_on_a_line_of_twenty( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$res            = $this->call( 'POST', "/items/$item/serials", array( 'serials' => $this->serials( 'A', 20 ) ) );
		$data           = $res->get_data();
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertCount( 20, $data['stored'] );
		$this->assertSame( 20, $data['entered'] );
		$this->assertSame( 20, $data['expected'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_same_serial_twice_is_repeated( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$data           = $this->call( 'POST', "/items/$item/serials", array( 'serials' => array( 'X1', 'x-1' ) ) )->get_data();
		$this->assertCount( 1, $data['stored'] );
		$this->assertSame( 'repeated', $data['refused'][0]['reason'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_over_quantity_names_the_quantity( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$this->call( 'POST', "/items/$item/serials", array( 'serials' => $this->serials( 'A', 18 ) ) );
		$data = $this->call( 'POST', "/items/$item/serials", array( 'serials' => $this->serials( 'B', 5 ) ) )->get_data();
		$this->assertCount( 2, $data['stored'] );
		$this->assertCount( 3, $data['refused'] );
		$this->assertSame( 'over_quantity', $data['refused'][0]['reason'] );
		$this->assertStringContainsString( '(20)', $data['refused'][0]['message'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_duplicate_on_another_order_names_it( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item_a )   = $this->order();
		list( $b, $item_b ) = $this->order();
		$this->call( 'POST', "/items/$item_a/serials", array( 'serials' => array( 'SAME' ) ) );
		// Same product needed for a clash: put the first row's product on the second line.
		global $wpdb;
		$product_b = (int) $wpdb->get_var( 'SELECT product_id FROM ' . Table::name() . ' LIMIT 1' ); // phpcs:ignore WordPress.DB
		$line      = $b->get_items()[ $item_b ];
		$line->set_product_id( $product_b );
		$line->save();
		$data = $this->call( 'POST', "/items/$item_b/serials", array( 'serials' => array( 'same' ) ) )->get_data();
		$this->assertSame( 'duplicate', $data['refused'][0]['reason'] );
		$this->assertNotEmpty( $data['refused'][0]['order_id'] );
		$this->assertStringContainsString( '#', $data['refused'][0]['message'] );
		$this->assertArrayHasKey( 'order_url', $data['refused'][0] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_501_serials_is_refused( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$res            = $this->call( 'POST', "/items/$item/serials", array( 'serials' => $this->serials( 'A', 501 ) ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 0, ( new Repository() )->find_by_line( $item, 1 )['total'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_virtual_line_is_closed_and_unknown_item_is_404( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order( 2, true );
		$this->assertSame( 409, $this->call( 'POST', "/items/$item/serials", array( 'serials' => array( 'A' ) ) )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/items/99999999/serials', array( 'serials' => array( 'A' ) ) )->get_status() );
		$this->assertSame( 404, $this->call( 'PATCH', '/serials/99999999', array( 'status' => 'returned' ) )->get_status() );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_status_changes_and_conflict( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$id             = $this->call( 'POST', "/items/$item/serials", array( 'serials' => array( 'S1' ) ) )->get_data()['stored'][0]['id'];
		$res            = $this->call( 'PATCH', "/serials/$id", array( 'status' => 'returned' ) );
		$this->assertSame( 'returned', $res->get_data()['status'] );
		$this->assertSame( 0, $res->get_data()['entered'] );
		$res = $this->call( 'PATCH', "/serials/$id", array( 'status' => 'shipped' ) );
		$this->assertSame( 'shipped', $res->get_data()['status'] );
		$this->assertSame( 1, $res->get_data()['entered'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_returned_to_shipped_over_another_shipped_is_409( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item_a )   = $this->order();
		list( $b, $item_b ) = $this->order();
		$id                 = $this->call( 'POST', "/items/$item_a/serials", array( 'serials' => array( 'K1' ) ) )->get_data()['stored'][0]['id'];
		$this->call( 'PATCH', "/serials/$id", array( 'status' => 'returned' ) );
		global $wpdb;
		$product = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT product_id FROM ' . Table::name() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB
		$line    = $b->get_items()[ $item_b ];
		$line->set_product_id( $product );
		$line->save();
		$this->call( 'POST', "/items/$item_b/serials", array( 'serials' => array( 'K1' ) ) );
		$res = $this->call( 'PATCH', "/serials/$id", array( 'status' => 'shipped' ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'perfserial_duplicate', $res->as_error()->get_error_code() );
		$this->assertSame( $b->get_id(), $res->as_error()->get_error_data()['order_id'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_delete_drops_the_count( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$stored         = $this->call( 'POST', "/items/$item/serials", array( 'serials' => array( 'D1', 'D2' ) ) )->get_data()['stored'];
		$data           = $this->call( 'DELETE', '/serials/' . $stored[0]['id'] )->get_data();
		$this->assertTrue( $data['deleted'] );
		$this->assertSame( 1, $data['entered'] );
		$list = $this->call( 'GET', "/items/$item/serials" )->get_data();
		$this->assertCount( 1, $list['serials'] );
		$this->assertSame( 1, $list['pages'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_page_past_the_end_answers_the_last_page( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order( 26 );
		$this->call( 'POST', "/items/$item/serials", array( 'serials' => $this->serials( 'P', 26 ) ) );
		$data = $this->call( 'GET', "/items/$item/serials", array( 'page' => 3 ) )->get_data();
		$this->assertSame( 2, $data['page'] );
		$this->assertCount( 1, $data['serials'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_page_past_the_end_of_an_empty_line_answers_page_one( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order( 2 );
		$data           = $this->call( 'GET', "/items/$item/serials", array( 'page' => 2 ) )->get_data();
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( array(), $data['serials'] );
	}

	/**
	 * Page 1 of a line with no serials is in range, so it reads our table as often as a line with one page
	 * does. The panel asks for every line when it opens, so an extra read per empty line breaks SPEC §10.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_first_page_of_an_empty_line_reads_once( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $empty ) = $this->order( 2 );
		list( , $one )   = $this->order( 2 );
		$this->call( 'POST', "/items/$one/serials", array( 'serials' => array( 'E1' ) ) );
		$one_page = $this->table_reads( "/items/$one/serials" );
		$empty    = $this->table_reads( "/items/$empty/serials" );
		$this->assertSame( $one_page, $empty );
	}

	/**
	 * Count the queries that touch our table while one GET runs.
	 *
	 * @param string $route The route, after the namespace.
	 * @return int
	 */
	private function table_reads( string $route ): int {
		$seen   = 0;
		$filter = static function ( $sql ) use ( &$seen ) {
			if ( false !== strpos( $sql, 'perfserial_serials' ) ) {
				++$seen;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$this->call( 'GET', $route, array( 'page' => 1 ) );
		remove_filter( 'query', $filter );
		return $seen;
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_two_hundred_serials_use_at_most_six_queries( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order( 200 );
		$seen           = 0;
		$filter         = static function ( $sql ) use ( &$seen ) {
			if ( false !== strpos( $sql, 'perfserial_serials' ) ) {
				++$seen;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$res = $this->call( 'POST', "/items/$item/serials", array( 'serials' => $this->serials( 'Q', 200 ) ) );
		remove_filter( 'query', $filter );
		$this->assertCount( 200, $res->get_data()['stored'] );
		$this->assertLessThanOrEqual( 6, $seen );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_markup_round_trips_as_text( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$xss            = '<img src=x onerror=alert(1)>';
		$this->call( 'POST', "/items/$item/serials", array( 'serials' => array( $xss ) ) );
		$this->assertSame( $xss, $this->call( 'GET', "/items/$item/serials" )->get_data()['serials'][0]['serial'] );
	}

	/**
	 * Only the two statuses are accepted; anything else is a 400 and changes nothing (SPEC §13).
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_patch_refuses_a_status_outside_the_two( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$id             = $this->call( 'POST', "/items/$item/serials", array( 'serials' => array( 'P1' ) ) )->get_data()['stored'][0]['id'];
		$res            = $this->call( 'PATCH', "/serials/$id", array( 'status' => 'deleted' ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'shipped', ( new Repository() )->get( $id )['status'] );
	}

	/**
	 * A page that is not a positive whole number is answered as page 1, not refused (issue #100).
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_nonsense_page_is_answered_as_page_one( string $mode ): void {
		$this->use_order_storage( $mode );
		list( , $item ) = $this->order();
		$this->call( 'POST', "/items/$item/serials", array( 'serials' => array( 'G1' ) ) );
		foreach ( array( '-1', 'abc' ) as $page ) {
			$res = $this->call( 'GET', "/items/$item/serials", array( 'page' => $page ) );
			$this->assertSame( 200, $res->get_status(), "page=$page" );
			$this->assertSame( 1, $res->get_data()['page'], "page=$page" );
		}
	}
}
