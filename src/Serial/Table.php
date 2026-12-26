<?php
/**
 * The serials table.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Serial;

use Performant\SerialNumbers\Lifecycle;

/**
 * Schema, creation, verification and repair of `{prefix}perfserial_serials` (SPEC §9, STANDARDS §5.1).
 * Works on the current site's prefix; Lifecycle switches sites on multisite.
 */
final class Table {

	public const BASE_NAME = 'perfserial_serials';

	/**
	 * The table's full name on the current site.
	 */
	public static function name(): string {
		global $wpdb;
		return $wpdb->prefix . self::BASE_NAME;
	}

	/**
	 * Create or update the table with dbDelta. Never fatals: the result is read back with exists().
	 *
	 * @return bool Whether the table exists afterwards.
	 */
	public static function create(): bool {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( self::schema() );
		return self::exists();
	}

	/**
	 * The CREATE TABLE statement, in the layout dbDelta parses (two spaces after PRIMARY KEY).
	 */
	public static function schema(): string {
		global $wpdb;
		$name    = self::name();
		$collate = $wpdb->get_charset_collate();
		return "CREATE TABLE {$name} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
serial varchar(80) NOT NULL,
serial_key varchar(80) NOT NULL,
active_key varchar(80) NULL,
product_id bigint(20) unsigned NOT NULL,
order_id bigint(20) unsigned NULL,
order_item_id bigint(20) unsigned NULL,
status varchar(20) NOT NULL,
created_gmt datetime NOT NULL,
status_gmt datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY product_active (product_id,active_key),
KEY key_product (serial_key,product_id),
KEY order_item (order_id,order_item_id),
KEY status_key (status,serial_key)
) {$collate};";
	}

	/**
	 * Whether the table exists on the current site.
	 */
	public static function exists(): bool {
		global $wpdb;
		$name = self::name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema check; the answer changes with DDL, so no cache.
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
	}

	/**
	 * Whether the table exists and its stored version is the current one.
	 */
	public static function is_current(): bool {
		return self::exists() && Lifecycle::DB_VERSION === (int) get_option( Lifecycle::VERSION_OPTION, 0 );
	}

	/**
	 * Create the table again if it is missing, and record the version once it exists (for Status\Header's Repair).
	 *
	 * @return bool Whether the table is current afterwards.
	 */
	public static function repair(): bool {
		if ( self::create() ) {
			update_option( Lifecycle::VERSION_OPTION, Lifecycle::DB_VERSION, false );
		}
		return self::is_current();
	}
}
