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

		Compat\WooCommerce::register();

		// Multisite: a new site gets its table, a deleted one loses it (SPEC §11).
		add_action( 'wp_initialize_site', array( Lifecycle::class, 'initialize_site' ), 20 );
		add_action( 'wp_uninitialize_site', array( Lifecycle::class, 'uninitialize_site' ) );

		// Other plugins look serials up through this filter; it stays on without WooCommerce (SPEC F8).
		Lookup\Filter::register();

		self::register_components();

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfserial_loaded' );
	}

	/**
	 * Hook the components that need WooCommerce's order functions (SPEC §9). Without WooCommerce only
	 * the red status shows (§14). Public so a test can run it for either case.
	 *
	 * @param bool|null $woocommerce Whether WooCommerce is active; null detects it.
	 */
	public static function register_components( ?bool $woocommerce = null ): void {
		if ( ! ( $woocommerce ?? Compat\WooCommerce::is_active() ) ) {
			Status\Header::register_without_woocommerce();
		} else {
			Status\Header::register();
			Rest\SerialsController::register();
			Order\SerialsBox::register();
			Order\EntryPanel::register();
			Order\ReturnsWatcher::register();
			Order\DeletionWatcher::register();
			Admin\SearchScreen::register();
			Status\SiteHealth::register();
			Privacy\Exporter::register();
			Privacy\Eraser::register();
		}
	}
}
