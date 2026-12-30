<?php
/**
 * The REST routes for a line's serials (SPEC §9 component 7, §6.4).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Rest;

use Performant\SerialNumbers\Entry\Parser;
use Performant\SerialNumbers\Order\LineResolver;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Status\Header;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Four routes under performant-serial/v1, all behind edit_shop_orders and the per-order check. Errors are
 * WP_Error with a code and data.status; Refusals builds the shared ones.
 */
final class SerialsController {

	public const NAMESPACE = 'performant-serial/v1';

	public const MAX_PER_REQUEST = 500;

	/**
	 * Serials table access.
	 *
	 * @var Repository
	 */
	private Repository $repo;

	/**
	 * Order line lookups.
	 *
	 * @var LineResolver
	 */
	private LineResolver $lines;

	/**
	 * Refusal wording and order links.
	 *
	 * @var Refusals
	 */
	private Refusals $refusals;

	/**
	 * Build with the collaborators.
	 *
	 * @param Repository|null   $repo  Serials table access.
	 * @param LineResolver|null $lines Order line lookups.
	 */
	public function __construct( ?Repository $repo = null, ?LineResolver $lines = null ) {
		$this->repo     = $repo ?? new Repository();
		$this->lines    = $lines ?? new LineResolver();
		$this->refusals = new Refusals();
	}

	/**
	 * Hook the routes up.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( new self(), 'register_routes' ) );
	}

	/**
	 * Register the four routes, in two groups: the item's serials and one serial.
	 */
	public function register_routes(): void {
		// The plugin loads before WooCommerce, so this is the first point where we can ask.
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		register_rest_route( self::NAMESPACE, '/items/(?P<item_id>\d+)/serials', $this->item_routes() );
		register_rest_route( self::NAMESPACE, '/serials/(?P<id>\d+)', $this->serial_routes() );
		register_rest_route( self::NAMESPACE, '/import/lines', $this->import_routes() );
	}

	/**
	 * The GET and POST routes for an order item's serials.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function item_routes(): array {
		$item = array(
			'item_id' => array(
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
		);
		return array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_serials' ),
				'permission_callback' => array( $this, 'can_use_item' ),
				'args'                => $item + array(
					'page' => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_serials' ),
				'permission_callback' => array( $this, 'can_use_item' ),
				'args'                => $item + array(
					'serials' => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => self::MAX_PER_REQUEST,
						'items'    => array( 'type' => 'string' ),
					),
				),
			),
		);
	}

	/**
	 * The POST route that maps a supplier file's order numbers and SKUs to lines (F12).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function import_routes(): array {
		return array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_lines' ),
				'permission_callback' => array( $this, 'can_import' ),
				'args'                => array(
					'rows' => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => self::MAX_PER_REQUEST,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'order' => array( 'type' => 'string' ),
								'sku'   => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Permission for the import lookup: edit_shop_orders; each order is checked as it is read.
	 *
	 * @return true|WP_Error
	 */
	public function can_import() {
		return Refusals::deny_unless_manager() ?? true;
	}

	/**
	 * POST: the order line for each (order, SKU) pair. Stores nothing.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function import_lines( WP_REST_Request $request ) {
		$import = new ImportLines( $this->repo, $this->lines );
		return rest_ensure_response( array( 'lines' => $import->resolve( (array) $request['rows'] ) ) );
	}

	/**
	 * The PATCH and DELETE routes for one serial.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function serial_routes(): array {
		return array(
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'set_status' ),
				'permission_callback' => array( $this, 'can_use_serial' ),
				'args'                => array(
					'status' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'shipped', 'returned' ),
					),
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_serial' ),
				'permission_callback' => array( $this, 'can_use_serial' ),
			),
		);
	}

	/**
	 * Permission for the item routes: edit_shop_orders, then edit_shop_order on the item's order.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function can_use_item( WP_REST_Request $request ) {
		$denied = Refusals::deny_unless_manager();
		if ( null !== $denied ) {
			return $denied;
		}
		$order_id = (int) wc_get_order_id_by_order_item_id( (int) $request['item_id'] );
		// An unknown item passes here and gets its 404 from the callback.
		return $this->may_edit_order( $order_id ) ? true : Refusals::forbidden();
	}

	/**
	 * Permission for the serial routes. A row with no linked order needs edit_shop_orders only (F6, F7).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function can_use_serial( WP_REST_Request $request ) {
		$denied = Refusals::deny_unless_manager();
		if ( null !== $denied ) {
			return $denied;
		}
		$row      = $this->repo->get( (int) $request['id'] );
		$order_id = null === $row ? 0 : (int) $row['order_id'];
		return $this->may_edit_order( $order_id ) ? true : Refusals::forbidden();
	}

	/**
	 * GET: one page of a line's serials.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_serials( WP_REST_Request $request ) {
		$item_id = (int) $request['item_id'];
		$found   = $this->resolve( $item_id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$page  = max( 1, (int) $request['page'] );
		$data  = $this->repo->find_by_line( $item_id, $page );
		$pages = (int) ceil( $data['total'] / Repository::PER_PAGE );
		// After the last serial of the last page is removed, answer the new last page, not an empty one.
		// An empty line has one empty page, which is always in range: no second read for it (SPEC §10).
		if ( 0 === $pages ) {
			$page = 1;
		} elseif ( $page > $pages ) {
			$page = $pages;
			$data = $this->repo->find_by_line( $item_id, $page );
		}
		return rest_ensure_response(
			array(
				'serials'  => array_map( array( $this, 'present' ), $data['rows'] ),
				'page'     => $page,
				'pages'    => $pages,
				'entered'  => $data['total'],
				'expected' => $found['expected'],
			)
		);
	}

	/**
	 * POST: store a list of serials on a line.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_serials( WP_REST_Request $request ) {
		$item_id = (int) $request['item_id'];
		$found   = $this->resolve( $item_id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( ! $found['accepts_new'] ) {
			return new WP_Error( 'perfserial_line_closed', __( 'This line does not take new serial numbers.', 'performant-serial-numbers' ), array( 'status' => 409 ) );
		}
		$counts  = $this->repo->count_by_order( $found['order_id'] );
		$entered = $counts[ $item_id ] ?? 0;
		$deduped = Parser::dedupe( (array) $request['serials'] );
		$result  = $this->repo->insert_for_line( $found['product_id'], $found['order_id'], $item_id, $deduped['unique'], max( 0, $found['expected'] - $entered ) );

		$refused = array();
		foreach ( $deduped['repeated'] as $serial ) {
			$refused[] = array(
				'serial' => $serial,
				'reason' => 'repeated',
			);
		}
		foreach ( $result['refused'] as $refusal ) {
			if ( 'db_error' === $refusal['reason'] ) {
				return new WP_Error( 'perfserial_db_error', __( 'The serial numbers could not be saved. Try again.', 'performant-serial-numbers' ), array( 'status' => 500 ) );
			}
			$refused[] = $refusal;
		}
		$counts = $this->repo->count_by_order( $found['order_id'] );
		return rest_ensure_response(
			array(
				'stored'   => $result['stored'],
				'refused'  => array_map( fn( $r ) => $this->refusals->describe( $r, $found['expected'] ), $refused ),
				'entered'  => $counts[ $item_id ] ?? 0,
				'expected' => $found['expected'],
			)
		);
	}

	/**
	 * PATCH: mark a serial shipped or returned.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_status( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( null === $this->repo->get( $id ) ) {
			return Refusals::not_found();
		}
		$done = $this->repo->set_status( $id, (string) $request['status'] );
		if ( true !== $done ) {
			return Refusals::status_error( $done );
		}
		$row = (array) $this->repo->get( $id );
		return rest_ensure_response( array_merge( $this->present( $row ), $this->totals( $row ) ) );
	}

	/**
	 * DELETE: the owner's Remove.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_serial( WP_REST_Request $request ) {
		$row = $this->repo->get( (int) $request['id'] );
		if ( null === $row ) {
			return Refusals::not_found();
		}
		$removed = $this->repo->delete( (int) $row['id'] );
		Header::clear_short_lines();
		if ( ! $removed ) {
			return Refusals::not_found();
		}
		return rest_ensure_response( array_merge( array( 'deleted' => true ), $this->totals( $row ) ) );
	}

	/**
	 * Entered and expected counts for a row's line; zero for a row with no line.
	 *
	 * @param array<string,mixed> $row A serial row.
	 * @return array{entered:int, expected:int}
	 */
	private function totals( array $row ): array {
		if ( empty( $row['order_item_id'] ) || empty( $row['order_id'] ) ) {
			return array(
				'entered'  => 0,
				'expected' => 0,
			);
		}
		$line   = $this->lines->line( (int) $row['order_item_id'] );
		$counts = $this->repo->count_by_order( (int) $row['order_id'] );
		return array(
			'entered'  => $counts[ (int) $row['order_item_id'] ] ?? 0,
			'expected' => null === $line ? 0 : $line['expected'],
		);
	}

	/**
	 * The public shape of a row.
	 *
	 * @param array<string,mixed> $row A serial row.
	 * @return array{id:int, serial:string, status:string, status_gmt:string}
	 */
	private function present( array $row ): array {
		return array(
			'id'         => (int) $row['id'],
			'serial'     => (string) $row['serial'],
			'status'     => (string) $row['status'],
			'status_gmt' => (string) $row['status_gmt'],
		);
	}

	/**
	 * The item's order and line, or the 404.
	 *
	 * @param int $item_id The order item id.
	 * @return array<string,mixed>|WP_Error
	 */
	private function resolve( int $item_id ) {
		$order_id = (int) wc_get_order_id_by_order_item_id( $item_id );
		$order    = $order_id > 0 ? $this->refusals->order( $order_id ) : null;
		if ( null === $order || 'shop_order' !== $order->get_type() ) {
			return Refusals::not_found();
		}
		$line = $this->lines->line( $item_id );
		if ( null === $line ) {
			// Not tracked (a virtual product, say): nothing is expected and nothing is accepted.
			return array(
				'order_id'    => $order_id,
				'product_id'  => 0,
				'expected'    => 0,
				'accepts_new' => false,
			);
		}
		return $line;
	}

	/**
	 * Whether the user may edit the order; an id of 0 (no order) needs nothing more.
	 *
	 * @param int $order_id The order id.
	 */
	private function may_edit_order( int $order_id ): bool {
		return $order_id <= 0 || current_user_can( 'edit_shop_order', $order_id );
	}
}
