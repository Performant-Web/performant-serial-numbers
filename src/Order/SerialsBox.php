<?php
/**
 * The "Serial numbers" box on the order edit screen (SPEC §9 #5, F1, F4).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Order;

use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use WC_Abstract_Order;
use WP_Post;

/**
 * Server-rendered counts and states only. Reads one option and one grouped count, never a serial row, and
 * writes nothing (SPEC §10, §6.6). The entry panel is a separate component.
 */
final class SerialsBox {

	/**
	 * Hook the box up.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( new self( new LineResolver(), new Repository() ), 'add' ) );
	}

	/**
	 * Constructor.
	 *
	 * @param LineResolver $lines Tracked lines.
	 * @param Repository   $repo  The serials table.
	 */
	public function __construct( private LineResolver $lines, private Repository $repo ) {}

	/**
	 * Add the box to the order screen (HPOS or legacy).
	 */
	public function add(): void {
		add_meta_box(
			'perfserial-serials',
			__( 'Serial numbers', 'performant-serial-numbers' ),
			array( $this, 'render' ),
			wc_get_page_screen_id( 'shop-order' ),
			'normal',
			'default'
		);
	}

	/**
	 * Print the box.
	 *
	 * @param WP_Post|WC_Abstract_Order $post_or_order A post (legacy screen) or an order (HPOS).
	 */
	public function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Abstract_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order instanceof WC_Abstract_Order || $this->is_unsaved( $post_or_order, $order ) ) {
			echo '<p>' . esc_html__( 'Save the order first to enter serial numbers.', 'performant-serial-numbers' ) . '</p>';
			return;
		}

		Lifecycle::maybe_upgrade();
		$all    = $this->repo->order_counts( (int) $order->get_id() );
		$counts = $all['shipped'];
		$rows   = array();
		foreach ( $this->lines->lines( $order ) as $line ) {
			$entered = $counts[ $line['item_id'] ] ?? 0;
			if ( $line['accepts_new'] || $entered > 0 ) {
				$rows[] = array( $line, $entered );
			}
		}

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No lines on this order need serial numbers.', 'performant-serial-numbers' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'performant-serial-numbers' ) . '</th><th>' . esc_html__( 'SKU', 'performant-serial-numbers' ) . '</th><th>' . esc_html__( 'Serial numbers', 'performant-serial-numbers' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$this->render_row( $row[0], $row[1] );
		}
		echo '</tbody></table>';
		if ( $all['returned'] > 0 && ! in_array( $order->get_status(), array( 'cancelled', 'refunded' ), true ) ) {
			echo '<p>' . esc_html__( 'Some serials on this order are marked returned. Mark shipped any unit that went out again.', 'performant-serial-numbers' ) . '</p>';
		}
	}

	/**
	 * Whether the order has not been saved yet (HPOS "new", legacy auto-draft).
	 *
	 * @param WP_Post|WC_Abstract_Order $given The object the screen passed.
	 * @param WC_Abstract_Order         $order The resolved order.
	 */
	private function is_unsaved( $given, WC_Abstract_Order $order ): bool {
		if ( 'auto-draft' === $order->get_status() ) {
			return true;
		}
		return $given instanceof WP_Post && 'auto-draft' === $given->post_status;
	}

	/**
	 * One line's row.
	 *
	 * @param array{ item_id:int, product_id:int, name:string, sku:string, expected:int, accepts_new:bool } $line    The line.
	 * @param int                                                                                           $entered Serials entered.
	 */
	private function render_row( array $line, int $entered ): void {
		$expected = $line['expected'];
		/* translators: 1: serials entered, 2: serials expected */
		$text = sprintf( __( '%1$d of %2$d entered', 'performant-serial-numbers' ), $entered, $expected );
		if ( $entered > $expected ) {
			/* translators: 1: serials entered, 2: serials expected, 3: units refunded */
			$text = sprintf( __( '%1$d of %2$d entered: %3$d unit(s) refunded, mark which serial came back', 'performant-serial-numbers' ), $entered, $expected, $entered - $expected );
		}

		echo '<tr><td>' . esc_html( $line['name'] ) . '</td><td>' . esc_html( $line['sku'] ) . '</td><td><span class="perfserial-count" data-item-id="' . esc_attr( (string) $line['item_id'] ) . '">' . esc_html( $text ) . '</span>';
		if ( ! $line['accepts_new'] ) {
			echo '<br><em>' . esc_html__( 'Product deleted: no new serials', 'performant-serial-numbers' ) . '</em>';
		}
		echo '</td><td>';
		if ( $line['accepts_new'] ) {
			echo '<button type="button" class="button perfserial-enter" data-item-id="' . esc_attr( (string) $line['item_id'] ) . '">' . esc_html__( 'Enter serials', 'performant-serial-numbers' ) . '</button>';
		}
		echo '</td></tr>';
	}
}
