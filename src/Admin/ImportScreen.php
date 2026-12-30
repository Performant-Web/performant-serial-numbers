<?php
/**
 * The supplier import view of WooCommerce → Serial Numbers (SPEC §8 F12, §9 #20).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Admin;

use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use Performant\SerialNumbers\Status\Header;

/**
 * Prints the file field, the preview container and the refused-rows box. The file is read and
 * checked in the browser (assets/js/supplier-import.js); nothing is stored here.
 */
final class ImportScreen {

	public const VIEW   = 'import';
	public const HANDLE = 'perfserial-supplier-import';

	/**
	 * Constructor.
	 *
	 * @param Repository $repo The serials table.
	 */
	public function __construct( private Repository $repo ) {}

	/**
	 * The address of the view.
	 */
	public static function url(): string {
		return add_query_arg( 'view', self::VIEW, admin_url( 'admin.php?page=' . SearchScreen::SLUG ) );
	}

	/**
	 * Whether this request asks for the import view.
	 */
	public static function requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: picks the view.
		return isset( $_GET['view'] ) && self::VIEW === sanitize_key( wp_unslash( (string) $_GET['view'] ) );
	}

	/**
	 * Print the view; 403 without edit_shop_orders.
	 */
	public function render(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-serial-numbers' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Import a supplier\'s file', 'performant-serial-numbers' ) . '</h1>';
		echo ' <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=' . SearchScreen::SLUG ) ) . '">' . esc_html__( 'Back to search', 'performant-serial-numbers' ) . '</a><hr class="wp-header-end">';
		( new Header( $this->repo ) )->render();
		if ( Table::is_current() ) {
			$this->enqueue();
			$this->render_form();
		}
		echo '</div>';
	}

	/**
	 * Load the two scripts, on this view only.
	 */
	private function enqueue(): void {
		wp_enqueue_script( self::HANDLE . '-csv', plugins_url( 'assets/js/csv-read.js', PERFSERIAL_FILE ), array( 'wp-i18n' ), PERFSERIAL_VERSION, true );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/supplier-import.js', PERFSERIAL_FILE ), array( 'wp-api-fetch', 'wp-a11y', 'wp-i18n', self::HANDLE . '-csv' ), PERFSERIAL_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'performant-serial-numbers' );
		wp_set_script_translations( self::HANDLE . '-csv', 'performant-serial-numbers' );
	}

	/**
	 * The file field, the message, the preview and the refused rows.
	 */
	private function render_form(): void {
		echo '<p>' . esc_html__( 'Choose a CSV file with the order number, SKU and serial number of each unit. It is read in your browser and never uploaded. This needs JavaScript.', 'performant-serial-numbers' ) . '</p>';
		echo '<p><label for="perfserial-import-file">' . esc_html__( 'File', 'performant-serial-numbers' ) . '</label> ';
		echo '<input type="file" id="perfserial-import-file" accept=".csv,.txt,text/csv,text/plain"></p>';
		echo '<p id="perfserial-import-message" aria-live="polite"></p>';
		echo '<div id="perfserial-import-preview"></div>';
		echo '<p><button type="button" id="perfserial-import-save" class="button button-primary" disabled>' . esc_html__( 'Save', 'performant-serial-numbers' ) . '</button> ';
		echo '<span id="perfserial-import-spinner" class="spinner" style="float:none"></span></p>';
		echo '<h2>' . esc_html__( 'Refused rows', 'performant-serial-numbers' ) . '</h2>';
		echo '<p><label for="perfserial-import-refused" class="screen-reader-text">' . esc_html__( 'Refused rows', 'performant-serial-numbers' ) . '</label>';
		echo '<textarea id="perfserial-import-refused" class="large-text code" rows="8" readonly></textarea></p>';
		echo '<p><button type="button" id="perfserial-import-copy" class="button" hidden>' . esc_html__( 'Copy refused rows', 'performant-serial-numbers' ) . '</button></p>';
	}
}
