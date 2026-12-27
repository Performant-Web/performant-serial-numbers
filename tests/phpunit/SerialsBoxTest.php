<?php
/**
 * Order\SerialsBox: states and counts, HPOS on and off.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Order\LineResolver;
use Performant\SerialNumbers\Order\SerialsBox;
use Performant\SerialNumbers\Serial\Repository;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers the box's rendering.
 */
class SerialsBoxTest extends WP_UnitTestCase {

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

	private function product( bool $virtual = false ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_sku( 'W-' . wp_generate_password( 8, false ) );
		$product->set_virtual( $virtual );
		$product->save();
		return $product;
	}

	/**
	 * An order with one line.
	 *
	 * @param int                    $qty     Quantity.
	 * @param bool                   $virtual Whether the product is virtual.
	 * @param WC_Product_Simple|null $product Product to use, or a new one.
	 * @return array{0:WC_Order,1:int}
	 */
	private function order( int $qty, bool $virtual = false, ?WC_Product_Simple $product = null ): array {
		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( $product ?? $this->product( $virtual ) );
		$item->set_quantity( $qty );
		$item->set_total( 10 * $qty );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();
		$this->track_order( $order );
		$ids = array_keys( $order->get_items() );
		return array( $order, (int) $ids[0] );
	}

	private function html( $given ): string {
		ob_start();
		( new SerialsBox( new LineResolver(), new Repository() ) )->render( $given );
		return (string) ob_get_clean();
	}

	/**
	 * Both ways the screen hands the order over, under each order storage.
	 *
	 * @return array<string, array{0:bool,1:string}>
	 */
	public static function screens(): array {
		$cases = array();
		foreach ( array_keys( self::storage_modes() ) as $mode ) {
			$cases[ "order object, $mode storage" ] = array( true, $mode );
			$cases[ "post object, $mode storage" ]  = array( false, $mode );
		}
		return $cases;
	}

	private function given( WC_Order $order, bool $hpos ) {
		return $hpos ? $order : get_post( $order->get_id() ) ?? $order;
	}

	/**
	 * Runs on both screens and every storage.
	 *
	 * @dataProvider screens
	 * @param bool   $hpos Whether the screen hands over an order (HPOS) or a post.
	 * @param string $mode Order storage.
	 */
	public function test_tracked_line_shows_count_and_button( bool $hpos, string $mode ) {
		$this->use_order_storage( $mode );
		list( $order, $item ) = $this->order( 20 );
		$html                 = $this->html( $this->given( $order, $hpos ) );
		$this->assertStringContainsString( '0 of 20 entered', $html );
		$this->assertStringContainsString( 'data-item-id="' . $item . '"', $html );
		$this->assertStringContainsString( 'Enter serials', $html );
	}

	/**
	 * Runs on both screens and every storage.
	 *
	 * @dataProvider screens
	 * @param bool   $hpos Whether the screen hands over an order (HPOS) or a post.
	 * @param string $mode Order storage.
	 */
	public function test_virtual_line_not_listed( bool $hpos, string $mode ) {
		$this->use_order_storage( $mode );
		list( $order ) = $this->order( 2, true );
		$html          = $this->html( $this->given( $order, $hpos ) );
		$this->assertStringContainsString( 'No lines on this order need serial numbers.', $html );
		$this->assertStringNotContainsString( 'Widget', $html );
	}

	/**
	 * Runs on both screens and every storage.
	 *
	 * @dataProvider screens
	 * @param bool   $hpos Whether the screen hands over an order (HPOS) or a post.
	 * @param string $mode Order storage.
	 */
	public function test_auto_draft_says_save_first( bool $hpos, string $mode ) {
		$this->use_order_storage( $mode );
		$order = new WC_Order();
		$order->set_status( 'auto-draft' );
		$order->save();
		$this->track_order( $order );
		$html = $this->html( $this->given( $order, $hpos ) );
		$this->assertStringContainsString( 'Save the order first to enter serial numbers.', $html );
		$this->assertStringNotContainsString( 'Enter serials', $html );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_partial_refund_shows_count( string $mode ) {
		$this->use_order_storage( $mode );
		list( $order, $item ) = $this->order( 3 );
		( new Repository() )->insert_for_line( 1, $order->get_id(), $item, array( 'A', 'B', 'C' ), 10 );
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 10,
				'line_items' => array(
					$item => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$this->assertNotWPError( $refund );
		$html = $this->html( wc_get_order( $order->get_id() ) );
		$this->assertStringContainsString( '3 of 2 entered: 1 unit(s) refunded, mark which serial came back', $html );
	}

	/**
	 * Runs under each order storage.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_deleted_product_with_serials_listed_without_button( string $mode ) {
		$this->use_order_storage( $mode );
		$product = $this->product();
		$product->set_name( 'Gone' );
		$product->save();
		list( $order, $item ) = $this->order( 1, false, $product );
		( new Repository() )->insert_for_line( $product->get_id(), $order->get_id(), $item, array( 'A' ), 10 );
		// wp_delete_post, not $product->delete( true ): WooCommerce's product delete refuses an id that is also a
		// wc_orders row, which committed rows from earlier tests cause under hpos and sync (#64). This removes the
		// product post itself, so the box sees a deleted product.
		wp_delete_post( $product->get_id(), true );
		$html = $this->html( wc_get_order( $order->get_id() ) );
		$this->assertStringContainsString( '1 of 1 entered', $html );
		$this->assertStringContainsString( 'Product deleted: no new serials', $html );
		$this->assertDoesNotMatchRegularExpression( '/Gone.*Enter serials/s', $html );
	}

	/**
	 * The "rows stay returned" note shows for a cancelled order set back, and not otherwise.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_returned_note_shows_after_cancel_then_set_back( string $mode ) {
		$this->use_order_storage( $mode );
		$note                 = 'Some serials on this order are marked returned. Mark shipped any unit that went out again.';
		list( $order, $item ) = $this->order( 2 );
		( new Repository() )->insert_for_line( 1, $order->get_id(), $item, array( 'A', 'B' ), 10 );

		$order->set_status( 'processing' );
		$order->save();
		$this->assertStringNotContainsString( $note, $this->html( wc_get_order( $order->get_id() ) ), 'never cancelled' );

		$order->set_status( 'cancelled' );
		$order->save();
		$this->assertStringNotContainsString( $note, $this->html( wc_get_order( $order->get_id() ) ), 'while cancelled' );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'processing' );
		$order->save();
		$this->assertStringContainsString( $note, $this->html( wc_get_order( $order->get_id() ) ), 'set back' );
	}

	/**
	 * An order that was never cancelled or refunded has no note, even with shipped serials.
	 *
	 * @dataProvider storage_modes
	 * @param string $mode Order storage.
	 */
	public function test_returned_note_hidden_when_nothing_returned( string $mode ) {
		$this->use_order_storage( $mode );
		list( $order, $item ) = $this->order( 1 );
		( new Repository() )->insert_for_line( 1, $order->get_id(), $item, array( 'A' ), 10 );
		$this->assertStringNotContainsString( 'marked returned', $this->html( wc_get_order( $order->get_id() ) ) );
	}
}
