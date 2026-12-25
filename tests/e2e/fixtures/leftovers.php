<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\SerialNumbers
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfserial_like  = '%' . $wpdb->esc_like( 'perfserial' ) . '%';
$perfserial_found = array();
$perfserial_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfserial_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfserial_found[] = $where . ':' . $name;
	}
};

$perfserial_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfserial_sites as $perfserial_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfserial_site );
	}
	$perfserial_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfserial_like ) );
	$perfserial_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfserial_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfserial_hooks ) {
		foreach ( array_keys( (array) $perfserial_hooks ) as $perfserial_hook ) {
			if ( false !== strpos( (string) $perfserial_hook, 'perfserial' ) ) {
				$perfserial_found[] = 'cron:' . $perfserial_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfserial_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfserial' ) . '%' ) );
	$perfserial_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfserial_groups ) ) ) ) {
		$perfserial_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfserial_groups} WHERE slug LIKE %s", $perfserial_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfserial_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfserial_like ) );
}
$perfserial_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfserial_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfserial*' ) as $perfserial_path ) {
	$perfserial_found[] = 'uploads:' . basename( (string) $perfserial_path );
}

$perfserial_found = array_values( array_unique( $perfserial_found ) );
sort( $perfserial_found );
echo wp_json_encode( $perfserial_found );
