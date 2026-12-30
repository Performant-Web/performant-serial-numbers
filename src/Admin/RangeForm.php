<?php
/**
 * The Range mode of the search screen: form, messages and results (SPEC F11, §9 #11).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Admin;

use Performant\SerialNumbers\Serial\Repository;

/**
 * Read-only. The screen checks the capability and the table before it calls this.
 */
final class RangeForm {

	/**
	 * Constructor.
	 *
	 * @param Repository $repo The serials table.
	 */
	public function __construct( private Repository $repo ) {}

	/**
	 * The two links above the form.
	 *
	 * @param bool $range Whether Range mode is current.
	 */
	public static function render_switch( bool $range ): void {
		$base = admin_url( 'admin.php?page=' . SearchScreen::SLUG );
		echo '<p class="perfserial-modes">';
		echo '<a href="' . esc_url( $base ) . '"' . ( $range ? '' : ' aria-current="page"' ) . '>' . esc_html__( 'Search', 'performant-serial-numbers' ) . '</a> | ';
		echo '<a href="' . esc_url( add_query_arg( 'mode', 'range', $base ) ) . '"' . ( $range ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Range', 'performant-serial-numbers' ) . '</a></p>';
	}

	/**
	 * Print the form, then the messages or the results.
	 *
	 * @param string $status Status filter.
	 * @param int    $paged  Page.
	 */
	public function render( string $status, int $paged ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only; values are keyed or escaped; capability is checked by the menu.
		$product = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0;
		$from    = isset( $_GET['from'] ) ? trim( wp_unslash( (string) $_GET['from'] ) ) : '';
		$to      = isset( $_GET['to'] ) ? trim( wp_unslash( (string) $_GET['to'] ) ) : '';
		$sent    = isset( $_GET['product'] ) || isset( $_GET['from'] ) || isset( $_GET['to'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		wp_enqueue_script( 'wc-enhanced-select' );
		$this->form( $product, $from, $to, $status );
		echo '<p>' . esc_html__( 'The range is alphabetical by serial key: A9 comes after A100.', 'performant-serial-numbers' ) . '</p>';
		if ( ! $sent ) {
			return;
		}
		$result = $this->repo->range( $product, $from, $to, $status, $paged );
		if ( 'missing' === $result['error'] ) {
			echo '<p>' . esc_html__( 'Choose a product and enter both ends of the range.', 'performant-serial-numbers' ) . '</p>';
		} elseif ( 'reversed' === $result['error'] ) {
			echo '<p>' . esc_html__( 'From comes after To. Swap them and search again.', 'performant-serial-numbers' ) . '</p>';
		} elseif ( ! $result['rows'] ) {
			/* translators: 1: lower serial key, 2: upper serial key */
			echo '<p>' . esc_html( sprintf( __( 'No serial in this range. (%1$s to %2$s)', 'performant-serial-numbers' ), $result['from_key'], $result['to_key'] ) ) . '</p>';
		} else {
			echo '<p><a class="button" href="' . esc_url( CsvExport::range_url( $product, $from, $to, $status ) ) . '">' . esc_html__( 'Download CSV', 'performant-serial-numbers' ) . '</a></p>';
			$table = new ResultsTable( $result['rows'], $result['total'] );
			$table->prepare_items();
			$table->display();
		}
	}

	/**
	 * The GET form.
	 *
	 * @param int    $product Chosen product id.
	 * @param string $from    From.
	 * @param string $to      To.
	 * @param string $status  Status filter.
	 */
	private function form( int $product, string $from, string $to, string $status ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( SearchScreen::SLUG ) . '"><input type="hidden" name="mode" value="range">';
		echo '<label for="perfserial-product" class="screen-reader-text">' . esc_html__( 'Product', 'performant-serial-numbers' ) . '</label>';
		echo '<select id="perfserial-product" class="wc-product-search" name="product" style="width:300px" data-action="woocommerce_json_search_products_and_variations" data-placeholder="' . esc_attr__( 'Search for a product…', 'performant-serial-numbers' ) . '">';
		if ( $product > 0 ) {
			$found = wc_get_product( $product );
			/* translators: %d: product id */
			$name = $found ? $found->get_name() . ' (#' . $product . ')' : sprintf( __( 'deleted product #%d', 'performant-serial-numbers' ), $product );
			echo '<option value="' . esc_attr( (string) $product ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $name ) ) . '</option>';
		}
		echo '</select> ';
		echo '<label for="perfserial-from">' . esc_html__( 'From', 'performant-serial-numbers' ) . '</label> <input type="text" id="perfserial-from" name="from" value="' . esc_attr( $from ) . '"> ';
		echo '<label for="perfserial-to">' . esc_html__( 'To', 'performant-serial-numbers' ) . '</label> <input type="text" id="perfserial-to" name="to" value="' . esc_attr( $to ) . '"> ';
		echo '<label for="perfserial-status" class="screen-reader-text">' . esc_html__( 'Status', 'performant-serial-numbers' ) . '</label><select id="perfserial-status" name="status">';
		$options = array(
			''         => __( 'All statuses', 'performant-serial-numbers' ),
			'shipped'  => __( 'Shipped', 'performant-serial-numbers' ),
			'returned' => __( 'Returned', 'performant-serial-numbers' ),
		);
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <button type="submit" class="button button-primary">' . esc_html__( 'Find range', 'performant-serial-numbers' ) . '</button></form>';
	}
}
