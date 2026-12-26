<?php
/**
 * Plugin Name:       Performant Serial Numbers
 * Description:       Record the serial number of every unit you ship against its WooCommerce order line, then find any serial in seconds. Nothing leaves your site.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.2
 * WC tested up to:     11.3
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-serial-numbers
 *
 * @package Performant\SerialNumbers
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFSERIAL_VERSION', '0.1.0' );
define( 'PERFSERIAL_FILE', __FILE__ );
define( 'PERFSERIAL_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\SerialNumbers\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\SerialNumbers\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\SerialNumbers\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( 'Performant\\SerialNumbers\\Lifecycle', 'activate' ) );

add_action( 'plugins_loaded', array( Performant\SerialNumbers\Plugin::class, 'boot' ) );
