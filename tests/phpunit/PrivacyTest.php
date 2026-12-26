<?php
/**
 * Privacy\Exporter and Privacy\Eraser: export by email, erase unlinks and keeps the serial (SPEC F7).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Privacy\Eraser;
use Performant\SerialNumbers\Privacy\Exporter;
use Performant\SerialNumbers\Serial\Key;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Covers the exporter, the eraser and the policy text, on the site's order storage (the suite runs with
 * HPOS on and off).
 */
class PrivacyTest extends WP_UnitTestCase {

	private const EMAIL = 'a@example.com';

	/**
	 * The serials table.
	 *
	 * @var Repository
	 */
	private Repository $repo;

	/**
	 * Orders and products to remove in tear_down.
	 *
	 * @var array<int, \WC_Data>
	 */
	private array $made = array();

	/**
	 * A product for the orders.
	 *
	 * @var WC_Product_Simple|null
	 */
	private ?WC_Product_Simple $product = null;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
		$this->repo = new Repository();
	}

	public function tear_down() {
		// Dropping the table commits the transaction, so remove what this test made first.
		foreach ( $this->made as $object ) {
			$object->delete( true );
		}
		$this->product = null;
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * An order with one line, for this billing email and customer.
	 *
	 * @param string $email    Billing email.
	 * @param int    $customer Customer id, or 0 for a guest.
	 * @return array{0:WC_Order,1:int} The order and its line id.
	 */
	private function order( string $email, int $customer = 0 ): array {
		if ( null === $this->product ) {
			$this->product = new WC_Product_Simple();
			$this->product->set_name( 'Widget' );
			$this->product->save();
			$this->made[] = $this->product;
		}
		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( 5 );
		$item->set_total( 50 );
		$order->add_item( $item );
		$order->set_billing_email( $email );
		$order->set_customer_id( $customer );
		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();
		$this->made[] = $order;
		return array( $order, (int) array_key_first( $order->get_items() ) );
	}

	/**
	 * Store serials on an order's line.
	 *
	 * @param array{0:WC_Order,1:int} $order   From order().
	 * @param string[]                $serials The serials.
	 */
	private function serials( array $order, array $serials ): void {
		$this->repo->insert_for_line( $this->product->get_id(), $order[0]->get_id(), $order[1], $serials, 10 );
	}

	/**
	 * Two orders for the address with 3 serials.
	 *
	 * @return array{0:WC_Order,1:int}[]
	 */
	private function two_orders(): array {
		$one = $this->order( self::EMAIL );
		$two = $this->order( self::EMAIL );
		$this->serials( $one, array( 'SN-1', 'SN-2' ) );
		$this->serials( $two, array( 'SN-3' ) );
		return array( $one, $two );
	}

	/**
	 * The exported values, keyed by name, per item.
	 *
	 * @param array<string,mixed> $result The exporter's result.
	 * @return array<string, array<string,string>>
	 */
	private function exported( array $result ): array {
		$out = array();
		foreach ( $result['data'] as $item ) {
			$this->assertSame( 'perfserial-serials', $item['group_id'] );
			$this->assertSame( 'Serial numbers', $item['group_label'] );
			$out[ $item['item_id'] ] = array_column( $item['data'], 'value', 'name' );
		}
		return $out;
	}

	public function test_registered_with_wordpress() {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->assertSame( 'Serial numbers', $exporters['performant-serial-numbers']['exporter_friendly_name'] );
		$this->assertSame( 'Serial numbers', $erasers['performant-serial-numbers']['eraser_friendly_name'] );
	}

	public function test_export_lists_serial_product_order_and_status() {
		list( $one, $two ) = $this->two_orders();
		$row               = $this->repo->search( 'SN-3' )['rows'][0];
		$this->repo->set_status( (int) $row['id'], 'returned' );

		$result = Exporter::export( self::EMAIL, 1 );
		$items  = $this->exported( $result );

		$this->assertTrue( $result['done'] );
		$this->assertCount( 3, $items );
		$this->assertSame(
			array(
				'Serial'  => 'SN-1',
				'Product' => 'Widget',
				'Order'   => $one[0]->get_order_number(),
				'Status'  => 'Shipped',
			),
			reset( $items )
		);
		$this->assertSame(
			array(
				'Serial'  => 'SN-3',
				'Product' => 'Widget',
				'Order'   => $two[0]->get_order_number(),
				'Status'  => 'Returned',
			),
			$items[ 'perfserial-' . $row['id'] ]
		);
	}

	public function test_registered_customer_found_by_id_and_listed_once() {
		$user  = self::factory()->user->create( array( 'user_email' => self::EMAIL ) );
		$other = $this->order( 'other@example.com', $user );
		$both  = $this->order( self::EMAIL, $user );
		$this->serials( $other, array( 'C-1' ) );
		$this->serials( $both, array( 'C-2' ) );

		$serials = array_column( $this->exported( Exporter::export( self::EMAIL, 1 ) ), 'Serial' );
		sort( $serials );
		$this->assertSame( array( 'C-1', 'C-2' ), $serials );
	}

	public function test_eraser_unlinks_and_keeps_serial_key_product_and_status() {
		$this->two_orders();
		$stranger = $this->order( 'b@example.com' );
		$this->serials( $stranger, array( 'OTHER-1' ) );
		$before = $this->rows();

		$result = Eraser::erase( self::EMAIL, 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertStringContainsString( 'Unlinked 3 serial numbers', $result['messages'][0] );
		$this->assertSame( $before, $this->rows() );
		foreach ( array( 'SN-1', 'SN-2', 'SN-3' ) as $serial ) {
			$row = $this->repo->search( $serial )['rows'][0];
			$this->assertNull( $row['order_id'], $serial );
			$this->assertNull( $row['order_item_id'], $serial );
			$this->assertSame( $serial, $row['serial'] );
			$this->assertSame( Key::of( $serial ), $row['serial_key'] );
			$this->assertSame( (string) $this->product->get_id(), (string) $row['product_id'] );
			$this->assertSame( 'shipped', $row['status'] );
		}
		$this->assertNotNull( $this->repo->search( 'OTHER-1' )['rows'][0]['order_id'] );
	}

	public function test_nothing_found() {
		$this->order( 'noserials@example.com' );
		foreach ( array( 'nobody@example.com', 'noserials@example.com' ) as $email ) {
			$export = Exporter::export( $email, 1 );
			$this->assertSame( array(), $export['data'], $email );
			$this->assertTrue( $export['done'], $email );

			$erase = Eraser::erase( $email, 1 );
			$this->assertFalse( $erase['items_removed'], $email );
			$this->assertFalse( $erase['items_retained'], $email );
			$this->assertSame( array(), $erase['messages'], $email );
			$this->assertTrue( $erase['done'], $email );
		}
	}

	public function test_25_orders_page_as_20_then_5() {
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->serials( $this->order( self::EMAIL ), array( 'P-' . $i ) );
		}

		$first = Exporter::export( self::EMAIL, 1 );
		$this->assertCount( 20, $first['data'] );
		$this->assertFalse( $first['done'] );
		$second = Exporter::export( self::EMAIL, 2 );
		$this->assertCount( 5, $second['data'] );
		$this->assertTrue( $second['done'] );

		$erase = Eraser::erase( self::EMAIL, 1 );
		$this->assertFalse( $erase['done'] );
		$this->assertStringContainsString( 'Unlinked 20 ', $erase['messages'][0] );
		$erase = Eraser::erase( self::EMAIL, 2 );
		$this->assertTrue( $erase['done'] );
		$this->assertStringContainsString( 'Unlinked 5 ', $erase['messages'][0] );
	}

	public function test_policy_text() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' );
		$GLOBALS['wp_actions']['admin_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_add_privacy_policy_content() runs only after admin_init; firing every admin_init hook here would do far more.

		Eraser::add_policy_text();

		$texts = array_column( \WP_Privacy_Policy_Content::get_suggested_policy_text(), 'policy_text', 'plugin_name' );
		$this->assertArrayHasKey( 'Performant Serial Numbers', $texts );
		$this->assertStringContainsString( 'serial number', $texts['Performant Serial Numbers'] );
		$this->assertStringContainsString( 'removes the link', $texts['Performant Serial Numbers'] );
	}

	private function rows(): int {
		global $wpdb;
		$table = Table::name();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}
}
