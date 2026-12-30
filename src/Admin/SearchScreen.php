<?php
/**
 * WooCommerce → Serial Numbers: search, filter, empty states and the keep-data switch (SPEC §9 #11, F5, §14).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use Performant\SerialNumbers\Status\Diagnostics;
use Performant\SerialNumbers\Status\Header;

/**
 * Read-only search (GET, capability checked) and one POST that stores the keep-data option.
 */
final class SearchScreen {

	public const SLUG   = 'perfserial';
	public const ACTION = 'perfserial_keep_data';

	/**
	 * Hook the screen up.
	 */
	public static function register(): void {
		$screen = new self( new Repository() );
		add_action( 'admin_menu', array( $screen, 'add_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( $screen, 'handle_keep_data' ) );
		CsvExport::register();
	}

	/**
	 * Constructor.
	 *
	 * @param Repository $repo The serials table.
	 */
	public function __construct( private Repository $repo ) {}

	/**
	 * Add the submenu item under WooCommerce.
	 */
	public function add_menu(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Serial Numbers', 'performant-serial-numbers' ),
			__( 'Serial Numbers', 'performant-serial-numbers' ),
			'edit_shop_orders',
			self::SLUG,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( Lifecycle::class, 'maybe_upgrade' ) );
		}
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The term is only keyed and escaped; read-only search; capability is checked by the menu.
		$term   = isset( $_GET['s'] ) ? trim( wp_unslash( (string) $_GET['s'] ) ) : '';
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$saved  = isset( $_GET['perfserial_saved'] );
		$range  = isset( $_GET['mode'] ) && 'range' === $_GET['mode'];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ImportScreen::requested() ) {
			( new ImportScreen( $this->repo ) )->render();
			return;
		}

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Serial Numbers', 'performant-serial-numbers' ) . '</h1>';
		if ( current_user_can( 'edit_shop_orders' ) ) {
			echo ' <a class="page-title-action" href="' . esc_url( ImportScreen::url() ) . '">' . esc_html__( 'Import a supplier\'s file', 'performant-serial-numbers' ) . '</a>';
		}
		echo '<hr class="wp-header-end">';
		if ( $saved ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Saved.', 'performant-serial-numbers' ) . '</p></div>';
		}

		( new Header( $this->repo ) )->render();
		$this->render_diagnostics();

		if ( ! Table::is_current() ) {
			// The red header says why; the form would only query a missing table.
			$this->render_keep_data();
			echo '</div>';
			return;
		}
		if ( ! $this->repo->has_rows() ) {
			$this->render_empty();
		} else {
			RangeForm::render_switch( $range );
			if ( $range ) {
				( new RangeForm( $this->repo ) )->render( $status, $paged );
			} else {
				$this->render_form( $term, $status );
				$this->render_results( $term, $status, $paged );
			}
		}
		$this->render_keep_data();
		echo '</div>';
	}

	/**
	 * Store the keep-data option (admin-post).
	 */
	public function handle_keep_data(): void {
		$this->save_keep_data();
		wp_safe_redirect( add_query_arg( 'perfserial_saved', '1', admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Check the capability and nonce, then store the option. wp_die() on failure.
	 */
	public function save_keep_data(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-serial-numbers' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked just above.
		$keep = ! empty( $_POST['keep_data'] );
		update_option( Lifecycle::KEEP_DATA_OPTION, $keep ? '1' : '0', false );
	}

	/**
	 * The "no rows yet" state: no form (F5 criterion 4).
	 */
	private function render_empty(): void {
		$url = OrderUtil::custom_orders_table_usage_is_enabled() ? admin_url( 'admin.php?page=wc-orders' ) : admin_url( 'edit.php?post_type=shop_order' );
		echo '<p>' . esc_html__( 'No serial numbers yet. Open an order and use the Serial numbers box.', 'performant-serial-numbers' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Go to orders', 'performant-serial-numbers' ) . '</a></p>';
	}

	/**
	 * The search form.
	 *
	 * @param string $term   Current term.
	 * @param string $status Current status filter.
	 */
	private function render_form( string $term, string $status ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<label for="perfserial-s" class="screen-reader-text">' . esc_html__( 'Serial number', 'performant-serial-numbers' ) . '</label>';
		echo '<input type="search" id="perfserial-s" name="s" value="' . esc_attr( $term ) . '" autofocus> ';
		echo '<label for="perfserial-status" class="screen-reader-text">' . esc_html__( 'Status', 'performant-serial-numbers' ) . '</label><select id="perfserial-status" name="status">';
		$options = array(
			''         => __( 'All statuses', 'performant-serial-numbers' ),
			'shipped'  => __( 'Shipped', 'performant-serial-numbers' ),
			'returned' => __( 'Returned', 'performant-serial-numbers' ),
		);
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <button type="submit" class="button button-primary">' . esc_html__( 'Search', 'performant-serial-numbers' ) . '</button></form>';
	}

	/**
	 * The hint, the notes and the table.
	 *
	 * @param string $term   Current term.
	 * @param string $status Current status filter.
	 * @param int    $paged  Page.
	 */
	private function render_results( string $term, string $status, int $paged ): void {
		if ( '' === $term ) {
			echo '<p>' . esc_html__( 'Type a serial number, or its first 3 characters.', 'performant-serial-numbers' ) . '</p>';
			return;
		}
		$result = $this->repo->search( $term, $status, $paged );
		if ( ! $result['prefix'] ) {
			echo '<p>' . esc_html__( 'Showing exact matches only: type at least 3 characters to search by the start of a serial.', 'performant-serial-numbers' ) . '</p>';
		}
		if ( ! $result['rows'] ) {
			/* translators: %s: the serial key searched for */
			echo '<p>' . esc_html( sprintf( __( 'No serial matches %s.', 'performant-serial-numbers' ), $result['key'] ) ) . '</p>';
			return;
		}
		echo '<p><a class="button" href="' . esc_url( CsvExport::url( $term, $status ) ) . '">' . esc_html__( 'Download CSV', 'performant-serial-numbers' ) . '</a></p>';
		$table = new ResultsTable( $result['rows'], $result['total'] );
		$table->prepare_items();
		$table->display();
	}

	/**
	 * The Copy diagnostics block: a read-only textarea that works without JavaScript, and a button that copies it.
	 */
	private function render_diagnostics(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$text = ( new Diagnostics( new Header( $this->repo ), $this->repo ) )->text();
		Diagnostics::enqueue();
		echo '<h2>' . esc_html__( 'Diagnostics', 'performant-serial-numbers' ) . '</h2>';
		echo '<p><label for="perfserial-diagnostics" class="screen-reader-text">' . esc_html__( 'Diagnostics', 'performant-serial-numbers' ) . '</label>';
		echo '<textarea id="perfserial-diagnostics" class="large-text code" rows="12" readonly>' . esc_textarea( $text ) . '</textarea></p>';
		echo '<p><button type="button" id="perfserial-copy" class="button" hidden>' . esc_html__( 'Copy diagnostics', 'performant-serial-numbers' ) . '</button></p>';
	}

	/**
	 * The keep-data switch.
	 */
	private function render_keep_data(): void {
		$can = current_user_can( 'manage_woocommerce' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<p><label><input type="checkbox" name="keep_data" value="1"' . checked( '1', get_option( Lifecycle::KEEP_DATA_OPTION, '0' ), false ) . disabled( $can, false, false ) . '> ' . esc_html__( 'Keep serial numbers when the plugin is deleted', 'performant-serial-numbers' ) . '</label>';
		if ( $can ) {
			echo ' <button type="submit" class="button">' . esc_html__( 'Save', 'performant-serial-numbers' ) . '</button>';
		}
		echo '</p></form>';
	}
}
