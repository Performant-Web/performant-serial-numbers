<?php
/**
 * Test helper: real CREATE and DROP TABLE for the schema tests.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Lifecycle;
use WP_UnitTestCase;

/**
 * The WordPress test case turns CREATE and DROP TABLE into temporary tables, which SHOW TABLES can't see,
 * so the schema tests switch that off. DDL commits implicitly, so clean_site() removes what a test made
 * and commits, leaving nothing for the next test.
 */
final class RealTables {

	/**
	 * Let this test create and drop real tables.
	 *
	 * @param WP_UnitTestCase $test The running test.
	 */
	public static function on( WP_UnitTestCase $test ): void {
		remove_filter( 'query', array( $test, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $test, '_drop_temporary_tables' ) );
	}

	/**
	 * Remove our table, options and transient from the current site, and commit.
	 */
	public static function clean_site(): void {
		global $wpdb;
		delete_option( Lifecycle::KEEP_DATA_OPTION );
		Lifecycle::uninstall_site();
		delete_option( 'perfserial_other_x' );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test cleanup after implicit commits.
	}
}
