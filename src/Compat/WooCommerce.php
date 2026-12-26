<?php
/**
 * WooCommerce detection and compatibility declarations.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Compat;

/**
 * Everything the plugin needs to know about, or tell, WooCommerce itself (SPEC §9 component 16).
 */
final class WooCommerce {

	/**
	 * Whether WooCommerce is loaded.
	 */
	public static function is_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Hook the declarations; the action fires only when WooCommerce is active, at its init.
	 */
	public static function register(): void {
		add_action( 'before_woocommerce_init', array( self::class, 'declare_compatibility' ) );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFSERIAL_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFSERIAL_FILE, true );
		}
	}
}
