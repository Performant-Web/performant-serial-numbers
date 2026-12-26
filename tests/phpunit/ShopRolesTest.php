<?php
/**
 * The shop_manager role setup the permission tests rely on matches WooCommerce's own.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use WP_UnitTestCase;

/**
 * ShopRoles grants shop_manager every WooCommerce capability by hand. This proves WooCommerce's
 * own role setup gives the same order capabilities, so the permission tests are not checking a gap.
 */
class ShopRolesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Install' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
	}

	public function tear_down() {
		// Put WooCommerce's roles back as the rest of the suite expects them.
		\WC_Install::create_roles();
		// Role objects cached before the rebuild are stale; reload what was saved.
		wp_roles()->for_site();
		parent::tear_down();
	}

	public function test_woocommerce_role_setup_grants_order_capabilities(): void {
		\WC_Install::remove_roles();
		\WC_Install::create_roles();
		// Role objects cached before the rebuild are stale; reload what WooCommerce saved.
		wp_roles()->for_site();

		$manager = get_role( 'shop_manager' );
		$this->assertNotNull( $manager, 'WooCommerce did not create shop_manager.' );
		$this->assertTrue( $manager->has_cap( 'edit_shop_orders' ), 'shop_manager lacks edit_shop_orders.' );
		$this->assertTrue( $manager->has_cap( 'edit_shop_order' ), 'shop_manager lacks edit_shop_order.' );

		foreach ( array( 'editor', 'customer' ) as $role_name ) {
			$role = get_role( $role_name );
			$this->assertNotNull( $role, "WooCommerce did not leave $role_name in place." );
			$this->assertFalse( $role->has_cap( 'edit_shop_orders' ), "$role_name must not edit orders." );
			$this->assertFalse( $role->has_cap( 'edit_shop_order' ), "$role_name must not edit orders." );
		}
	}
}
