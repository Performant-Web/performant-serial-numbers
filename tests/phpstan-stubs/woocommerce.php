<?php
/**
 * PHPStan stubs: only the WooCommerce classes and functions this plugin calls.
 * Signatures follow WooCommerce's source; there are no bodies.
 *
 * @package Performant\SerialNumbers
 */

// phpcs:disable

abstract class WC_Data {
	/** @return int */
	public function get_id() {}
}

abstract class WC_Order_Item extends WC_Data {
	/** @param string $context */
	public function get_name( $context = 'view' ) {}
}

class WC_Order_Item_Product extends WC_Order_Item {
	/** @param string $context */
	public function get_product_id( $context = 'view' ) {}

	/** @param string $context */
	public function get_variation_id( $context = 'view' ) {}

	/** @param string $context */
	public function get_quantity( $context = 'view' ) {}

	/** @return WC_Product|false */
	public function get_product() {}
}

class WC_Product extends WC_Data {
	/** @param string $context */
	public function get_name( $context = 'view' ) {}

	/** @param string $context */
	public function get_sku( $context = 'view' ) {}

	/** @return bool */
	public function is_virtual() {}
}

abstract class WC_Abstract_Order extends WC_Data {
	/** @return string */
	public function get_status() {}

	/** @return string */
	public function get_type() {}

	/**
	 * @param string $context View or edit.
	 * @return WC_DateTime|null
	 */
	public function get_date_created( $context = 'view' ) {}

	/**
	 * @param string|string[] $types Item types.
	 * @return WC_Order_Item[]
	 */
	public function get_items( $types = 'line_item' ) {}

	/**
	 * @param int $item_id Item id.
	 * @return float|int
	 */
	public function get_qty_refunded_for_item( $item_id, $item_type = 'line_item' ) {}
}

class WC_DateTime extends DateTime {}

class WC_Order extends WC_Abstract_Order {

	/**
	 * @return string
	 */
	public function get_order_number() {}

	/**
	 * @return string
	 */
	public function get_edit_order_url() {}

	/**
	 * @param string $context View or edit.
	 * @return string
	 */
	public function get_billing_email( $context = 'view' ) {}
}

/**
 * @param int $item_id Order item id.
 * @return int|null
 */
function wc_get_order_id_by_order_item_id( $item_id ) {}

/**
 * @param mixed $the_order Order id or object.
 * @return WC_Order|WC_Abstract_Order|false
 */
function wc_get_order( $the_order = false ) {}

/**
 * @param string $page Page name.
 * @return string
 */
function wc_get_page_screen_id( $page ) {}

/**
 * @param int $the_product Product id.
 * @return WC_Product|false|null
 */
function wc_get_product( $the_product = false ) {}

/**
 * @param mixed $date A WC_DateTime or null.
 * @return string|null
 */
function wc_format_datetime( $date, $format = '' ) {}

/**
 * @param array<string,mixed> $args Query arguments.
 * @return array<int,mixed>|object
 */
function wc_get_orders( $args ) {}

/**
 * @return array<string,string>
 */
function wc_get_order_statuses() {}
