<?php
/**
 * Uninstall: removes the table, options and transients on every site, unless "keep data" is on (SPEC §14).
 * The list of what is removed lives in Lifecycle's registry.
 *
 * @package Performant\SerialNumbers
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// Below the minimums the plugin never ran, so it stored nothing, and its classes would not parse.
if ( ! Performant\SerialNumbers\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\SerialNumbers\Autoloader::register( __DIR__ . '/src' );

Performant\SerialNumbers\Lifecycle::uninstall();
