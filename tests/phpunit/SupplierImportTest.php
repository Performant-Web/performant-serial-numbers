<?php
/**
 * Rest\ImportLines: order number and SKU to an order line (SPEC F12).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Product;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the lookup route as a shop manager.
 */
class SupplierImportTest extends WP_UnitTestCase {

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

	private function product( string $sku, bool $virtual = false ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget ' . $sku );
		$product->set_sku( $sku );
		$product->set_virtual( $virtual );
		$product->save();
		return $product;
	}

	/**
	 * An order with one line per product.
	 *
	 * @param WC_Product[] $products Products.
	 * @param int          $qty      Quantity of each.
	 */
	private function order( array $products, int $qty = 3 ): WC_Order {
		$order = new WC_Order();
		foreach ( $products as $product ) {
			$item = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( $qty );
			$order->add_item( $item );
		}
		$order->save();
		$this->track_order( $order );
		return $order;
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

	private function post( array $body ) {
		$request = new WP_REST_Request( 'POST', '/performant-serial/v1/import/lines' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	private function lookup( string $order, string $sku ): array {
		$response = $this->post( array( 'rows' => array( self::pair( $order, $sku ) ) ) );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data()['lines'][0];
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_forty_orders_resolve_in_request_order( string $mode ): void {
		$this->use_order_storage( $mode );
		$tag      = uniqid( 'T', false );
		$rows     = array();
		$expected = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$sku        = "$tag-$i";
			$order      = $this->order( array( $this->product( $sku ) ), 2 + $i % 3 );
			$ids        = array_keys( $order->get_items() );
			$rows[]     = self::pair( 0 === $i % 2 ? '#' . $order->get_id() : (string) $order->get_id(), $sku );
			$expected[] = array( (int) $ids[0], $order->get_id(), 2 + $i % 3 );
		}
		$response = $this->post( array( 'rows' => array_reverse( $rows ) ) );
		$lines    = $response->get_data()['lines'];
		$this->assertCount( 40, $lines );
		foreach ( array_reverse( $expected ) as $n => $e ) {
			$this->assertSame( $e[0], $lines[ $n ]['item_id'] );
			$this->assertSame( $e[1], $lines[ $n ]['order_id'] );
			$this->assertSame( 0, $lines[ $n ]['entered'] );
			$this->assertSame( $e[2], $lines[ $n ]['expected'] );
		}
		$one = $this->lookup( ' #' . $expected[0][1], ' ' . $tag . '-0 ' );
		$two = $this->lookup( (string) $expected[0][1], $tag . '-0' );
		$this->assertSame( $two['item_id'], $one['item_id'] );
	}

	public function test_entered_counts_shipped_serials(): void {
		$product = $this->product( 'E1' );
		$order   = $this->order( array( $product ), 4 );
		$ids     = array_keys( $order->get_items() );
		( new Repository() )->insert_for_line( $product->get_id(), $order->get_id(), (int) $ids[0], array( 'A', 'B' ), 4 );
		$line = $this->lookup( (string) $order->get_id(), 'E1' );
		$this->assertSame( 2, $line['entered'] );
		$this->assertSame( 4, $line['expected'] );
	}

	public function test_refusals(): void {
		$real    = $this->product( 'REAL' );
		$virtual = $this->product( 'VIRT', true );
		$order   = $this->order( array( $real, $virtual ) );
		$fee     = new WC_Order_Item_Fee();
		$fee->set_name( 'FEE1' );
		$order->add_item( $fee );
		$order->save();
		$id = (string) $order->get_id();

		$this->assertSame( 'no_order', $this->lookup( '999999', 'REAL' )['reason'] );
		$this->assertSame( 'no_order', $this->lookup( 'abc', 'REAL' )['reason'] );
		$this->assertSame( 'no_order', $this->lookup( $id . 'x', 'REAL' )['reason'] );
		$this->assertSame( 'no_line', $this->lookup( $id, 'VIRT' )['reason'] );
		$this->assertSame( 'no_line', $this->lookup( $id, 'FEE1' )['reason'] );
		$this->assertSame( 'no_line', $this->lookup( $id, 'NOPE' )['reason'] );
		$this->assertSame( 'no_line', $this->lookup( $id, 'real' )['reason'], 'SKUs are case-sensitive.' );

		$trashed = $this->order( array( $real ) );
		$trashed->set_status( 'trash' );
		$trashed->save();
		$gone = $this->lookup( (string) $trashed->get_id(), 'REAL' );
		$this->assertSame( 'no_order', $gone['reason'] );
		$this->assertNull( $gone['item_id'] );
	}

	public function test_sku_on_two_lines_is_refused(): void {
		$product = $this->product( 'TWICE' );
		$order   = $this->order( array( $product, $product ) );
		$line    = $this->lookup( (string) $order->get_id(), 'TWICE' );
		$this->assertSame( 'many_lines', $line['reason'] );
		$this->assertNull( $line['item_id'] );
	}

	public function test_variation_without_sku_resolves_by_parent_sku(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->set_sku( 'SHIRT' );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->save();
		$order = $this->order( array( $variation ) );
		$line  = $this->lookup( (string) $order->get_id(), 'SHIRT' );
		$this->assertNotNull( $line['item_id'] );
		$this->assertArrayNotHasKey( 'reason', $line );
	}

	public function test_route_stores_nothing(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Counting our own table in a test.
		$order  = $this->order( array( $this->product( 'RO' ) ) );
		$table  = \Performant\SerialNumbers\Serial\Table::name();
		$rows   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$before = wp_load_alloptions();
		$this->lookup( (string) $order->get_id(), 'RO' );
		$this->assertSame( $rows, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertSame( $before, wp_load_alloptions() );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	public function test_bad_bodies_answer_400(): void {
		$rows = array_fill( 0, 501, self::pair( '1', 'X' ) );
		$this->assertSame( 400, $this->post( array( 'rows' => $rows ) )->get_status() );
		$this->assertSame( 400, $this->post( array() )->get_status() );
		$this->assertSame( 400, $this->post( array( 'rows' => array() ) )->get_status() );
		$this->assertSame( 400, $this->post( array( 'rows' => 'x' ) )->get_status() );
	}
}
