<?php
/**
 * The search results table (SPEC §9 #11, F5).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Admin;

use Performant\SerialNumbers\Serial\Repository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * One page of rows from Repository::search(), 25 per page. Plain text only; every value is escaped.
 */
final class ResultsTable extends \WP_List_Table {

	/**
	 * Constructor.
	 *
	 * @param array<int,array<string,mixed>> $rows  The page's rows.
	 * @param int                            $total All matching rows.
	 */
	public function __construct( private array $rows, private int $total ) {
		parent::__construct(
			array(
				'singular' => 'serial',
				'plural'   => 'serials',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Load the rows and the pagination.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $this->rows;
		$this->set_pagination_args(
			array(
				'total_items' => $this->total,
				'per_page'    => Repository::PER_PAGE,
			)
		);
	}

	/**
	 * Columns (F5 criterion 2).
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'serial'      => __( 'Serial', 'performant-serial-numbers' ),
			'product'     => __( 'Product', 'performant-serial-numbers' ),
			'order'       => __( 'Order', 'performant-serial-numbers' ),
			'order_date'  => __( 'Order date', 'performant-serial-numbers' ),
			'status'      => __( 'Status', 'performant-serial-numbers' ),
			'status_date' => __( 'Status date', 'performant-serial-numbers' ),
		);
	}

	/**
	 * Serial, as typed.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_serial( $item ): string {
		return esc_html( (string) $item['serial'] );
	}

	/**
	 * Product name, or a note when it was deleted.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_product( $item ): string {
		$id      = (int) $item['product_id'];
		$product = wc_get_product( $id );
		if ( ! $product ) {
			/* translators: %d: product id */
			return esc_html( sprintf( __( 'deleted product #%d', 'performant-serial-numbers' ), $id ) );
		}
		return esc_html( $product->get_name() );
	}

	/**
	 * Order number linked to its edit screen, or "not linked".
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_order( $item ): string {
		$order = $this->order( $item );
		if ( ! $order ) {
			return esc_html__( 'not linked', 'performant-serial-numbers' );
		}
		return '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>';
	}

	/**
	 * Order date, empty when not linked.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_order_date( $item ): string {
		$order = $this->order( $item );
		return $order ? esc_html( (string) wc_format_datetime( $order->get_date_created() ) ) : '';
	}

	/**
	 * Shipped or Returned.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_status( $item ): string {
		return 'returned' === $item['status'] ? esc_html__( 'Returned', 'performant-serial-numbers' ) : esc_html__( 'Shipped', 'performant-serial-numbers' );
	}

	/**
	 * The status date in the site's time zone and formats.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_status_date( $item ): string {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		return esc_html( get_date_from_gmt( (string) $item['status_gmt'], $format ) );
	}

	/**
	 * The linked order, if any.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	private function order( array $item ): ?\WC_Order {
		if ( empty( $item['order_id'] ) ) {
			return null;
		}
		$order = wc_get_order( (int) $item['order_id'] );
		return $order instanceof \WC_Order ? $order : null;
	}
}
