<?php
/**
 * CSV download of the current search and status filter (SPEC §9 #19, F10).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Admin;

use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;

/**
 * Streams the rows of a search in batches of 1,000, keyset-paged. Writes nothing on the server.
 */
final class CsvExport {

	public const ACTION = 'perfserial_export_csv';
	public const BATCH  = 1000;

	/**
	 * Hook the download up.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( new self( new Repository() ), 'handle' ) );
	}

	/**
	 * Constructor.
	 *
	 * @param Repository $repo The serials table.
	 */
	public function __construct( private Repository $repo ) {}

	/**
	 * The download URL for a search, with its nonce.
	 *
	 * @param string $term   Term.
	 * @param string $status Status filter.
	 */
	public static function url( string $term, string $status ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					's'      => $term,
					'status' => $status,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * The download URL for a range (F11), with its nonce.
	 *
	 * @param int    $product Product or variation id.
	 * @param string $from    Lower end as typed.
	 * @param string $to      Upper end as typed.
	 * @param string $status  Status filter.
	 */
	public static function range_url( int $product, string $from, string $to, string $status ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => self::ACTION,
					'mode'    => 'range',
					'product' => $product,
					'from'    => $from,
					'to'      => $to,
					'status'  => $status,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * Check capability, nonce and table, then send the file.
	 */
	public function handle(): void {
		$this->authorize();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in authorize(); the term is only keyed.
		$term   = isset( $_GET['s'] ) ? trim( wp_unslash( (string) $_GET['s'] ) ) : '';
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '';
		$range  = null;
		if ( isset( $_GET['mode'] ) && 'range' === $_GET['mode'] ) {
			$range = array(
				'product' => isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0,
				'from'    => isset( $_GET['from'] ) ? trim( wp_unslash( (string) $_GET['from'] ) ) : '',
				'to'      => isset( $_GET['to'] ) ? trim( wp_unslash( (string) $_GET['to'] ) ) : '',
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="serial-numbers-' . wp_date( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$this->write( new \SplFileObject( 'php://output', 'w' ), $term, $status, true, $range );
		exit;
	}

	/**
	 * Refuse with wp_die() unless the user, nonce and table are right.
	 */
	public function authorize(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-serial-numbers' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		if ( ! Table::is_current() ) {
			wp_die( esc_html__( 'The serial numbers table needs repair. Open WooCommerce → Serial Numbers.', 'performant-serial-numbers' ), '', array( 'response' => 409 ) );
		}
	}

	/**
	 * Write the BOM, the header and every row to a stream.
	 *
	 * @param \SplFileObject                                     $stream Output.
	 * @param string                                             $term   Term.
	 * @param string                                             $status Status filter.
	 * @param bool                                               $flush  Flush after each batch.
	 * @param array{product: int, from: string, to: string}|null $range  A range instead of a term.
	 */
	public function write( \SplFileObject $stream, string $term, string $status, bool $flush = false, ?array $range = null ): void {
		$stream->fwrite( "\xEF\xBB\xBF" );
		foreach ( $this->rows( $term, $status, $flush, $range ) as $row ) {
			$stream->fputcsv( $row, ',', '"', '' );
		}
	}

	/**
	 * The header row, then one row per match.
	 *
	 * @param string                                             $term   Term.
	 * @param string                                             $status Status filter.
	 * @param bool                                               $flush  Flush output after each batch.
	 * @param array{product: int, from: string, to: string}|null $range  A range instead of a term.
	 * @return \Generator<int,list<string>>
	 */
	public function rows( string $term, string $status, bool $flush = false, ?array $range = null ): \Generator {
		yield array(
			__( 'Serial', 'performant-serial-numbers' ),
			__( 'Product', 'performant-serial-numbers' ),
			__( 'SKU', 'performant-serial-numbers' ),
			__( 'Order number', 'performant-serial-numbers' ),
			__( 'Order date', 'performant-serial-numbers' ),
			__( 'Status', 'performant-serial-numbers' ),
			__( 'Status date', 'performant-serial-numbers' ),
		);
		$after_key = '';
		$after_id  = 0;
		do {
			$batch = $range
				? $this->repo->range_batch( $range['product'], $range['from'], $range['to'], $status, $after_key, $after_id, self::BATCH )
				: $this->repo->export_batch( $term, $status, $after_key, $after_id, self::BATCH );
			$cache = array(
				'product' => array(),
				'order'   => array(),
			);
			foreach ( $batch as $row ) {
				yield $this->row( $row, $cache );
				$after_key = (string) $row['serial_key'];
				$after_id  = (int) $row['id'];
			}
			if ( $flush ) {
				flush();
			}
			$more = count( $batch ) === self::BATCH;
		} while ( $more );
	}

	/**
	 * One CSV row.
	 *
	 * @param array<string,mixed>            $row   Table row.
	 * @param array<string,array<int,mixed>> $cache This batch's products and orders.
	 * @return list<string>
	 */
	private function row( array $row, array &$cache ): array {
		$pid = (int) $row['product_id'];
		if ( ! array_key_exists( $pid, $cache['product'] ) ) {
			$found                    = wc_get_product( $pid );
			$cache['product'][ $pid ] = $found ? $found : false;
		}
		$product = $cache['product'][ $pid ];
		$oid     = (int) ( $row['order_id'] ?? 0 );
		$order   = null;
		if ( $oid > 0 ) {
			if ( ! array_key_exists( $oid, $cache['order'] ) ) {
				$found                  = wc_get_order( $oid );
				$cache['order'][ $oid ] = $found instanceof \WC_Order ? $found : false;
			}
			$order = $cache['order'][ $oid ] ? $cache['order'][ $oid ] : null;
		}
		$created = $order ? $order->get_date_created() : null;
		return array(
			self::guard( (string) $row['serial'] ),
			self::guard( $product ? (string) $product->get_name() : sprintf( /* translators: %d: product id */ __( 'deleted product #%d', 'performant-serial-numbers' ), $pid ) ),
			self::guard( $product ? (string) $product->get_sku() : '' ),
			$order ? (string) $order->get_order_number() : '',
			$created ? (string) wp_date( 'Y-m-d H:i:s', $created->getTimestamp() ) : '',
			'returned' === $row['status'] ? __( 'Returned', 'performant-serial-numbers' ) : __( 'Shipped', 'performant-serial-numbers' ),
			get_date_from_gmt( (string) $row['status_gmt'], 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * Stop a spreadsheet running a cell as a formula.
	 *
	 * @param string $text Cell text.
	 */
	public static function guard( string $text ): string {
		return '' !== $text && str_contains( "=+-@\t\r", $text[0] ) ? "'" . $text : $text;
	}
}
