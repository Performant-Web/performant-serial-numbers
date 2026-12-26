<?php
/**
 * The only reader and writer of the serials table.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Serial;

/**
 * Every query on `{prefix}perfserial_serials` lives here and is prepared; none names a WooCommerce or posts
 * table (SPEC §6.3, §9 component 2). Rows are never deleted except by delete() (the owner's Remove, F4).
 * Methods return values and never throw: a database error comes back as reason 'db_error'.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnsupportedPlaceholder -- Our own table; queries are prepared with a placeholder per value.
 */
final class Repository {

	public const PER_PAGE = 25;

	public const DEFAULT_ROW_CAP = 1000000;

	/**
	 * Store serials on one order line (F1, F3, F9).
	 *
	 * @param int      $product_id    The product.
	 * @param int      $order_id      The order.
	 * @param int      $order_item_id The order line.
	 * @param string[] $serials       Parser::dedupe()'s unique list.
	 * @param int      $room          How many more this line may hold.
	 * @return array{stored: list<array{id:int, serial:string}>, refused: list<array<string,mixed>>}
	 */
	public function insert_for_line( int $product_id, int $order_id, int $order_item_id, array $serials, int $room ): array {
		$refused    = array();
		$candidates = array();
		foreach ( $serials as $raw ) {
			$problem = Key::problem( $raw );
			if ( null !== $problem ) {
				$refused[] = array(
					'serial' => $raw,
					'reason' => $problem,
				);
				continue;
			}
			$candidates[] = array(
				'serial' => Key::clean( $raw ),
				'key'    => Key::of( $raw ),
			);
		}

		$checked    = $this->classify( $product_id, $order_item_id, $candidates );
		$refused    = array_merge( $refused, $checked['refused'] );
		$to_store   = array_slice( $checked['ok'], 0, max( 0, $room ) );
		$over_quant = array_slice( $checked['ok'], max( 0, $room ) );
		foreach ( $over_quant as $item ) {
			$refused[] = $this->refusal( $item, 'over_quantity' );
		}
		if ( ! $to_store ) {
			return array(
				'stored'  => array(),
				'refused' => $refused,
			);
		}

		if ( $this->count_rows() + count( $to_store ) > (int) apply_filters( 'perfserial_row_cap', self::DEFAULT_ROW_CAP ) ) {
			foreach ( $to_store as $item ) {
				$refused[] = $this->refusal( $item, 'row_cap' );
			}
			return array(
				'stored'  => array(),
				'refused' => $refused,
			);
		}

		$stored = $this->write( $product_id, $order_id, $order_item_id, $to_store, $refused );
		if ( $stored ) {
			do_action( 'perfserial_stored', array_column( $stored, 'id' ), $order_item_id );
		}
		return array(
			'stored'  => $stored,
			'refused' => $refused,
		);
	}

	/**
	 * One serial's rows on a line, 25 a page in entry order.
	 *
	 * @param int $order_item_id The order line.
	 * @param int $page          1-based page.
	 * @return array{rows: array<int,array<string,mixed>>, total: int}
	 */
	public function find_by_line( int $order_item_id, int $page ): array {
		global $wpdb;
		$table  = Table::name();
		$offset = max( 0, $page - 1 ) * self::PER_PAGE;
		$total  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_item_id = %d", $order_item_id ) );
		$rows   = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE order_item_id = %d ORDER BY id ASC LIMIT %d OFFSET %d", $order_item_id, self::PER_PAGE, $offset ),
			ARRAY_A
		);
		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Search by exact key, or begins-with from 3 characters (F5): exact matches first, then by key, then id.
	 *
	 * @param string $term   What the owner typed.
	 * @param string $status '', 'shipped' or 'returned'; anything else counts as ''.
	 * @param int    $page   1-based page.
	 * @return array{key: string, prefix: bool, rows: array<int,array<string,mixed>>, total: int}
	 */
	public function search( string $term, string $status = '', int $page = 1 ): array {
		global $wpdb;
		$table  = Table::name();
		$key    = Key::of( $term );
		$prefix = mb_strlen( $key ) >= 3;
		$out    = array(
			'key'    => $key,
			'prefix' => $prefix,
			'rows'   => array(),
			'total'  => 0,
		);
		if ( '' === $key ) {
			return $out;
		}

		$where = $prefix ? 'serial_key LIKE %s' : 'serial_key = %s';
		$args  = array( $prefix ? $wpdb->esc_like( $key ) . '%' : $key );
		if ( in_array( $status, array( 'shipped', 'returned' ), true ) ) {
			$where .= ' AND status = %s';
			$args[] = $status;
		}

		$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args ) );
		if ( null === $total ) {
			return $out;
		}
		$offset = max( 0, $page - 1 ) * self::PER_PAGE;
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} ORDER BY ( serial_key = %s ) DESC, serial_key ASC, id ASC LIMIT %d OFFSET %d",
				array_merge( $args, array( $key, self::PER_PAGE, $offset ) )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return $out;
		}
		$out['rows']  = $rows;
		$out['total'] = (int) $total;
		return $out;
	}

	/**
	 * Rows with this comparison key, newest first, for the perfserial_lookup filter (F8). Any status.
	 *
	 * @param string $key        The key (Key::of()), never empty.
	 * @param int    $product_id The product, or 0 for any.
	 * @param int    $limit      The most rows to return.
	 * @return list<array<string,mixed>>
	 */
	public function find_by_key( string $key, int $product_id, int $limit ): array {
		global $wpdb;
		$table = Table::name();
		$args  = array( $key );
		$where = 'serial_key = %s';
		if ( $product_id > 0 ) {
			$where .= ' AND product_id = %d';
			$args[] = $product_id;
		}
		$args[] = $limit;
		/**
		 * The matching rows, or null when the query fails.
		 *
		 * @var list<array<string,mixed>>|null $rows
		 */
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, serial, product_id, order_id, status, created_gmt FROM {$table} WHERE {$where} ORDER BY created_gmt DESC, id DESC LIMIT %d", $args ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Shipped serials per line of an order, in one query.
	 *
	 * @param int $order_id The order.
	 * @return array<int,int> order_item_id => shipped count.
	 */
	public function count_by_order( int $order_id ): array {
		return $this->order_counts( $order_id )['shipped'];
	}

	/**
	 * Shipped serials per line, and the order's returned total, in one grouped query.
	 *
	 * @param int $order_id The order.
	 * @return array{ shipped: array<int,int>, returned: int }
	 */
	public function order_counts( int $order_id ): array {
		global $wpdb;
		$table = Table::name();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT order_item_id, status, COUNT(*) AS n FROM {$table} WHERE order_id = %d AND status IN ( 'shipped', 'returned' ) GROUP BY order_item_id, status", $order_id ),
			ARRAY_A
		);
		$out   = array(
			'shipped'  => array(),
			'returned' => 0,
		);
		foreach ( (array) $rows as $row ) {
			if ( 'returned' === $row['status'] ) {
				$out['returned'] += (int) $row['n'];
			} else {
				$out['shipped'][ (int) $row['order_item_id'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	/**
	 * Shipped serials per order line across several orders, in one grouped query.
	 *
	 * @param int[] $order_ids Orders.
	 * @return array<int,int> order_item_id => shipped count.
	 */
	public function count_by_orders( array $order_ids ): array {
		global $wpdb;
		$ids = $this->ids( $order_ids );
		if ( ! $ids ) {
			return array();
		}
		$table = Table::name();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT order_item_id, COUNT(*) AS n FROM {$table} WHERE order_id IN ( {$in} ) AND status = 'shipped' GROUP BY order_item_id", $ids ),
			ARRAY_A
		);
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['order_item_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Row counts for the status header, in one query.
	 *
	 * @param string $month_start_gmt First moment of this month, in GMT (Y-m-d H:i:s).
	 * @return array{ total:int, shipped:int, returned:int, month:int }
	 */
	public function totals( string $month_start_gmt ): array {
		global $wpdb;
		$table = Table::name();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT status, COUNT(*) AS n, SUM( created_gmt >= %s ) AS this_month FROM {$table} GROUP BY status", $month_start_gmt ),
			ARRAY_A
		);
		$out   = array(
			'total'    => 0,
			'shipped'  => 0,
			'returned' => 0,
			'month'    => 0,
		);
		foreach ( (array) $rows as $row ) {
			$out['total'] += (int) $row['n'];
			$out['month'] += (int) $row['this_month'];
			if ( isset( $out[ $row['status'] ] ) ) {
				$out[ $row['status'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	/**
	 * One row, or null.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;
		$table = Table::name();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Mark one serial shipped or returned (F4, F3 last criterion).
	 *
	 * @param int    $id     Row id.
	 * @param string $status 'shipped' or 'returned'.
	 * @return true|array{reason:string, order_id?:int|null}
	 */
	public function set_status( int $id, string $status ) {
		global $wpdb;
		$table = Table::name();
		$row   = $this->get( $id );
		if ( null === $row ) {
			return array( 'reason' => 'not_found' );
		}
		$now = current_time( 'mysql', true );

		if ( 'returned' === $status ) {
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'returned', active_key = NULL, status_gmt = %s WHERE id = %d", $now, $id ) );
		} elseif ( 'shipped' === $status ) {
			$other = $this->other_shipped( $row );
			if ( null !== $other ) {
				return $other;
			}
			$quiet = $wpdb->suppress_errors( true );
			$done  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'shipped', active_key = serial_key, status_gmt = %s WHERE id = %d", $now, $id ) );
			$wpdb->suppress_errors( $quiet );
			if ( false === $done ) {
				return $this->other_shipped( $row ) ?? array( 'reason' => 'db_error' );
			}
		} else {
			return array( 'reason' => 'invalid_status' );
		}
		if ( false === $done ) {
			return array( 'reason' => 'db_error' );
		}
		do_action( 'perfserial_status_changed', $id, $status );
		return true;
	}

	/**
	 * Mark every shipped serial of an order returned, in one statement.
	 *
	 * @param int $order_id The order.
	 * @return int|false Rows changed.
	 */
	public function mark_order_returned( int $order_id ) {
		return $this->mark_returned_where( 'order_id', $order_id );
	}

	/**
	 * Mark every shipped serial of a line returned, in one statement.
	 *
	 * @param int $order_item_id The order line.
	 * @return int|false Rows changed.
	 */
	public function mark_line_returned( int $order_item_id ) {
		return $this->mark_returned_where( 'order_item_id', $order_item_id );
	}

	/**
	 * Detach an order's serials from it; the rows stay (§6.5).
	 *
	 * @param int $order_id The order.
	 * @return int|false Rows changed.
	 */
	public function unlink_order( int $order_id ) {
		return $this->unlink_where( 'order_id', $order_id );
	}

	/**
	 * Detach a line's serials from it; the rows stay.
	 *
	 * @param int $order_item_id The order line.
	 * @return int|false Rows changed.
	 */
	public function unlink_line( int $order_item_id ) {
		return $this->unlink_where( 'order_item_id', $order_item_id );
	}

	/**
	 * Every row of these orders, by order then id, in one query (F7).
	 *
	 * @param int[] $order_ids The orders.
	 * @return list<array<string,mixed>>
	 */
	public function find_by_orders( array $order_ids ): array {
		global $wpdb;
		$ids = $this->ids( $order_ids );
		if ( ! $ids ) {
			return array();
		}
		$table = Table::name();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		/**
		 * The rows, or null when the query fails.
		 *
		 * @var list<array<string,mixed>>|null $rows
		 */
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id IN ({$in}) ORDER BY order_id ASC, id ASC", $ids ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Detach every row of these orders in one statement; the rows stay (F7, §6.5).
	 *
	 * @param int[] $order_ids The orders.
	 * @return int Rows changed (0 on a database error).
	 */
	public function unlink_orders( array $order_ids ): int {
		global $wpdb;
		$ids = $this->ids( $order_ids );
		if ( ! $ids ) {
			return 0;
		}
		$table = Table::name();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET order_id = NULL, order_item_id = NULL WHERE order_id IN ({$in})", $ids ) );
	}

	/**
	 * The owner's Remove (F4): the only delete outside uninstall.
	 *
	 * @param int $id Row id.
	 * @return bool Whether a row was removed.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		return 1 === $wpdb->delete( Table::name(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Split candidates into storable ones and refusals with one SELECT (same_line before duplicate).
	 *
	 * @param int                                    $product_id    The product.
	 * @param int                                    $order_item_id The line.
	 * @param list<array{serial:string, key:string}> $candidates    Valid serials.
	 * @return array{ok: list<array{serial:string, key:string}>, refused: list<array<string,mixed>>}
	 */
	private function classify( int $product_id, int $order_item_id, array $candidates ): array {
		global $wpdb;
		if ( ! $candidates ) {
			return array(
				'ok'      => array(),
				'refused' => array(),
			);
		}
		$table = Table::name();
		$keys  = array_values( array_unique( array_column( $candidates, 'key' ) ) );
		$in    = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT serial_key, order_id, order_item_id, status FROM {$table} WHERE product_id = %d AND serial_key IN ({$in})", array_merge( array( $product_id ), $keys ) ),
			ARRAY_A
		);

		$same = array();
		$dup  = array();
		foreach ( (array) $rows as $row ) {
			if ( null !== $row['order_item_id'] && (int) $row['order_item_id'] === $order_item_id ) {
				$same[ $row['serial_key'] ] = true;
			} elseif ( 'shipped' === $row['status'] ) {
				$dup[ $row['serial_key'] ] = null === $row['order_id'] ? null : (int) $row['order_id'];
			}
		}

		$ok      = array();
		$refused = array();
		foreach ( $candidates as $item ) {
			if ( isset( $same[ $item['key'] ] ) ) {
				$refused[] = $this->refusal( $item, 'same_line' );
			} elseif ( array_key_exists( $item['key'], $dup ) ) {
				$refused[] = $this->refusal( $item, 'duplicate', $dup[ $item['key'] ] );
			} else {
				$ok[] = $item;
			}
		}
		return array(
			'ok'      => $ok,
			'refused' => $refused,
		);
	}

	/**
	 * One multi-row INSERT; on a unique-index clash, check again once, then give up as 'busy'.
	 *
	 * @param int                                    $product_id    The product.
	 * @param int                                    $order_id      The order.
	 * @param int                                    $order_item_id The line.
	 * @param list<array{serial:string, key:string}> $items         Serials to store.
	 * @param list<array<string,mixed>>              $refused       Refusals so far; added to.
	 * @return list<array{id:int, serial:string}>
	 */
	private function write( int $product_id, int $order_id, int $order_item_id, array $items, array &$refused ): array {
		$result = 'clash';
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$result = $this->insert_rows( $product_id, $order_id, $order_item_id, $items );
			if ( is_array( $result ) ) {
				return $result;
			}
			if ( 'db_error' === $result ) {
				break;
			}
			$checked = $this->classify( $product_id, $order_item_id, $items );
			$refused = array_merge( $refused, $checked['refused'] );
			$items   = $checked['ok'];
			if ( ! $items ) {
				return array();
			}
		}
		$reason = 'db_error' === $result ? 'db_error' : 'busy';
		foreach ( $items as $item ) {
			$refused[] = $this->refusal( $item, $reason );
		}
		return array();
	}

	/**
	 * Run the INSERT.
	 *
	 * @param int                                    $product_id    The product.
	 * @param int                                    $order_id      The order.
	 * @param int                                    $order_item_id The line.
	 * @param list<array{serial:string, key:string}> $items         Serials.
	 * @return list<array{id:int, serial:string}>|string The stored rows, 'clash' or 'db_error'.
	 */
	private function insert_rows( int $product_id, int $order_id, int $order_item_id, array $items ) {
		global $wpdb;
		$table = Table::name();
		$now   = current_time( 'mysql', true );
		$one   = '(%s,%s,%s,%d,%d,%d,\'shipped\',%s,%s)';
		$args  = array();
		foreach ( $items as $item ) {
			array_push( $args, $item['serial'], $item['key'], $item['key'], $product_id, $order_id, $order_item_id, $now, $now );
		}
		$sql = "INSERT INTO {$table} (serial, serial_key, active_key, product_id, order_id, order_item_id, status, created_gmt, status_gmt) VALUES "
			. implode( ',', array_fill( 0, count( $items ), $one ) );

		$quiet = $wpdb->suppress_errors( true );
		$done  = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		$error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $quiet );
		if ( false === $done ) {
			return false !== stripos( $error, 'duplicate' ) ? 'clash' : 'db_error';
		}

		$first  = (int) $wpdb->insert_id;
		$stored = array();
		foreach ( $items as $i => $item ) {
			$stored[] = array(
				'id'     => $first + $i,
				'serial' => $item['serial'],
			);
		}
		return $stored;
	}

	/**
	 * A serial_key's other shipped row for the same product, as a refusal; null when there is none.
	 *
	 * @param array<string,mixed> $row The row being set to shipped.
	 * @return array{reason:string, order_id:int|null}|null
	 */
	private function other_shipped( array $row ): ?array {
		global $wpdb;
		$table = Table::name();
		$other = $wpdb->get_row(
			$wpdb->prepare( "SELECT order_id FROM {$table} WHERE product_id = %d AND active_key = %s AND id <> %d LIMIT 1", (int) $row['product_id'], $row['serial_key'], (int) $row['id'] ),
			ARRAY_A
		);
		if ( ! is_array( $other ) ) {
			return null;
		}
		return array(
			'reason'   => 'duplicate',
			'order_id' => null === $other['order_id'] ? null : (int) $other['order_id'],
		);
	}

	/**
	 * Mark shipped rows returned where a column matches.
	 *
	 * @param string $column 'order_id' or 'order_item_id' (never user input).
	 * @param int    $value  The id.
	 * @return int|false
	 */
	private function mark_returned_where( string $column, int $value ) {
		global $wpdb;
		$table = Table::name();
		return $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'returned', active_key = NULL, status_gmt = %s WHERE {$column} = %d AND status = 'shipped'", current_time( 'mysql', true ), $value ) );
	}

	/**
	 * Null the order link where a column matches.
	 *
	 * @param string $column 'order_id' or 'order_item_id' (never user input).
	 * @param int    $value  The id.
	 * @return int|false
	 */
	private function unlink_where( string $column, int $value ) {
		global $wpdb;
		$table = Table::name();
		return $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET order_id = NULL, order_item_id = NULL WHERE {$column} = %d", $value ) );
	}

	/**
	 * Whether the table holds any row at all (one indexed read), for the screen's empty state.
	 */
	public function has_rows(): bool {
		global $wpdb;
		$table = Table::name();
		return null !== $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" );
	}

	/**
	 * Positive, unique integer ids.
	 *
	 * @param int[] $ids Ids.
	 * @return list<int>
	 */
	private function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * Count every row, for the cap.
	 */
	private function count_rows(): int {
		global $wpdb;
		$table = Table::name();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * A refusal entry.
	 *
	 * @param array{serial:string, key:string} $item     The serial.
	 * @param string                           $reason   Why.
	 * @param int|null|false                   $order_id For duplicates; false leaves it out.
	 * @return array<string,mixed>
	 */
	private function refusal( array $item, string $reason, $order_id = false ): array {
		$out = array(
			'serial' => $item['serial'],
			'reason' => $reason,
		);
		if ( false !== $order_id ) {
			$out['order_id'] = $order_id;
		}
		return $out;
	}
}
