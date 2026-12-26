<?php
/**
 * No serial reaches a customer: WooCommerce's emails, order-received page, My Account and Store API (SPEC §6.1, §12).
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
 * Renders each customer-facing surface for a completed order that holds serials, and checks none of them shows one.
 */
class NoCustomerExposureTest extends WP_UnitTestCase {

	/**
	 * Each serial as stored, with its dash, and in the key form (no dash, see Serial\Key).
	 */
	private const NEEDLES = array( 'EXPOSE-AB12', 'EXPOSE-CD34', 'EXPOSEAB12', 'EXPOSECD34' );

	/**
	 * Customer's billing email on the fixture order.
	 */
	private const BILLING_EMAIL = 'a@example.com';

	/**
	 * Product, order and customer for the fixture.
	 *
	 * @var Repository
	 */
	private Repository $repo;

	/**
	 * The completed order that holds the serials.
	 *
	 * @var WC_Order
	 */
	private WC_Order $order;

	/**
	 * The registered customer who placed the order.
	 *
	 * @var int
	 */
	private int $customer_id;

	/**
	 * Objects to remove in tear_down.
	 *
	 * @var array<int, \WC_Data>
	 */
	private array $made = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
		$this->repo        = new Repository();
		$this->customer_id = self::factory()->user->create(
			array(
				'role'       => 'customer',
				// Unique per test: a committed user from an earlier test would otherwise block this one.
				'user_email' => 'buyer-' . wp_generate_password( 8, false ) . '@example.org',
			)
		);
		$this->order       = $this->completed_order_with_serials();
	}

	public function tear_down() {
		// Dropping the table commits the transaction, so remove what this test made first.
		foreach ( $this->made as $object ) {
			$object->delete( true );
		}
		$this->made = array();
		wp_delete_user( $this->customer_id );
		RealTables::clean_site();
		parent::tear_down();
	}

	/**
	 * Every email WooCommerce has, rendered for the fixture order, contains no serial.
	 */
	public function test_no_woocommerce_email_shows_a_serial(): void {
		$rendered = 0;
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$text = $this->email_text( $email );
			$this->assert_no_serial( get_class( $email ), $text );
			if ( '' !== trim( $text ) ) {
				++$rendered;
			}
		}
		$this->assertGreaterThan( 0, $rendered, 'At least one WooCommerce email rendered for the order.' );
	}

	/**
	 * The order-received page: the thank-you hook and the order details template.
	 */
	public function test_order_received_page_shows_no_serial(): void {
		$this->assert_no_serial( 'order-received page', $this->order_received_html() );
	}

	/**
	 * My Account: the customer's view of the order.
	 */
	public function test_my_account_order_view_shows_no_serial(): void {
		wp_set_current_user( $this->customer_id );
		$this->assert_no_serial( 'My Account order view', $this->my_account_html() );
	}

	/**
	 * The Store API order response, as the customer, with the order key and billing email.
	 */
	public function test_store_api_order_response_shows_no_serial(): void {
		wp_set_current_user( $this->customer_id );
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/order/' . $this->order->get_id() );
		$request->set_param( 'key', $this->order->get_order_key() );
		$request->set_param( 'billing_email', self::BILLING_EMAIL );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), 'The Store API returns the order to its customer.' );
		$this->assert_no_serial( 'Store API order response', (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Our code calls no wp_mail (SPEC §6.1): scans src/ and the main file.
	 */
	public function test_plugin_source_never_calls_wp_mail(): void {
		$root     = dirname( __DIR__, 2 );
		$files    = array( $root . '/performant-serial-numbers.php' );
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src' ) );
		foreach ( $iterator as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		$offenders = array();
		foreach ( $files as $path ) {
			$offenders = array_merge( $offenders, $this->wp_mail_lines( $path ) );
		}
		$this->assertSame( array(), $offenders, 'Our code calls wp_mail at: ' . implode( ', ', $offenders ) );
	}

	/**
	 * While the surfaces render, WooCommerce may mail, but nothing sent comes from our code and none carries a serial.
	 */
	public function test_no_mail_from_our_code_and_none_carries_a_serial(): void {
		$sent = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, $atts ) use ( &$sent ) {
				$sent[] = array( $atts, debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
				return true;
			},
			10,
			2
		);
		$this->render_every_surface();
		remove_all_filters( 'pre_wp_mail' );
		$ours = array_filter( $sent, fn( array $call ): bool => $this->from_plugin( $call[1] ) );
		$this->assertSame( array(), array_keys( $ours ), 'Calls to wp_mail that came from our code.' );
		foreach ( $sent as [ $atts ] ) {
			$this->assert_no_serial( 'mail subject and body', (string) wp_json_encode( $atts ) );
		}
	}

	/**
	 * Renders each surface once, for the mail test.
	 */
	private function render_every_surface(): void {
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$this->email_text( $email );
		}
		wp_set_current_user( $this->customer_id );
		$this->order_received_html();
		$this->my_account_html();
	}

	/**
	 * The order-received page's HTML: the thank-you hook, then the order details template.
	 *
	 * @return string
	 */
	private function order_received_html(): string {
		$id = $this->order->get_id();
		ob_start();
		// WooCommerce's own hook names, not ours.
		do_action( 'woocommerce_thankyou', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wc_get_template(
			'order/order-details.php',
			array(
				'order_id'       => $id,
				'order'          => $this->order,
				'show_downloads' => false,
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * The My Account order view's HTML, for the logged-in customer.
	 *
	 * @return string
	 */
	private function my_account_html(): string {
		ob_start();
		// WooCommerce's own hook name, not ours.
		do_action( 'woocommerce_account_view-order_endpoint', $this->order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores
		return (string) ob_get_clean();
	}

	/**
	 * An email rendered for the fixture order, as HTML and plain text together.
	 *
	 * @param \WC_Email $email One of WooCommerce's emails.
	 * @return string
	 */
	private function email_text( $email ): string {
		$email->object = $this->order;
		if ( $email instanceof \WC_Email_Customer_Note ) {
			// The note is the one free-text field of WooCommerce's emails: the template prints it.
			$email->customer_note = 'Your order has been updated.';
		}
		if ( $email instanceof \WC_Email_Customer_Reset_Password ) {
			// Reset emails print the reset link from these two; they come from a reset request, not the order.
			$email->reset_key  = 'reset-key';
			$email->user_login = 'buyer';
		}
		if ( $email instanceof \Automattic\WooCommerce\Internal\CustomerEmailVerification\Emails\CustomerVerifyEmail ) {
			// Account-verification mail: its own fields, set as its trigger() would set them.
			$email->verify_url        = 'https://example.org/verify';
			$email->user_display_name = 'Ada';
		}
		return $email->get_content_html() . $email->get_content_plain();
	}

	/**
	 * A fixture order: completed, placed by the customer, one line with two serials.
	 *
	 * @return WC_Order
	 */
	private function completed_order_with_serials(): WC_Order {
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->save();
		$this->made[] = $product;

		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 2 );
		$item->set_total( 20 );

		$order = new WC_Order();
		$order->add_item( $item );
		$order->set_customer_id( $this->customer_id );
		$order->set_billing_first_name( 'Ada' );
		$order->set_billing_last_name( 'Buyer' );
		$order->set_billing_email( self::BILLING_EMAIL );
		$order->calculate_totals();
		$order->set_status( 'completed' );
		$order->save();
		$this->made[] = $order;

		$item_ids = array_map( 'intval', array_keys( $order->get_items() ) );
		$this->repo->insert_for_line(
			(int) $product->get_id(),
			$order->get_id(),
			$item_ids[0],
			array( 'EXPOSE-AB12', 'EXPOSE-CD34' ),
			10
		);
		return $order;
	}

	/**
	 * Fails naming the text's surface if any needle appears in it, case-insensitively.
	 *
	 * @param string $surface Which surface the text is from.
	 * @param string $text    The rendered output.
	 */
	private function assert_no_serial( string $surface, string $text ): void {
		foreach ( self::NEEDLES as $needle ) {
			$this->assertFalse( stripos( $text, $needle ) !== false, "A serial appears on {$surface}." );
		}
	}

	/**
	 * Lines in a file that call wp_mail(, as file:line.
	 *
	 * @param string $path A PHP file.
	 * @return string[]
	 */
	private function wp_mail_lines( string $path ): array {
		$found = array();
		$lines = file( $path );
		if ( false === $lines ) {
			return array();
		}
		foreach ( $lines as $number => $line ) {
			if ( preg_match( '/\bwp_mail\s*\(/', $line ) ) {
				$found[] = basename( $path ) . ':' . ( $number + 1 );
			}
		}
		return $found;
	}

	/**
	 * Whether a backtrace has a frame in this plugin's own files.
	 *
	 * @param array $frames debug_backtrace() frames.
	 * @return bool
	 */
	private function from_plugin( array $frames ): bool {
		$root = dirname( __DIR__, 2 ) . '/';
		foreach ( $frames as $frame ) {
			if ( isset( $frame['file'] ) && str_starts_with( $frame['file'], $root ) && ! str_contains( $frame['file'], '/tests/' ) ) {
				return true;
			}
		}
		return false;
	}
}
