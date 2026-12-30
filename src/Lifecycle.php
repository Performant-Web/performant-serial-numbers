<?php
/**
 * Install, upgrade and uninstall (CORE C12).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers;

use Performant\SerialNumbers\Serial\Key;
use Performant\SerialNumbers\Serial\Table;

/**
 * Schema version, versioned idempotent migrations, activation on every site, and uninstall through the
 * registry below: the one list of everything the plugin stores (SPEC §9 table, §11, §14).
 */
final class Lifecycle {

	public const DB_VERSION       = 2;
	public const VERSION_OPTION   = 'perfserial_db_version';
	public const KEEP_DATA_OPTION = 'perfserial_keep_data';

	/** Tables, without the site prefix. */
	public const TABLES = array( Table::BASE_NAME );

	/** Options, on each site. */
	public const OPTIONS = array( self::VERSION_OPTION, self::KEEP_DATA_OPTION );

	/** Transients, on each site. */
	public const TRANSIENTS = array( 'perfserial_short_lines' );

	private const SITES_PER_PAGE = 100;

	private const REKEY_BATCH = 500;

	/**
	 * Run each migration above the stored version, in order, on the current site. Called on activation,
	 * on a new site, and only by the screens that use the table, so other requests add no query.
	 * A step that fails stops the run and leaves the version where it was, so the next call retries.
	 */
	public static function maybe_upgrade(): void {
		$stored = (int) get_option( self::VERSION_OPTION, 0 );
		foreach ( self::migrations() as $version => $step ) {
			if ( $version <= $stored ) {
				continue;
			}
			if ( ! $step() ) {
				return;
			}
			update_option( self::VERSION_OPTION, $version, false );
		}
	}

	/**
	 * The migrations, by the version each one brings the schema to.
	 *
	 * @return array<int, callable(): bool>
	 */
	private static function migrations(): array {
		return array(
			1 => array( Table::class, 'create' ),
			2 => array( self::class, 'rekey_minus_sign' ),
		);
	}

	/**
	 * Version 2: the key rule strips the minus sign U+2212 (SPEC §8), so recompute the keys of the rows
	 * whose serial holds one, 500 at a time in id order. Other rows keep their key.
	 *
	 * @return bool Whether every batch was read and written.
	 */
	private static function rekey_minus_sign(): bool {
		global $wpdb;
		$table = esc_sql( Table::name() );
		$like  = '%' . $wpdb->esc_like( "\u{2212}" ) . '%';
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table, once per upgrade.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, serial, serial_key, active_key, product_id, status FROM {$table} WHERE serial LIKE %s AND id > %d ORDER BY id ASC LIMIT %d", $like, $after, self::REKEY_BATCH ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) {
				return false;
			}
			$rows = (array) $rows;
			foreach ( $rows as $row ) {
				if ( ! self::rekey_row( $row ) ) {
					return false;
				}
				$after = (int) $row['id'];
			}
			$full = count( $rows ) === self::REKEY_BATCH;
		} while ( $full );
		return true;
	}

	/**
	 * Give one row the key of today's rule. A shipped row whose new key is already shipped for its product
	 * keeps its old active key, so the unique index holds and no row is deleted or changes status.
	 *
	 * @param array<string, string|null> $row The row.
	 * @return bool Whether the row is current afterwards.
	 */
	private static function rekey_row( array $row ): bool {
		global $wpdb;
		$key    = Key::of( (string) $row['serial'] );
		$active = $row['active_key'];
		if ( 'shipped' === $row['status'] && $key !== $active && ! self::is_shipped_elsewhere( $key, (int) $row['product_id'], (int) $row['id'] ) ) {
			$active = $key;
		}
		if ( $key === $row['serial_key'] && $active === $row['active_key'] ) {
			return true;
		}
		$data = array(
			'serial_key' => $key,
			'active_key' => $active,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, once per upgrade.
		return false !== $wpdb->update( Table::name(), $data, array( 'id' => (int) $row['id'] ), '%s', '%d' );
	}

	/**
	 * Whether another row of the product holds the key as its active key.
	 *
	 * @param string $key        The serial key.
	 * @param int    $product_id The product.
	 * @param int    $id         The row being rekeyed.
	 */
	private static function is_shipped_elsewhere( string $key, int $product_id, int $id ): bool {
		global $wpdb;
		$table = esc_sql( Table::name() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table, once per upgrade.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE product_id = %d AND active_key = %s AND id <> %d LIMIT 1", $product_id, $key, $id ) );
	}

	/**
	 * Activation hook: this site, or every site when network-activated.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			self::for_each_site( array( self::class, 'maybe_upgrade' ) );
			return;
		}
		self::maybe_upgrade();
	}

	/**
	 * A new site on a network where the plugin is network-active gets its table (`wp_initialize_site`).
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function initialize_site( $site ): void {
		if ( ! self::is_network_active() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::maybe_upgrade();
		restore_current_blog();
	}

	/**
	 * A deleted site loses its table, whatever "keep data" says: the site itself is gone (`wp_uninitialize_site`).
	 *
	 * @param \WP_Site $site The site being deleted.
	 */
	public static function uninitialize_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::drop_tables();
		restore_current_blog();
	}

	/**
	 * Uninstall: remove everything in the registry on every site, except on a site where "keep data" is on.
	 */
	public static function uninstall(): void {
		if ( is_multisite() ) {
			self::for_each_site( array( self::class, 'uninstall_site' ) );
			return;
		}
		self::uninstall_site();
	}

	/**
	 * Uninstall on the current site.
	 */
	public static function uninstall_site(): void {
		if ( get_option( self::KEEP_DATA_OPTION ) ) {
			return;
		}
		self::drop_tables();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		foreach ( self::TRANSIENTS as $transient ) {
			delete_transient( $transient );
		}
	}

	/**
	 * Drop every table in the registry on the current site.
	 */
	private static function drop_tables(): void {
		global $wpdb;
		foreach ( self::TABLES as $table ) {
			$name = $wpdb->prefix . $table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Our own tables, from the registry.
			$wpdb->query( "DROP TABLE IF EXISTS {$name}" );
		}
	}

	/**
	 * Run a callback on every site, 100 sites at a time, ordered by id.
	 *
	 * @param callable(): void $callback Runs while switched to each site.
	 */
	private static function for_each_site( callable $callback ): void {
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => self::SITES_PER_PAGE,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				$callback();
				restore_current_blog();
			}
			$offset += self::SITES_PER_PAGE;
			$full    = count( $ids ) === self::SITES_PER_PAGE;
		} while ( $full );
	}

	/**
	 * Whether the plugin is network-active (read from the network option; plugin.php may not be loaded).
	 */
	private static function is_network_active(): bool {
		if ( ! defined( 'PERFSERIAL_FILE' ) ) {
			return false;
		}
		$active = (array) get_site_option( 'active_sitewide_plugins', array() );
		return isset( $active[ plugin_basename( PERFSERIAL_FILE ) ] );
	}
}
