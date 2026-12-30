<?php
/**
 * Admin\ImportScreen: the supplier import view (SPEC F12).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,WordPress.Security -- Test setup.
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Admin\SearchScreen;
use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * Covers what the view prints, who may open it and where its scripts load.
 */
class ImportScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
		ShopRoles::grant();
		wp_dequeue_script( 'perfserial-supplier-import' );
		wp_dequeue_script( 'perfserial-supplier-import-csv' );
	}

	public function tear_down() {
		$_GET = array();
		RealTables::clean_site();
		parent::tear_down();
	}

	private function html( string $role, array $get ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$_GET = $get;
		ob_start();
		( new SearchScreen( new Repository() ) )->render();
		return (string) ob_get_clean();
	}

	public function test_view_prints_the_field_the_preview_and_the_refused_box(): void {
		$html = $this->html( 'shop_manager', array( 'view' => 'import' ) );
		$this->assertStringContainsString( 'type="file"', $html );
		$this->assertStringContainsString( 'accept=".csv,.txt,text/csv,text/plain"', $html );
		$this->assertStringContainsString( 'id="perfserial-import-preview"', $html );
		$this->assertStringContainsString( 'id="perfserial-import-refused"', $html );
		$this->assertStringContainsString( 'Copy refused rows', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertTrue( wp_script_is( 'perfserial-supplier-import', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'perfserial-supplier-import-csv', 'enqueued' ) );
	}

	public function test_scripts_load_on_this_view_only(): void {
		$this->html( 'shop_manager', array() );
		$this->assertFalse( wp_script_is( 'perfserial-supplier-import', 'enqueued' ) );
		$this->html( 'shop_manager', array( 'view' => 'other' ) );
		$this->assertFalse( wp_script_is( 'perfserial-supplier-import', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'perfserial-supplier-import-csv', 'enqueued' ) );
	}

	public function test_no_form_without_the_table(): void {
		global $wpdb;
		$name = Table::name();
		$wpdb->query( "DROP TABLE IF EXISTS {$name}" );
		$html = $this->html( 'shop_manager', array( 'view' => 'import' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringNotContainsString( 'type="file"', $html );
		$this->assertFalse( wp_script_is( 'perfserial-supplier-import', 'enqueued' ) );
	}

	public function test_editor_gets_403(): void {
		$code = 0;
		add_filter(
			'wp_die_handler',
			static function () use ( &$code ) {
				return static function ( $message, $title, $args ) use ( &$code ) {
					$code = (int) ( $args['response'] ?? 0 );
					throw new \RuntimeException( 'died' );
				};
			}
		);
		try {
			$this->html( 'editor', array( 'view' => 'import' ) );
			$this->fail( 'Expected wp_die.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 403, $code );
		}
		$this->assertFalse( wp_script_is( 'perfserial-supplier-import', 'enqueued' ) );
	}

	public function test_search_view_shows_the_link_to_a_shop_manager_only(): void {
		$this->assertStringContainsString( 'view=import', $this->html( 'shop_manager', array() ) );
		$this->assertStringContainsString( 'Import a supplier&#039;s file', $this->html( 'shop_manager', array() ) );
		$this->assertStringNotContainsString( 'view=import', $this->html( 'editor', array() ) );
	}
}
