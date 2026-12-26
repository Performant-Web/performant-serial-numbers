<?php
/**
 * Plugin entry point.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		// Multisite: a new site gets its table, a deleted one loses it (SPEC §11).
		add_action( 'wp_initialize_site', array( Lifecycle::class, 'initialize_site' ), 20 );
		add_action( 'wp_uninitialize_site', array( Lifecycle::class, 'uninitialize_site' ) );

		// Other plugins look serials up through this filter; it stays on without WooCommerce (SPEC F8).
		Lookup\Filter::register();

		// The routes need WooCommerce's order functions (SPEC §9).
		if ( class_exists( 'WooCommerce' ) ) {
			Rest\SerialsController::register();
			Order\SerialsBox::register();
			Order\EntryPanel::register();
			Order\ReturnsWatcher::register();
			Order\DeletionWatcher::register();
			Admin\SearchScreen::register();
			Privacy\Exporter::register();
			Privacy\Eraser::register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfserial_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFSERIAL_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFSERIAL_FILE, true );
		}
	}
}
