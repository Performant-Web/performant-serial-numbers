<?php
/**
 * Status\Diagnostics and Status\SiteHealth: the copy-paste block and the Site Health section and test (CORE C8).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown,WordPress.WP.GlobalVariablesOverride,WordPress.DB.DirectDatabaseQuery,WordPress.Security,WordPress.DB.PreparedSQL,WordPress.NamingConventions.PrefixAllGlobals -- Test setup; the core filter names are the point of the test.
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Admin\SearchScreen;
use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Key;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use Performant\SerialNumbers\Status\Diagnostics;
use Performant\SerialNumbers\Status\Header;
use Performant\SerialNumbers\Status\SiteHealth;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers what the diagnostics text holds and leaves out, and the two Site Health hooks.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	/**
	 * The home URL the install set, read once so the leak test compares against it.
	 *
	 * @var string
	 */
	private static $install_home = '';

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::$install_home = (string) get_option( 'home' );
	}

	/**
	 * Runs once, after the last test's rollback, so a home write that survived any test fails the class whatever the order.
	 * The cache is cleared first so the read goes to the database, the same as a later test's read would.
	 */
	public static function tear_down_after_class() {
		wp_cache_delete( 'home', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		self::assertSame( self::$install_home, get_option( 'home' ), 'A home option write survived a test rollback.' );
		parent::tear_down_after_class();
	}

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
		remove_filter( 'pre_option_home', array( self::class, 'example_home' ) );
		$this->remove_orders();
		RealTables::clean_site();
		parent::tear_down();
	}

	private function diagnostics(): Diagnostics {
		$repo = new Repository();
		return new Diagnostics( new Header( $repo ), $repo );
	}

	private function insert( string $serial, string $status, int $order_id ): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			Table::name(),
			array(
				'serial'        => $serial,
				'serial_key'    => Key::of( $serial ),
				'active_key'    => 'shipped' === $status ? Key::of( $serial ) : null,
				'product_id'    => 1,
				'order_id'      => $order_id,
				'order_item_id' => 1,
				'status'        => $status,
				'created_gmt'   => $now,
				'status_gmt'    => $now,
			)
		);
	}

	public function test_text_has_the_environment_and_plugin_lines(): void {
		$text = $this->diagnostics()->text();
		foreach ( array( 'WordPress: ', 'PHP: ', 'Database server: ', 'Web server: ', 'Multisite: ', 'WooCommerce: ', 'Plugin version: ', 'Table version stored: ', 'Table version expected: ', 'Table present: ', 'Row count: ', 'Row cap: ', 'Keep data on uninstall: ', 'Scheduled events: none', 'Log: none', 'Detected problems: none' ) as $line ) {
			$this->assertStringContainsString( $line, $text );
		}
		$this->assertStringContainsString( 'Active plugins: ', $text );
		$this->assertStringContainsString( 'Theme: ', $text );
	}

	/**
	 * The home URL the text test uses. A named callback so tear_down() can remove exactly this filter.
	 */
	public static function example_home(): string {
		return 'https://example.org/shop/path';
	}

	/**
	 * The home URL the test's text should show: a filter, not update_option(), so nothing is written to the database.
	 * ALTER TABLE commits implicitly in MySQL and would keep an option written before it, so the ALTERs run first.
	 */
	public function test_text_never_holds_a_serial_an_email_an_order_or_a_home_path(): void {
		global $wpdb;
		// Start order ids at 900000 so the id cannot be mistaken for a version, a count or a setting in the text.
		$wpdb->query( "ALTER TABLE {$wpdb->posts} AUTO_INCREMENT = 900000" );
		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}wc_orders'" ) ) {
			$wpdb->query( "ALTER TABLE {$wpdb->prefix}wc_orders AUTO_INCREMENT = 900000" );
		}
		add_filter( 'pre_option_home', array( self::class, 'example_home' ) );
		$order = new WC_Order();
		$order->set_billing_email( 'a@example.com' );
		$order->save();
		$order_id = $order->get_id();
		$this->assertGreaterThanOrEqual( 900000, $order_id );
		$this->insert( 'SECRET123', 'shipped', $order_id );

		$text = $this->diagnostics()->text();
		$this->assertStringNotContainsString( 'SECRET123', $text );
		$this->assertStringNotContainsString( 'a@example.com', $text );
		$this->assertStringNotContainsString( '/shop/path', $text );
		$this->assertDoesNotMatchRegularExpression( '/\b' . $order_id . '\b/', $text );
		$this->assertStringContainsString( 'Home URL: https://example.org', $text );
		$this->assertStringContainsString( 'Row count: 1', $text );
	}

	/**
	 * Runs right after the order-id test (PHPUnit keeps file order). The home URL must be what the install set:
	 * if an earlier test's write survived its rollback, this fails.
	 */
	public function test_home_option_is_still_the_install_value(): void {
		$this->assertSame( self::$install_home, get_option( 'home' ) );
	}

	public function test_missing_table_is_listed_as_a_problem_with_its_fix_and_site_health_is_critical(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Table::name() );

		$text = $this->diagnostics()->text();
		$this->assertStringContainsString( 'The serial numbers table is missing or out of date', $text );
		$this->assertStringContainsString( 'Repair', $text );
		$this->assertStringContainsString( 'Table present: no', $text );

		$test = SiteHealth::table_test();
		$this->assertSame( 'critical', $test['status'] );
		$this->assertSame( 'The serial numbers table is missing or out of date', $test['label'] );
		$this->assertStringContainsString( 'page=perfserial', $test['actions'] );
		$this->assertStringContainsString( Header::LEARN_URL, $test['actions'] );

		Table::repair();
		$this->assertSame( 'good', SiteHealth::table_test()['status'] );
		$this->assertSame( 'The serial numbers table is ready', SiteHealth::table_test()['label'] );
	}

	public function test_debug_information_filter_adds_the_section_without_the_plugins_list(): void {
		$info = apply_filters( 'debug_information', array() );
		$this->assertArrayHasKey( 'performant-serial-numbers', $info );
		$section = $info['performant-serial-numbers'];
		$this->assertSame( 'Performant Serial Numbers', $section['label'] );
		$this->assertArrayHasKey( 'table_present', $section['fields'] );
		$this->assertArrayHasKey( 'keep_data', $section['fields'] );
		$this->assertArrayNotHasKey( 'active_plugins', $section['fields'] );
	}

	/**
	 * A plugin cron event must be named in the copied text; a fixed "none" would be false the moment one is added.
	 */
	public function test_scheduled_events_line_names_our_cron_event_with_its_next_run(): void {
		$when = time() + 3600;
		wp_schedule_single_event( $when, 'perfserial_test_event' );
		$text = $this->diagnostics()->text();
		wp_clear_scheduled_hook( 'perfserial_test_event' );

		$this->assertStringContainsString( 'Scheduled events: perfserial_test_event (next run ' . gmdate( 'Y-m-d H:i', $when ) . ' UTC)', $text );
		$this->assertStringNotContainsString( 'Scheduled events: none', $text );
	}

	/**
	 * Another plugin's cron event is not ours to list, so with only that one scheduled the line still says "none".
	 */
	public function test_scheduled_events_line_says_none_without_our_cron_events(): void {
		wp_clear_scheduled_hook( 'perfserial_test_event' );
		wp_schedule_single_event( time() + 3600, 'some_other_plugin_event' );
		$text = $this->diagnostics()->text();
		wp_clear_scheduled_hook( 'some_other_plugin_event' );

		$this->assertStringContainsString( 'Scheduled events: none', $text );
	}

	/**
	 * The "Log" line says the plugin keeps no log, which is only true while it has no log option and writes no log file.
	 */
	public function test_plugin_keeps_no_log_option_or_log_file(): void {
		global $wpdb;
		$this->diagnostics()->text();
		$log_options = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $wpdb->esc_like( 'perfserial_' ) . '%log%' ) );
		$this->assertSame( array(), $log_options, 'A perfserial_ log option would make the "Log" line false.' );

		$src   = dirname( __DIR__, 2 ) . '/src';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads our own source in a test, not a remote URL.
			$code = (string) file_get_contents( $file->getPathname() );
			foreach ( array( 'error_log(', 'file_put_contents(', 'fopen(' ) as $writer ) {
				$this->assertStringNotContainsString( $writer, $code, $file->getFilename() . ' writes a file, so the "Log" line would be false.' );
			}
		}
	}

	public function test_site_health_test_is_registered(): void {
		SiteHealth::register();
		$tests = apply_filters( 'site_status_tests', array() );
		$this->assertArrayHasKey( 'perfserial_table', $tests['direct'] );
	}

	/**
	 * Run the plugin's own admin_enqueue_scripts callbacks on the current screen. Other vendors' callbacks are skipped:
	 * they are not ours to test, and some need a full site to run.
	 */
	private function run_our_admin_enqueue_callbacks(): void {
		global $wp_filter;
		foreach ( $wp_filter['admin_enqueue_scripts']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && is_object( $fn[0] ) && str_starts_with( get_class( $fn[0] ), 'Performant\\SerialNumbers\\' ) ) {
					call_user_func( $fn );
				}
			}
		}
	}

	/**
	 * Other admin screens must not get the script; our screen must.
	 */
	public function test_diagnostics_script_is_enqueued_only_on_our_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertFalse( has_action( 'admin_enqueue_scripts', array( Diagnostics::class, 'enqueue' ) ) );
		foreach ( array( 'dashboard', 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen_id ) {
			set_current_screen( $screen_id );
			$_GET = array();
			wp_dequeue_script( Diagnostics::HANDLE );
			$this->run_our_admin_enqueue_callbacks();
			$this->assertFalse( wp_script_is( Diagnostics::HANDLE, 'enqueued' ), $screen_id );
		}

		$screen = new SearchScreen( new Repository() );
		ob_start();
		$screen->render();
		ob_end_clean();
		$this->assertTrue( wp_script_is( Diagnostics::HANDLE, 'enqueued' ) );
		wp_dequeue_script( Diagnostics::HANDLE );
	}

	/**
	 * The copy script's strings must translate, so its text domain is registered with WordPress.
	 */
	public function test_diagnostics_script_translations_use_our_text_domain(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$screen = new SearchScreen( new Repository() );
		ob_start();
		$screen->render();
		ob_end_clean();
		$this->assertSame( 'performant-serial-numbers', wp_scripts()->registered[ Diagnostics::HANDLE ]->textdomain ?? '' );
		wp_dequeue_script( Diagnostics::HANDLE );
	}
}
