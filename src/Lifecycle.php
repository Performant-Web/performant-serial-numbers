<?php
/**
 * Install, upgrade and uninstall (CORE C12).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers;

use Performant\SerialNumbers\Serial\Table;

/**
 * Schema version, versioned idempotent migrations, activation on every site, and uninstall through the
 * registry below: the one list of everything the plugin stores (SPEC §9 table, §11, §14).
 */
final class Lifecycle {

	public const DB_VERSION       = 1;
	public const VERSION_OPTION   = 'perfserial_db_version';
	public const KEEP_DATA_OPTION = 'perfserial_keep_data';

	/** Tables, without the site prefix. */
	public const TABLES = array( Table::BASE_NAME );

	/** Options, on each site. */
	public const OPTIONS = array( self::VERSION_OPTION, self::KEEP_DATA_OPTION );

	/** Transients, on each site. */
	public const TRANSIENTS = array( 'perfserial_short_lines' );

	private const SITES_PER_PAGE = 100;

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
		);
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
