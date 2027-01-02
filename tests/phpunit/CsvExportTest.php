<?php
/**
 * Admin\CsvExport: rows, formula guard, batches, refusals.
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,WordPress.Security,WordPress.WP.AlternativeFunctions -- Test setup.
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Admin\CsvExport;
use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Key;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WP_UnitTestCase;

/**
 * The CSV of a search (F10).
 */
class CsvExportTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		RealTables::on( $this );
		Lifecycle::activate( false );
		ShopRoles::grant();
	}

	public function tear_down() {
		$_GET     = array();
		$_REQUEST = array();
		RealTables::clean_site();
		parent::tear_down();
	}

	private function insert( string $serial, int $product_id, ?int $order_id = null, string $status = 'shipped' ): void {
		global $wpdb;
		$wpdb->insert(
			Table::name(),
			array(
				'serial'      => $serial,
				'serial_key'  => Key::of( $serial ),
				'active_key'  => Key::of( $serial ),
				'product_id'  => $product_id,
				'order_id'    => $order_id,
				'status'      => $status,
				'created_gmt' => '2026-01-01 00:00:00',
				'status_gmt'  => '2026-01-02 03:04:05',
			)
		);
	}

	/**
	 * The CSV a search produces, parsed.
	 *
	 * @param string $term   Term.
	 * @param string $status Status filter.
	 * @return list<list<string>>
	 */
	private function csv( string $term, string $status = '' ): array {
		$stream = new \SplFileObject( 'php://memory', 'w+' );
		( new CsvExport( new Repository() ) )->write( $stream, $term, $status );
		$stream->rewind();
		$text = (string) $stream->fread( 10000000 );
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $text );
		$out = array();
		$h   = fopen( 'php://memory', 'w+' );
		fwrite( $h, substr( $text, 3 ) );
		rewind( $h );
		$r = fgetcsv( $h, 0, ',', '"', '' );
		while ( false !== $r ) {
			$out[] = $r;
			$r     = fgetcsv( $h, 0, ',', '"', '' );
		}
		return $out;
	}

	public function test_header_rows_order_and_pages(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_sku( 'W-1' );
		$product->save();
		$order = wc_create_order();
		$order->set_billing_first_name( 'Zelda' );
		$order->set_billing_email( 'zelda@example.com' );
		$order->save();
		$this->insert( 'ABC', $product->get_id(), $order->get_id() );
		for ( $i = 40; $i >= 1; $i-- ) {
			$this->insert( sprintf( 'ABC-%02d', $i ), $product->get_id(), null, 0 === $i % 2 ? 'returned' : 'shipped' );
		}
		$this->insert( 'XYZ-1', $product->get_id() );

		$rows = $this->csv( 'abc' );
		$this->assertCount( 42, $rows ); // Header + exact + 40 begins-with: more than one page of 25.
		$this->assertSame( array( 'Serial', 'Product', 'SKU', 'Order number', 'Order date', 'Status', 'Status date' ), $rows[0] );
		$this->assertSame( 'ABC', $rows[1][0] );
		$this->assertSame( array( 'Widget', 'W-1', (string) $order->get_order_number() ), array_slice( $rows[1], 1, 3 ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $rows[1][4] );
		$this->assertSame( 'ABC-01', $rows[2][0] );
		$this->assertSame( 'ABC-40', $rows[41][0] );
		$this->assertSame( '', $rows[2][3] );
		$this->assertSame( '', $rows[2][4] );
		$this->assertCount( 21, $this->csv( 'abc', 'returned' ) );
		$this->assertCount( 1, $this->csv( '' ) );
		foreach ( $rows as $row ) {
			$this->assertStringNotContainsString( 'Zelda', implode( ',', $row ) );
			$this->assertStringNotContainsString( 'zelda@', implode( ',', $row ) );
		}
	}

	public function test_formula_guard_and_plain_text(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( '=cmd' );
		$product->save();
		foreach ( array( '=1+1', '+A', '-A', '@A', '<img src=x>' ) as $s ) {
			$this->insert( $s, $product->get_id() );
		}
		$all = array();
		foreach ( array( '=1+1', '+A', '-A', '@A', '<img src=x>' ) as $s ) {
			$all[] = $this->csv( $s )[1];
		}
		$this->assertSame( "'=1+1", $all[0][0] );
		$this->assertSame( "'+A", $all[1][0] );
		$this->assertSame( "'-A", $all[2][0] );
		$this->assertSame( "'@A", $all[3][0] );
		$this->assertSame( '<img src=x>', $all[4][0] );
		$this->assertSame( "'=cmd", $all[0][1] );
	}

	public function test_deleted_product(): void {
		$this->insert( 'GONE-1', 987654 );
		$row = $this->csv( 'gone-1' )[1];
		$this->assertSame( 'deleted product #987654', $row[1] );
		$this->assertSame( '', $row[2] );
	}

	public function test_batches_of_1000_without_offset_and_flat_memory(): void {
		global $wpdb;
		$table = Table::name();
		$load  = static function ( int $n ) use ( $wpdb, $table ): void {
			$wpdb->query( "DELETE FROM {$table}" );
			for ( $start = 0; $start < $n; $start += 5000 ) {
				$values = array();
				$end    = min( $n, $start + 5000 );
				for ( $i = $start; $i < $end; $i++ ) {
					$k        = sprintf( 'BULK%06d', $i );
					$values[] = "('{$k}','{$k}','{$k}',1,NULL,'shipped','2026-01-01 00:00:00','2026-01-01 00:00:00')";
				}
				$wpdb->query( "INSERT INTO {$table} (serial,serial_key,active_key,product_id,order_id,status,created_gmt,status_gmt) VALUES " . implode( ',', $values ) );
			}
		};
		$run   = function () {
			$stream = new \SplFileObject( 'php://temp/maxmemory:1024', 'w+' );
			$before = memory_get_usage();
			$peak   = 0;
			foreach ( ( new CsvExport( new Repository() ) )->rows( 'bulk', '' ) as $row ) {
				$stream->fputcsv( $row, ',', '"', '' );
				$peak = max( $peak, memory_get_usage() - $before );
			}
			return $peak;
		};

		$load( 5000 );
		$small = $run();
		$load( 50000 );
		$reads = array();
		$cb    = static function ( $q ) use ( &$reads ) {
			if ( str_contains( $q, 'ORDER BY serial_key' ) ) {
				$reads[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $cb );
		$big = $run();
		remove_filter( 'query', $cb );

		// 50 full batches, then one empty read to end. Accepted in #118 (SPEC F10 and §10 set no read count).
		$this->assertCount( 51, $reads );
		foreach ( $reads as $q ) {
			$this->assertStringNotContainsString( 'OFFSET', $q );
			$this->assertStringContainsString( 'LIMIT 1000', $q );
		}
		$this->assertLessThan( 2 * 1024 * 1024, $big - $small );
	}

	/**
	 * Run authorize() and return the wp_die() it makes. Fails if it lets the request through.
	 *
	 * @param CsvExport $export The export.
	 */
	private function refusal( CsvExport $export ): \WPDieException {
		ob_start();
		try {
			$export->authorize();
		} catch ( \WPDieException $e ) {
			return $e;
		} finally {
			$this->assertSame( '', ob_get_clean() );
		}
		$this->fail( 'Expected a refusal.' );
	}

	public function test_editor_and_customer_get_403_with_no_output(): void {
		$_GET   = array( 's' => 'abc' );
		$export = new CsvExport( new Repository() );
		foreach ( array( 'editor', 'customer' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$e = $this->refusal( $export );
			$this->assertSame( 403, $e->getCode(), $role );
			$this->assertSame( 'Sorry, you are not allowed to do that.', $e->getMessage(), $role );
		}
	}

	public function test_wrong_nonce_is_refused_after_the_capability_check(): void {
		$_GET = array( 's' => 'abc' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$_REQUEST['_wpnonce'] = 'wrong';
		$e                    = $this->refusal( new CsvExport( new Repository() ) );
		// The capability passed (a shop manager has edit_shop_orders), so the refusal is the nonce's, not the role's.
		$this->assertSame( 403, $e->getCode() );
		$this->assertNotSame( 'Sorry, you are not allowed to do that.', $e->getMessage() );
	}

	public function test_button_url_carries_term_status_and_nonce(): void {
		$url = CsvExport::url( 'abc', 'shipped' );
		$this->assertStringContainsString( 'action=perfserial_export_csv', $url );
		$this->assertStringContainsString( 's=abc', $url );
		$this->assertStringContainsString( 'status=shipped', $url );
		$this->assertStringContainsString( '_wpnonce=', $url );
	}

	public function test_range_download_rows_and_refusal(): void {
		foreach ( array( 'A150', 'A120', 'A140', 'A100' ) as $serial ) {
			$this->insert( $serial, 7 );
		}
		$this->insert( 'A130', 8 );
		$stream = new \SplFileObject( 'php://memory', 'w+' );
		( new CsvExport( new Repository() ) )->write(
			$stream,
			'',
			'',
			false,
			array(
				'product' => 7,
				'from'    => 'A120',
				'to'      => 'A150',
			)
		);
		$stream->rewind();
		$text = (string) $stream->fread( 100000 );
		$rows = array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '' ), explode( "\n", trim( substr( $text, 3 ) ) ) );
		$this->assertSame( array( 'A120', 'A140', 'A150' ), array_slice( array_column( $rows, 0 ), 1 ) );

		$url = CsvExport::range_url( 7, 'A120', 'A150', '' );
		$this->assertStringContainsString( 'mode=range', $url );
		$this->assertStringContainsString( 'product=7', $url );
		$this->assertStringContainsString( 'from=A120', $url );

		$_GET = array( 'mode' => 'range' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		( new CsvExport( new Repository() ) )->authorize();
	}
}
