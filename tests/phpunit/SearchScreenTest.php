<?php
/**
 * Admin\SearchScreen: menu, states, escaping, keep-data switch.
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown,WordPress.WP.GlobalVariablesOverride,WordPress.DB.DirectDatabaseQuery,WordPress.Security -- Test setup.
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Admin\SearchScreen;
use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * Covers the screen's rendering and its one write.
 */
class SearchScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
		ShopRoles::grant();
		get_role( 'administrator' )->add_cap( 'manage_woocommerce' );
	}

	public function tear_down() {
		$_GET  = array();
		$_POST = array();
		RealTables::clean_site();
		parent::tear_down();
	}

	private function html( array $get = array() ): string {
		$_GET = $get;
		ob_start();
		( new SearchScreen( new Repository() ) )->render();
		return (string) ob_get_clean();
	}

	private function insert( string $serial, int $product_id, ?int $order_id ): void {
		global $wpdb;
		$wpdb->insert(
			Table::name(),
			array(
				'serial'      => $serial,
				'serial_key'  => \Performant\SerialNumbers\Serial\Key::of( $serial ),
				'active_key'  => \Performant\SerialNumbers\Serial\Key::of( $serial ),
				'product_id'  => $product_id,
				'order_id'    => $order_id,
				'status'      => 'shipped',
				'created_gmt' => '2026-01-01 00:00:00',
				'status_gmt'  => '2026-01-01 00:00:00',
			)
		);
	}

	public function test_menu_visible_to_shop_manager_not_editor(): void {
		$GLOBALS['menu']    = array();
		$GLOBALS['submenu'] = array();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		add_menu_page( 'WooCommerce', 'WooCommerce', 'edit_shop_orders', 'woocommerce' );
		( new SearchScreen( new Repository() ) )->add_menu();
		$this->assertNotEmpty( $this->visible_slugs( 'perfserial' ) );
		$this->assertTrue( $this->can_open( 'perfserial' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$GLOBALS['submenu'] = array();
		( new SearchScreen( new Repository() ) )->add_menu();
		$this->assertFalse( $this->can_open( 'perfserial' ) );
	}

	/**
	 * WordPress's own access check for a plugin page.
	 *
	 * @param string $slug Page slug.
	 */
	private function can_open( string $slug ): bool {
		$GLOBALS['pagenow']     = 'admin.php';
		$GLOBALS['plugin_page'] = $slug;
		$GLOBALS['parent_file'] = null;
		$GLOBALS['typenow']     = '';
		return (bool) user_can_access_admin_page();
	}

	/**
	 * Slugs of the submenu under WooCommerce matching the given one.
	 *
	 * @param string $slug Slug.
	 * @return array<int,array>
	 */
	private function visible_slugs( string $slug ): array {
		global $submenu;
		return array_filter(
			$submenu['woocommerce'] ?? array(),
			static fn( $item ) => $slug === $item[2] && current_user_can( $item[1] )
		);
	}

	public function test_empty_state_has_orders_link_and_no_form(): void {
		$html = $this->html();
		$this->assertStringContainsString( 'No serial numbers yet. Open an order and use the Serial numbers box.', $html );
		$this->assertStringContainsString( 'href=', $html );
		$this->assertStringNotContainsString( 'name="s"', $html );
	}

	public function test_download_button_only_with_results(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->insert( 'ABC-123', 1, null );
		$html = $this->html(
			array(
				's'      => 'abc',
				'status' => 'shipped',
			)
		);
		$this->assertStringContainsString( 'Download CSV', $html );
		$this->assertStringContainsString( 'action=perfserial_export_csv', $html );
		$this->assertStringContainsString( 'status=shipped', $html );
		$this->assertStringContainsString( '_wpnonce=', $html );
		$this->assertStringNotContainsString( 'Download CSV', $this->html() );
		$this->assertStringNotContainsString( 'Download CSV', $this->html( array( 's' => 'zzz-999' ) ) );
	}

	public function test_no_match_names_the_key(): void {
		$this->insert( 'ABC-123', 1, null );
		$this->assertStringContainsString( 'No serial matches ZZZ999.', $this->html( array( 's' => 'zzz-999' ) ) );
	}

	public function test_short_term_says_exact_only(): void {
		$this->insert( 'ABC-123', 1, null );
		$this->assertStringContainsString( 'Showing exact matches only: type at least 3 characters', $this->html( array( 's' => 'AB' ) ) );
	}

	public function test_no_term_shows_hint(): void {
		$this->insert( 'ABC-123', 1, null );
		$this->assertStringContainsString( 'Type a serial number, or its first 3 characters.', $this->html() );
	}

	public function test_deleted_product_unlinked_order_and_escaping(): void {
		$bad = '<img src=x onerror=alert(1)>';
		$this->insert( $bad, 99999999, null );
		$html = $this->html( array( 's' => $bad ) );
		$this->assertStringContainsString( 'deleted product #99999999', $html );
		$this->assertStringContainsString( 'not linked', $html );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
	}

	public function test_keep_data_stored_by_administrator_with_autoload_off(): void {
		global $wpdb;
		delete_option( Lifecycle::KEEP_DATA_OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['keep_data']   = '1';
		$_REQUEST['_wpnonce'] = wp_create_nonce( SearchScreen::ACTION );
		( new SearchScreen( new Repository() ) )->save_keep_data();
		$this->assertSame( '1', get_option( Lifecycle::KEEP_DATA_OPTION ) );
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Lifecycle::KEEP_DATA_OPTION ) ) );
	}

	public function test_keep_data_refused_without_capability(): void {
		update_option( Lifecycle::KEEP_DATA_OPTION, '0', false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST['keep_data']   = '1';
		$_REQUEST['_wpnonce'] = wp_create_nonce( SearchScreen::ACTION );
		try {
			( new SearchScreen( new Repository() ) )->save_keep_data();
			$this->fail( 'Expected wp_die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( '0', get_option( Lifecycle::KEEP_DATA_OPTION ) );
		}
	}

	public function test_keep_data_refused_with_bad_nonce(): void {
		update_option( Lifecycle::KEEP_DATA_OPTION, '0', false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['keep_data']   = '1';
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			( new SearchScreen( new Repository() ) )->save_keep_data();
			$this->fail( 'Expected wp_die.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( '0', get_option( Lifecycle::KEEP_DATA_OPTION ) );
		}
	}

	public function test_range_mode_lists_rows_note_and_enqueues_select(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		foreach ( array( 'A100', 'A120', 'A130', 'A140', 'A150' ) as $serial ) {
			$this->insert( $serial, 7, null );
		}
		$this->insert( 'A125', 8, null );
		if ( ! wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
			wp_register_script( 'wc-enhanced-select', false, array(), '1', true );
		}
		wp_dequeue_script( 'wc-enhanced-select' );
		$html = $this->html(
			array(
				'mode'    => 'range',
				'product' => '7',
				'from'    => 'A120',
				'to'      => 'A140',
			)
		);
		$this->assertStringContainsString( 'A120', $html );
		$this->assertStringContainsString( 'A140', $html );
		$this->assertStringNotContainsString( 'A150', $html );
		$this->assertStringNotContainsString( 'A125', $html );
		$this->assertStringContainsString( 'A9 comes after A100', $html );
		$this->assertStringContainsString( 'aria-current="page">Range', $html );
		$this->assertStringContainsString( 'mode=range', $html );
		$this->assertTrue( wp_script_is( 'wc-enhanced-select', 'enqueued' ) );

		wp_dequeue_script( 'wc-enhanced-select' );
		$this->html( array( 's' => 'a12' ) );
		$this->assertFalse( wp_script_is( 'wc-enhanced-select', 'enqueued' ) );
	}

	public function test_range_messages_run_no_query(): void {
		global $wpdb;
		$this->insert( 'A120', 7, null );
		$reversed      = array(
			'mode'    => 'range',
			'product' => '7',
			'from'    => 'A140',
			'to'      => 'A120',
		);
		$missing       = array(
			'mode'    => 'range',
			'product' => '7',
			'from'    => 'A120',
			'to'      => '',
		);
		$wpdb->queries = array();
		$html          = $this->html( $reversed );
		$this->assertStringContainsString( 'From comes after To. Swap them and search again.', $html );
		$html .= $this->html( $missing );
		$this->assertStringContainsString( 'Choose a product and enter both ends of the range.', $html );
		$range_queries = array_filter(
			(array) $wpdb->queries,
			static fn( $q ) => str_contains( $q[0], 'BETWEEN' )
		);
		$this->assertSame( array(), $range_queries );
		$none = $this->html(
			array(
				'mode'    => 'range',
				'product' => '7',
				'from'    => 'B1',
				'to'      => 'B9',
			)
		);
		$this->assertStringContainsString( 'No serial in this range.', $none );
	}
}
