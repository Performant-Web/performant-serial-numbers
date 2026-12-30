<?php
/**
 * Lifecycle: upgrade, activation on every site, and uninstall with "keep data" (SPEC §11, §14, CORE C12).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * Covers Lifecycle. The multisite tests run in bin/check's multisite PHPUnit run and skip on single site.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Schema checks on our own table.
 */
class LifecycleTest extends WP_UnitTestCase {

	/**
	 * Sites a test created, deleted in tear_down.
	 *
	 * @var int[]
	 */
	private array $sites = array();

	/**
	 * The network's active plugins before the test.
	 *
	 * @var mixed
	 */
	private $sitewide;

	public function set_up() {
		parent::set_up();
		RealTables::on( $this );
		RealTables::clean_site();
		$this->sitewide = get_site_option( 'active_sitewide_plugins', array() );
	}

	public function tear_down() {
		foreach ( $this->sites as $site_id ) {
			wp_delete_site( $site_id );
		}
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', $this->sitewide );
		}
		RealTables::clean_site();
		parent::tear_down();
	}

	public function test_maybe_upgrade_creates_the_table_and_stores_the_version_without_autoload() {
		global $wpdb;
		$this->assertFalse( Table::exists() );
		Lifecycle::maybe_upgrade();
		$this->assertTrue( Table::exists() );
		$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( Lifecycle::VERSION_OPTION ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Lifecycle::VERSION_OPTION ) );
		$this->assertNotContains( $autoload, wp_autoload_values_to_autoload() );
	}

	public function test_a_second_run_changes_nothing() {
		Lifecycle::maybe_upgrade();
		$writes = array();
		$spy    = static function ( $query ) use ( &$writes ) {
			if ( preg_match( '/^\s*(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|REPLACE)\b/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $spy );
		Lifecycle::maybe_upgrade();
		remove_filter( 'query', $spy );
		$this->assertSame( array(), $writes );
		$this->assertTrue( Table::is_current() );
	}

	public function test_version_2_recomputes_the_keys_of_minus_sign_serials_only() {
		$this->at_version_1();
		$ab     = $this->old_row( "AB\u{2212}1234", 'shipped', 10 );
		$cd     = $this->old_row( "CD\u{2212}5", 'returned', 10 );
		$ef     = $this->old_row( 'EF-6', 'shipped', 10 );
		$ef_was = $this->row( $ef );
		Lifecycle::maybe_upgrade();
		$this->assertSame( 2, (int) get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertSame( 'AB1234', $this->row( $ab )['serial_key'] );
		$this->assertSame( 'AB1234', $this->row( $ab )['active_key'] );
		$this->assertSame( 'CD5', $this->row( $cd )['serial_key'] );
		$this->assertNull( $this->row( $cd )['active_key'] );
		$this->assertSame( 'returned', $this->row( $cd )['status'] );
		$this->assertSame( $ef_was, $this->row( $ef ) );

		$after = array( $this->row( $ab ), $this->row( $cd ), $this->row( $ef ) );
		update_option( Lifecycle::VERSION_OPTION, 1, false );
		$writes = $this->writes_during( array( Lifecycle::class, 'maybe_upgrade' ) );
		$this->assertSame( array(), $writes );
		$this->assertSame( $after, array( $this->row( $ab ), $this->row( $cd ), $this->row( $ef ) ) );
	}

	public function test_version_2_keeps_the_old_active_key_when_the_new_one_is_shipped_already() {
		$this->at_version_1();
		$minus = $this->old_row( "AB\u{2212}1234", 'shipped', 10 );
		$plain = $this->old_row( 'AB1234', 'shipped', 10 );
		$old   = $this->row( $minus );
		Lifecycle::maybe_upgrade();
		$this->assertSame( 2, (int) get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertSame( 2, $this->row_count() );
		$this->assertSame( 'shipped', $this->row( $minus )['status'] );
		$this->assertSame( 'shipped', $this->row( $plain )['status'] );
		$this->assertSame( 'AB1234', $this->row( $minus )['serial_key'] );
		$this->assertSame( $old['active_key'], $this->row( $minus )['active_key'] );
		$this->assertSame( 'AB1234', $this->row( $plain )['active_key'] );
	}

	public function test_a_failed_batch_leaves_version_1_for_the_next_load() {
		$this->at_version_1();
		$this->old_row( "AB\u{2212}1234", 'shipped', 10 );
		$fail = static function ( $query ) {
			return 0 === strpos( $query, 'UPDATE ' ) && false !== strpos( $query, Table::name() ) ? 'UPDATE perfserial_no_such_table SET x = 1' : $query;
		};
		add_filter( 'query', $fail );
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		Lifecycle::maybe_upgrade();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $fail );
		$this->assertSame( 1, (int) get_option( Lifecycle::VERSION_OPTION ) );
		Lifecycle::maybe_upgrade();
		$this->assertSame( 2, (int) get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_no_scheduled_event_of_ours() {
		Lifecycle::activate( false );
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				$this->assertStringNotContainsString( 'perfserial', (string) $hook );
			}
		}
	}

	public function test_uninstall_removes_the_registry_and_nothing_else() {
		$this->seed();
		Lifecycle::uninstall();
		$this->assertFalse( Table::exists() );
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertFalse( get_option( Lifecycle::KEEP_DATA_OPTION ) );
		$this->assertFalse( get_transient( 'perfserial_short_lines' ) );
		$this->assertSame( 'x', get_option( 'perfserial_other_x' ) );
	}

	public function test_uninstall_with_keep_data_removes_nothing() {
		$this->seed();
		update_option( Lifecycle::KEEP_DATA_OPTION, '1', false );
		Lifecycle::uninstall();
		$this->assertTrue( Table::exists() );
		$this->assertSame( 1, $this->row_count() );
		$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertSame( '1', get_option( Lifecycle::KEEP_DATA_OPTION ) );
		$this->assertSame( 3, get_transient( 'perfserial_short_lines' ) );
	}

	public function test_network_activation_creates_the_table_on_every_site() {
		$second = $this->new_site();
		$this->assertFalse( $this->table_exists_on( $second ) );
		Lifecycle::activate( true );
		$this->assertTrue( $this->table_exists_on( get_main_site_id() ) );
		$this->assertTrue( $this->table_exists_on( $second ) );
	}

	public function test_a_new_site_gets_the_table_only_when_network_active() {
		$this->assertFalse( $this->table_exists_on( $this->new_site() ), 'not network-active' );
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFSERIAL_FILE ) => time() ) );
		$this->assertTrue( $this->table_exists_on( $this->new_site() ) );
	}

	public function test_deleting_a_site_drops_its_table() {
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFSERIAL_FILE ) => time() ) );
		$site = $this->new_site();
		$this->assertTrue( $this->table_exists_on( $site ) );
		wp_delete_site( $site );
		$this->sites = array();
		$this->assertFalse( $this->table_exists_on( $site ) );
	}

	public function test_uninstall_clears_every_site() {
		$second = $this->new_site();
		Lifecycle::activate( true );
		Lifecycle::uninstall();
		$this->assertFalse( $this->table_exists_on( get_main_site_id() ) );
		$this->assertFalse( $this->table_exists_on( $second ) );
		switch_to_blog( $second );
		$version = get_option( Lifecycle::VERSION_OPTION );
		restore_current_blog();
		$this->assertFalse( $version );
	}

	/**
	 * The table with one row, both options, the transient and an unrelated option of ours.
	 */
	private function seed(): void {
		global $wpdb;
		Lifecycle::maybe_upgrade();
		$wpdb->insert(
			Table::name(),
			array(
				'serial'      => 'abc-1',
				'serial_key'  => 'ABC1',
				'active_key'  => 'ABC1',
				'product_id'  => 7,
				'status'      => 'shipped',
				'created_gmt' => '2026-12-26 00:00:00',
				'status_gmt'  => '2026-12-26 00:00:00',
			)
		);
		update_option( Lifecycle::KEEP_DATA_OPTION, '', false );
		set_transient( 'perfserial_short_lines', 3, HOUR_IN_SECONDS );
		update_option( 'perfserial_other_x', 'x', false );
	}

	/**
	 * The table as v0.1 left it: created, with the stored version at 1.
	 */
	private function at_version_1(): void {
		Table::create();
		update_option( Lifecycle::VERSION_OPTION, 1, false );
	}

	/**
	 * A row keyed by the v0.1 rule, which kept U+2212 in the key.
	 *
	 * @param string $serial     The serial.
	 * @param string $status     'shipped' or 'returned'.
	 * @param int    $product_id Product id.
	 * @return int The row id.
	 */
	private function old_row( string $serial, string $status, int $product_id ): int {
		global $wpdb;
		$key = (string) preg_replace( '/[\s\p{Z}\x{2D}\x{2010}-\x{2015}]+/u', '', mb_strtoupper( $serial ) );
		$wpdb->insert(
			Table::name(),
			array(
				'serial'      => $serial,
				'serial_key'  => $key,
				'active_key'  => 'shipped' === $status ? $key : null,
				'product_id'  => $product_id,
				'status'      => $status,
				'created_gmt' => '2026-12-26 00:00:00',
				'status_gmt'  => '2026-12-26 00:00:00',
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * One row's keys and status.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>
	 */
	private function row( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT serial_key, active_key, status, serial FROM ' . Table::name() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table.
	}

	/**
	 * The write queries to our table a callback sends.
	 *
	 * @param callable $callback Runs with the spy on.
	 * @return string[]
	 */
	private function writes_during( callable $callback ): array {
		$writes = array();
		$spy    = static function ( $query ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query ) && false !== strpos( $query, Table::name() ) ) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $spy );
		$callback();
		remove_filter( 'query', $spy );
		return $writes;
	}

	private function row_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Table::name() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table.
	}

	/**
	 * A new site on the network; skips the test on single site.
	 */
	private function new_site(): int {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: runs in the multisite PHPUnit run.' );
		}
		$site          = (int) self::factory()->blog->create();
		$this->sites[] = $site;
		return $site;
	}

	private function table_exists_on( int $site_id ): bool {
		global $wpdb;
		$name = $wpdb->get_blog_prefix( $site_id ) . Table::BASE_NAME;
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
	}
}
