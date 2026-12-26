<?php
/**
 * The green, amber or red status header at the top of our screen (SPEC §9 #15, F9, CORE C3).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Status;

use DateTimeImmutable;
use DateTimeZone;
use Performant\SerialNumbers\Compat\WooCommerce;
use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Order\LineResolver;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;
use WC_Order;

/**
 * Runs the F9 checks, first match decides the colour, and handles the Repair action.
 */
final class Header {

	public const ACTION    = 'perfserial_repair';
	public const TRANSIENT = 'perfserial_short_lines';
	public const SLUG      = 'perfserial';
	public const LEARN_URL = 'https://performantweb.com/docs/performant-serial-numbers/status/';

	/**
	 * Hook the Repair action and the cache clearing.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( new self( new Repository() ), 'handle_repair' ) );
		add_action( 'perfserial_stored', array( self::class, 'clear_short_lines' ) );
		add_action( 'perfserial_status_changed', array( self::class, 'clear_short_lines' ) );
	}

	/**
	 * Without WooCommerce: a Tools → Serial Numbers screen that shows the red status and nothing else (§14).
	 */
	public static function register_without_woocommerce(): void {
		add_action( 'admin_menu', array( new self( new Repository(), false ), 'add_tools_menu' ) );
	}

	/**
	 * Forget the cached count of short lines.
	 */
	public static function clear_short_lines(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Constructor.
	 *
	 * @param Repository $repo        The serials table.
	 * @param bool|null  $woocommerce Whether WooCommerce is active; null detects it (a test passes false).
	 */
	public function __construct( private Repository $repo, private ?bool $woocommerce = null ) {}

	/**
	 * Add the screen under Tools.
	 */
	public function add_tools_menu(): void {
		add_management_page(
			__( 'Serial Numbers', 'performant-serial-numbers' ),
			__( 'Serial Numbers', 'performant-serial-numbers' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * The Tools screen: the header only.
	 */
	public function render_page(): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'Serial Numbers', 'performant-serial-numbers' ) . '</h1>';
		$this->render();
		echo '</div>';
	}

	/**
	 * Print the header.
	 */
	public function render(): void {
		if ( ! ( $this->woocommerce ?? WooCommerce::is_active() ) ) {
			$this->print_notice( 'error', __( 'WooCommerce is needed. Serial numbers are recorded on WooCommerce orders, so this plugin does nothing until WooCommerce is active.', 'performant-serial-numbers' ), '<a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Go to Plugins', 'performant-serial-numbers' ) . '</a>' );
			return;
		}
		if ( ! Table::is_current() ) {
			$this->render_table_problem();
			return;
		}

		$totals = $this->repo->totals( $this->month_start_gmt() );
		$cap    = (int) apply_filters( 'perfserial_row_cap', Repository::DEFAULT_ROW_CAP );
		$short  = $this->short_lines();
		if ( $totals['total'] >= $cap ) {
			/* translators: %s: the row limit */
			$this->print_notice( 'warning', sprintf( __( 'The serial numbers table holds its limit of %s rows, so new serials are refused.', 'performant-serial-numbers' ), number_format_i18n( $cap ) ), $this->learn_more() );
		} elseif ( $short['lines'] > 0 ) {
			/* translators: 1: number of lines, 2: number of orders */
			$text = sprintf( __( '%1$d lines on %2$d completed orders from the last 30 days have fewer serials than units.', 'performant-serial-numbers' ), $short['lines'], $short['orders'] );
			$link = '<a href="' . esc_url( $this->order_url( $short['latest'] ) ) . '">' . esc_html__( 'Open the most recent', 'performant-serial-numbers' ) . '</a>';
			$this->print_notice( 'warning', $text, $link );
		} else {
			$this->print_notice( 'success', __( 'Recording serial numbers.', 'performant-serial-numbers' ), '' );
		}
		$this->print_totals( $totals );
	}

	/**
	 * Every check that is not green, each with its cause and fix in plain words (for Copy diagnostics and Site Health).
	 *
	 * @return array<int,array{ cause:string, fix:string }>
	 */
	public function problems(): array {
		if ( ! ( $this->woocommerce ?? WooCommerce::is_active() ) ) {
			return array(
				array(
					'cause' => __( 'WooCommerce is not active.', 'performant-serial-numbers' ),
					'fix'   => __( 'Activate WooCommerce.', 'performant-serial-numbers' ),
				),
			);
		}
		if ( ! Table::is_current() ) {
			return array(
				array(
					'cause' => __( 'The serial numbers table is missing or out of date, so serials cannot be saved or searched.', 'performant-serial-numbers' ),
					'fix'   => __( 'Press Repair on WooCommerce → Serial Numbers. If it fails, the database user may lack the CREATE privilege.', 'performant-serial-numbers' ),
				),
			);
		}
		$problems = array();
		$totals   = $this->repo->totals( $this->month_start_gmt() );
		$cap      = (int) apply_filters( 'perfserial_row_cap', Repository::DEFAULT_ROW_CAP );
		if ( $totals['total'] >= $cap ) {
			$problems[] = array(
				/* translators: %s: the row limit */
				'cause' => sprintf( __( 'The serial numbers table holds its limit of %s rows, so new serials are refused.', 'performant-serial-numbers' ), number_format_i18n( $cap ) ),
				'fix'   => __( 'Delete serials no longer needed, or raise the limit with the perfserial_row_cap filter.', 'performant-serial-numbers' ),
			);
		}
		$short = $this->short_lines();
		if ( $short['lines'] > 0 ) {
			$problems[] = array(
				/* translators: 1: number of lines, 2: number of orders */
				'cause' => sprintf( __( '%1$d lines on %2$d completed orders from the last 30 days have fewer serials than units.', 'performant-serial-numbers' ), $short['lines'], $short['orders'] ),
				'fix'   => __( 'Open the order and enter the missing serials on the order screen.', 'performant-serial-numbers' ),
			);
		}
		return $problems;
	}

	/**
	 * Repair (admin-post): capability, nonce, clear the stored version, run the migrations, go back.
	 */
	public function handle_repair(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-serial-numbers' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		delete_option( Lifecycle::VERSION_OPTION );
		Lifecycle::maybe_upgrade();
		wp_safe_redirect( add_query_arg( 'perfserial_repaired', '1', admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Red: the table is missing or out of date, with the Repair button.
	 */
	private function render_table_problem(): void {
		$text = __( 'The serial numbers table is missing or out of date, so serials cannot be saved or searched.', 'performant-serial-numbers' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides which sentence to show.
		if ( isset( $_GET['perfserial_repaired'] ) ) {
			$text .= ' ' . __( 'Repair did not work: the database user may lack the CREATE privilege.', 'performant-serial-numbers' );
		}
		$form = '';
		if ( current_user_can( 'manage_woocommerce' ) ) {
			ob_start();
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
			wp_nonce_field( self::ACTION );
			echo '<button type="submit" class="button">' . esc_html__( 'Repair', 'performant-serial-numbers' ) . '</button></form> ';
			$form = (string) ob_get_clean();
		}
		$this->print_notice( 'error', $text, $form . $this->learn_more() );
	}

	/**
	 * One notice block. The words carry the meaning; the colour is a second signal.
	 *
	 * @param string $type  success, warning or error.
	 * @param string $text  Plain text.
	 * @param string $extra Trusted HTML after the text (escaped by the caller).
	 */
	private function print_notice( string $type, string $text, string $extra ): void {
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p><strong>' . esc_html( $text ) . '</strong>';
		if ( '' !== $extra ) {
			echo ' ' . $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
		}
		echo '</p></div>';
	}

	/**
	 * The totals line.
	 *
	 * @param array{ total:int, shipped:int, returned:int, month:int } $totals The counts.
	 */
	private function print_totals( array $totals ): void {
		/* translators: 1: all serials, 2: shipped, 3: returned, 4: entered this month */
		$line = sprintf( __( 'Total %1$s, shipped %2$s, returned %3$s, entered this month %4$s.', 'performant-serial-numbers' ), number_format_i18n( $totals['total'] ), number_format_i18n( $totals['shipped'] ), number_format_i18n( $totals['returned'] ), number_format_i18n( $totals['month'] ) );
		echo '<p>' . esc_html( $line ) . '</p>';
	}

	/**
	 * The "Learn more" link.
	 */
	private function learn_more(): string {
		return '<a href="' . esc_url( self::LEARN_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'performant-serial-numbers' ) . '</a>';
	}

	/**
	 * The edit URL of an order, in either order storage.
	 *
	 * @param int $order_id The order.
	 */
	private function order_url( int $order_id ): string {
		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order ? $order->get_edit_order_url() : admin_url();
	}

	/**
	 * The first moment of this month in the site's timezone, as GMT.
	 */
	private function month_start_gmt(): string {
		$start = new DateTimeImmutable( 'first day of this month midnight', wp_timezone() );
		return $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Lines on orders completed in the last 30 days that have fewer serials than units; cached for an hour.
	 *
	 * @return array{ lines:int, orders:int, latest:int }
	 */
	private function short_lines(): array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['lines'], $cached['orders'], $cached['latest'] ) ) {
			return array(
				'lines'  => (int) $cached['lines'],
				'orders' => (int) $cached['orders'],
				'latest' => (int) $cached['latest'],
			);
		}
		$orders = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'status'         => 'completed',
				'date_completed' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
				'limit'          => 500,
				'orderby'        => 'ID',
				'order'          => 'DESC',
			)
		);
		$orders = array_filter( (array) $orders, static fn( $order ): bool => $order instanceof WC_Order );
		$ids    = array_map( static fn( $order ): int => (int) $order->get_id(), $orders );
		$have   = $this->repo->count_by_orders( $ids );
		$result = array(
			'lines'  => 0,
			'orders' => 0,
			'latest' => 0,
		);
		$lines  = new LineResolver();
		foreach ( $orders as $order ) {
			$short = 0;
			foreach ( $lines->lines( $order ) as $line ) {
				if ( $line['accepts_new'] && ( $have[ $line['item_id'] ] ?? 0 ) < $line['expected'] ) {
					++$short;
				}
			}
			if ( $short > 0 ) {
				$result['lines']  += $short;
				$result['orders'] += 1;
				$result['latest']  = max( $result['latest'], (int) $order->get_id() );
			}
		}
		set_transient( self::TRANSIENT, $result, HOUR_IN_SECONDS );
		return $result;
	}
}
