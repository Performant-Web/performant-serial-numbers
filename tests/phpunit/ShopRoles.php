<?php
/**
 * Test helper: WooCommerce's capabilities on the shop_manager role.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

/**
 * The test database may not carry WooCommerce's role setup, so grant the capabilities directly.
 */
final class ShopRoles {

	/**
	 * Give shop_manager every WooCommerce capability.
	 */
	public static function grant(): void {
		$role = get_role( 'shop_manager' );
		if ( null === $role ) {
			return;
		}
		foreach ( \WC_Install::get_core_capabilities() as $group ) {
			foreach ( $group as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}
}
