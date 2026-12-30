<?php
/**
 * Every screen that prints user-supplied text escapes it (SPEC §13, issue #100).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown,WordPress.WP.GlobalVariablesOverride,WordPress.DB.DirectDatabaseQuery,WordPress.Security -- Test setup.
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Admin\SearchScreen;
use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Order\LineResolver;
use Performant\SerialNumbers\Order\SerialsBox;
use Performant\SerialNumbers\Serial\Key;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * Hostile input goes in as data and comes out as text: no raw tag or attribute break-out from the input.
 */
class OutputEscapingTest extends WP_UnitTestCase {

	use OrderStorage;

	private const SERIAL = '<img src=x onerror=alert(1)>';
	private const NAME   = '<script>x</script>';
	private const SKU    = '"><b>';
	private const TERM   = '"><svg onload=1>';

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
		ShopRoles::grant();
		get_role( 'administrator' )->add_cap( 'manage_woocommerce' );
		// Without unfiltered_html, WordPress strips the markup on save and the test would prove nothing.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin ); // Only super admins keep unfiltered_html on multisite.
		}
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		$_GET  = array();
		$_POST = array();
		$this->restore_order_storage();
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * A product with hostile name and SKU, as WooCommerce stores it.
	 */
	private function product(): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( self::NAME );
		$product->save();
		// The SKU goes in on a second save: WooCommerce refuses an invalid one on the first, and the product is then never stored.
		$product->set_sku( 'SKU-' . wp_generate_password( 8, false ) . self::SKU );
		$product->save();
		return $product;
	}

	private function insert( string $serial, int $product_id, ?int $order_id ): void {
		global $wpdb;
		$wpdb->insert(
			Table::name(),
			array(
				'serial'      => $serial,
				'serial_key'  => Key::of( $serial ),
				'active_key'  => Key::of( $serial ),
				'product_id'  => $product_id,
				'order_id'    => $order_id,
				'status'      => 'shipped',
				'created_gmt' => '2026-01-01 00:00:00',
				'status_gmt'  => '2026-01-01 00:00:00',
			)
		);
	}

	private function screen_html( array $get ): string {
		$_GET = $get;
		ob_start();
		( new SearchScreen( new Repository() ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Assert the hostile fragments are not in the output as markup.
	 *
	 * @param string   $html  The printed HTML.
	 * @param string[] $bad   Fragments that must not appear, compared case-insensitively.
	 */
	private function assertNoRawMarkup( string $html, array $bad ): void {
		foreach ( $bad as $fragment ) {
			$this->assertFalse( stripos( $html, $fragment ) !== false, "Raw '$fragment' in output" );
		}
	}

	public function test_search_results_escape_serial_product_and_sku(): void {
		$product = $this->product();
		$this->insert( self::SERIAL, $product->get_id(), null );

		$html = $this->screen_html( array( 's' => self::SERIAL ) );

		// The row is there, escaped: the serial, then the product name.
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		$this->assertStringContainsString( esc_html( $product->get_name() ), $html );
		$this->assertNoRawMarkup( $html, array( '<img', '<script', '"><b>' ) );
	}

	public function test_no_match_line_and_search_box_escape_the_term(): void {
		$product = $this->product();
		$this->insert( self::SERIAL, $product->get_id(), null );

		$html = $this->screen_html( array( 's' => self::TERM ) );

		$this->assertStringContainsString( 'No serial matches', $html );
		// The box holds the term as an escaped attribute value: the quote cannot close it.
		$this->assertStringContainsString( 'value="' . esc_attr( self::TERM ) . '"', $html );
		$this->assertStringNotContainsString( 'value=""><svg', $html );
		$this->assertNoRawMarkup( $html, array( '<svg', '"><svg' ) );
	}

	public function test_unknown_status_shows_all_and_prints_nothing_of_it(): void {
		$product = $this->product();
		$this->insert( self::SERIAL, $product->get_id(), null );

		$html = $this->screen_html(
			array(
				's'      => self::SERIAL,
				'status' => '<b>',
			)
		);

		// The unknown status is ignored: the search still finds the row, and no option carries the input.
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		$this->assertNoRawMarkup( $html, array( '<b>' ) );
	}

	public function test_order_box_escapes_product_name_and_sku(): void {
		$product = $this->product();
		$order   = new WC_Order();
		$item    = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_total( 10 );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();
		$this->track_order( $order );

		ob_start();
		( new SerialsBox( new LineResolver(), new Repository() ) )->render( $order );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Serial numbers', $html );
		// The name and SKU are printed, escaped: the row is there, so the absence checks below prove something.
		$this->assertStringContainsString( esc_html( $product->get_name() ), $html );
		$this->assertStringContainsString( esc_html( $product->get_sku() ), $html );
		$this->assertNoRawMarkup( $html, array( '<script', '"><b>' ) );
	}
}
