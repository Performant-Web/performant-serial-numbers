<?php
/**
 * Rest routes: who may call them.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the permission callbacks.
 */
class RoutePermissionsTest extends WP_UnitTestCase {

	use OrderStorage;

	/**
	 * Fixture id.
	 *
	 * @var int
	 */
	private int $item = 0;

	/**
	 * Fixture id.
	 *
	 * @var int
	 */
	private int $order_id = 0;

	/**
	 * Fixture id.
	 *
	 * @var int
	 */
	private int $serial = 0;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		ShopRoles::grant();
		RealTables::on( $this );
		Lifecycle::activate( false );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
	}

	/**
	 * The order, line and serial the routes act on, made in the storage the test chose.
	 */
	private function make_fixture(): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->save();
		$order = new WC_Order();
		$line  = new WC_Order_Item_Product();
		$line->set_product( $product );
		$line->set_quantity( 5 );
		$order->add_item( $line );
		$order->save();
		$this->track_order( $order );
		$ids            = array_keys( $order->get_items() );
		$this->item     = (int) $ids[0];
		$this->order_id = $order->get_id();
		$stored         = ( new Repository() )->insert_for_line( $product->get_id(), $this->order_id, $this->item, array( 'P1' ), 5 );
		$this->serial   = $stored['stored'][0]['id'];
	}

	public function tear_down() {
		$this->restore_order_storage();
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * One import row.
	 *
	 * @param string $order Order cell.
	 * @param string $sku   SKU cell.
	 * @return array<string,string>
	 */
	private static function pair( string $order, string $sku ): array {
		return array(
			'order' => $order,
			'sku'   => $sku,
		);
	}

	private function status( string $method, string $route, array $params = array() ): int {
		$request = new WP_REST_Request( $method, '/performant-serial/v1' . $route );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
		return rest_do_request( $request )->get_status();
	}

	/**
	 * The four routes as method, route, params.
	 *
	 * @return list<array{0:string,1:string,2:array}>
	 */
	private function routes(): array {
		return array(
			array( 'GET', "/items/{$this->item}/serials", array() ),
			array( 'POST', "/items/{$this->item}/serials", array( 'serials' => array( 'NEW1' ) ) ),
			array( 'PATCH', "/serials/{$this->serial}", array( 'status' => 'returned' ) ),
			array( 'DELETE', "/serials/{$this->serial}", array() ),
			array( 'POST', '/import/lines', array( 'rows' => array( self::pair( (string) $this->order_id, 'X' ) ) ) ),
		);
	}

	private function assert_refused( int $code, bool $skip_import = false ): void {
		foreach ( $this->routes() as $r ) {
			if ( $skip_import && '/import/lines' === $r[1] ) {
				continue;
			}
			$this->assertSame( $code, $this->status( ...$r ), "$r[0] $r[1]" );
		}
		$row = ( new Repository() )->get( $this->serial );
		$this->assertSame( 'shipped', $row['status'] );
		$this->assertSame( 1, ( new Repository() )->find_by_line( $this->item, 1 )['total'] );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_logged_out_is_401( string $mode ): void {
		$this->use_order_storage( $mode );
		$this->make_fixture();
		wp_set_current_user( 0 );
		$this->assert_refused( 401 );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_editor_and_customer_are_403( string $mode ): void {
		$this->use_order_storage( $mode );
		$this->make_fixture();
		foreach ( array( 'editor', 'customer' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assert_refused( 403 );
		}
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_manager_denied_one_order_gets_403( string $mode ): void {
		$this->use_order_storage( $mode );
		$this->make_fixture();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$order_id = $this->order_id;
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user, $args ) use ( $order_id ) {
				if ( 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $order_id ) {
					return array( 'do_not_allow' );
				}
				return $caps;
			},
			99,
			4
		);
		$this->assert_refused( 403, true );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_import_lookup_hides_an_order_the_manager_may_not_edit( string $mode ): void {
		$this->use_order_storage( $mode );
		$this->make_fixture();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$order_id = $this->order_id;
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user, $args ) use ( $order_id ) {
				if ( 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $order_id ) {
					return array( 'do_not_allow' );
				}
				return $caps;
			},
			99,
			4
		);
		$request = new WP_REST_Request( 'POST', '/performant-serial/v1/import/lines' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'rows' => array( self::pair( (string) $order_id, '' ) ) ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no_order', $response->get_data()['lines'][0]['reason'] );
	}
}
