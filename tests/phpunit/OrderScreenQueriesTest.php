<?php
/**
 * The order screen's budget: the box reads counts only (SPEC §10, §6.6).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Order\LineResolver;
use Performant\SerialNumbers\Order\SerialsBox;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Counts the queries the box runs.
 */
class OrderScreenQueriesTest extends WP_UnitTestCase {

	use OrderStorage;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
	}

	public function tear_down() {
		$this->restore_order_storage();
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * Serial counts to render with, under each order storage.
	 *
	 * @return array<string, array{0:int,1:string}>
	 */
	public static function sizes(): array {
		$cases = array();
		foreach ( array_keys( self::storage_modes() ) as $mode ) {
			$cases[ "none, $mode storage" ] = array( 0, $mode );
			$cases[ "200, $mode storage" ]  = array( 200, $mode );
		}
		return $cases;
	}

	/**
	 * Renders within the query budget.
	 *
	 * @dataProvider sizes
	 * @param int    $count Serials on the line.
	 * @param string $mode  Order storage.
	 */
	public function test_box_budget( int $count, string $mode ) {
		$this->use_order_storage( $mode );
		global $wpdb;
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->save();
		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 200 );
		$order->add_item( $item );
		$order->save();
		$this->track_order( $order );
		$ids     = array_keys( $order->get_items() );
		$item_id = (int) $ids[0];
		if ( $count ) {
			$serials = array();
			for ( $i = 1; $i <= $count; $i++ ) {
				$serials[] = 'SN' . $i;
			}
			( new Repository() )->insert_for_line( $product->get_id(), $order->get_id(), $item_id, $serials, 1000 );
		}
		$order = wc_get_order( $order->get_id() );
		$box   = new SerialsBox( new LineResolver(), new Repository() );

		$table   = Table::name();
		$ours    = array();
		$capture = static function ( $query ) use ( &$ours, $table ) {
			if ( false !== strpos( $query, $table ) || false !== strpos( $query, 'perfserial' ) ) {
				$ours[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		ob_start();
		$box->render( $order );
		ob_end_clean();
		remove_filter( 'query', $capture );

		$this->assertLessThanOrEqual( 2, count( $ours ), implode( "\n", $ours ) );
		foreach ( $ours as $query ) {
			$this->assertStringNotContainsString( 'SELECT *', $query );
			$this->assertStringNotContainsString( 'serial,', $query );
		}
		$meta = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '%perfserial%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, (int) $meta );
		$item_meta = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key LIKE '%perfserial%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, (int) $item_meta );
	}
}
