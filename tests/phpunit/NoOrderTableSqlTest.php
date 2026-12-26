<?php
/**
 * Our code never names a WooCommerce order table, so it works with HPOS on and off (SPEC §6.3, §12).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A static scan of our PHP for SQL that reads WooCommerce's order tables or the posts tables.
 */
class NoOrderTableSqlTest extends TestCase {

	/**
	 * Names that must not appear, lower case. Substring match, so `wc_orders` also catches `wc_orders_meta`.
	 */
	private const BANNED = array(
		'wc_orders',
		'wc_order_addresses',
		'wc_order_operational_data',
		'woocommerce_order_items',
		'woocommerce_order_itemmeta',
		'$wpdb->posts',
		'$wpdb->postmeta',
	);

	/**
	 * The prefix joined to `posts` or `postmeta`, as `{$wpdb->prefix}posts` or `$wpdb->prefix . 'posts'`.
	 */
	private const PREFIXED_POSTS = '/prefix\}?\s*\.?\s*[\'"]?(?:posts|postmeta)\b/i';

	/**
	 * No file of ours names an order table or the posts tables.
	 */
	public function test_no_source_file_names_an_order_table(): void {
		$found = array();
		foreach ( $this->source_files() as $relative => $path ) {
			// A local file of ours, read in a test; not a remote request.
			$code  = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$found = array_merge( $found, $this->violations_in( $relative, $code ) );
		}
		$this->assertSame(
			array(),
			$found,
			"Our code names a WooCommerce order table (SPEC §6.3). Read orders through wc_get_order(), wc_get_orders() or WC_Order_Item.\n" . implode( "\n", $found )
		);
	}

	/**
	 * Self-check: the scanner flags an order table name and the prefixed posts tables.
	 */
	public function test_scanner_flags_an_order_table_name(): void {
		$this->assertNotSame( array(), $this->violations_in( 'self-check', '$sql = "SELECT id FROM {$wpdb->prefix}wc_orders";' ) );
		$this->assertNotSame( array(), $this->violations_in( 'self-check', '$sql = "SELECT id FROM {$wpdb->prefix}posts";' ) );
		$this->assertNotSame( array(), $this->violations_in( 'self-check', '$sql = $wpdb->prefix . \'postmeta\';' ) );
	}

	/**
	 * Self-check: the scanner leaves our own table alone.
	 */
	public function test_scanner_ignores_our_own_table(): void {
		$this->assertSame( array(), $this->violations_in( 'self-check', '$sql = "SELECT id FROM {$wpdb->prefix}perfserial_serials";' ) );
	}

	/**
	 * Every PHP file the check covers: src/, the bootstrap and uninstall.php. Test files are not scanned.
	 *
	 * @return array<string, string> Path relative to the plugin root => absolute path.
	 */
	private function source_files(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array(
			'performant-serial-numbers.php' => $root . '/performant-serial-numbers.php',
			'uninstall.php'                 => $root . '/uninstall.php',
		);

		$tree = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $tree as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[ substr( $file->getPathname(), strlen( $root ) + 1 ) ] = $file->getPathname();
			}
		}
		ksort( $files );
		return $files;
	}

	/**
	 * Each line of the code that names a banned table or a prefixed posts table, as "file:line names X".
	 *
	 * @param string $file The file, for the message.
	 * @param string $code The PHP source.
	 * @return string[]
	 */
	private function violations_in( string $file, string $code ): array {
		$found = array();
		foreach ( preg_split( '/\R/', $code ) as $index => $line ) {
			$lower = strtolower( $line );
			foreach ( self::BANNED as $name ) {
				if ( false !== strpos( $lower, $name ) ) {
					$found[] = sprintf( '%s:%d names %s', $file, $index + 1, $name );
				}
			}
			if ( 1 === preg_match( self::PREFIXED_POSTS, $line ) ) {
				$found[] = sprintf( '%s:%d joins the prefix to a posts table', $file, $index + 1 );
			}
		}
		return $found;
	}
}
