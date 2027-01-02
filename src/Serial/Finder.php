<?php
/**
 * The serials table's reads.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Serial;

/**
 * Repository's helper: every read of `{prefix}perfserial_serials` that Repository::find_by_line(), search(),
 * find_by_key(), count_by_order(), order_counts(), get(), has_rows() and count_rows() answer. Our table only;
 * every query with a value is prepared (SPEC §9 component 2).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnsupportedPlaceholder -- Our own table; queries are prepared with a placeholder per value.
 */
final class Finder {

	/**
	 * One serial's rows on a line, 25 a page in entry order.
	 *
	 * @param int $order_item_id The order line.
	 * @param int $page          1-based page.
	 * @return array{rows: array<int,array<string,mixed>>, total: int}
	 */
	public function find_by_line( int $order_item_id, int $page ): array {
		global $wpdb;
		$table  = esc_sql( Table::name() );
		$offset = max( 0, $page - 1 ) * Repository::PER_PAGE;
		$total  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_item_id = %d", $order_item_id ) );
		$rows   = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE order_item_id = %d ORDER BY id ASC LIMIT %d OFFSET %d", $order_item_id, Repository::PER_PAGE, $offset ),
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
		$table  = esc_sql( Table::name() );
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

		list( $where, $args ) = $this->search_where( $key, $prefix, $status );

		$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args ) );
		if ( null === $total ) {
			return $out;
		}
		$offset = max( 0, $page - 1 ) * Repository::PER_PAGE;
		// The page's ids come from the index alone (serial_key, id and status are all in it), then the 25 rows by
		// primary key. Sorting whole rows made MySQL 8 scan the table when a short term matched most of it (#134).
		// STRAIGHT_JOIN and FORCE INDEX read the page first, then each row by primary key, however small the table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT STRAIGHT_JOIN {$table}.* FROM (
					SELECT id, ( serial_key = %s ) AS exact FROM {$table} WHERE {$where}
					ORDER BY exact DESC, serial_key ASC, id ASC LIMIT %d OFFSET %d
				) AS page INNER JOIN {$table} FORCE INDEX (PRIMARY) ON {$table}.id = page.id ORDER BY page.exact DESC, {$table}.serial_key ASC, {$table}.id ASC",
				array_merge( array( $key ), $args, array( Repository::PER_PAGE, $offset ) )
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
	 * The WHERE clause and its arguments shared by search() and export_batch().
	 *
	 * @param string $key    The comparison key.
	 * @param bool   $prefix Begins-with (true) or exact.
	 * @param string $status '', 'shipped' or 'returned'.
	 * @return array{0: string, 1: array<int,mixed>}
	 */
	private function search_where( string $key, bool $prefix, string $status ): array {
		global $wpdb;
		$where = $prefix ? 'serial_key LIKE %s' : 'serial_key = %s';
		$args  = array( $prefix ? $wpdb->esc_like( $key ) . '%' : $key );
		return $this->with_status( $where, $args, $status );
	}

	/**
	 * Adds the status filter for 'shipped' or 'returned'; any other status matches every row.
	 *
	 * @param string           $where  The clause so far.
	 * @param array<int,mixed> $args   Its arguments.
	 * @param string           $status The status filter.
	 * @return array{0: string, 1: array<int,mixed>}
	 */
	private function with_status( string $where, array $args, string $status ): array {
		if ( in_array( $status, array( 'shipped', 'returned' ), true ) ) {
			$where .= ' AND status = %s';
			$args[] = $status;
		}
		return array( $where, $args );
	}

	/**
	 * Range (F11): one product's rows whose key is between two keys, inclusive, 25 a page in key then id order.
	 * Missing or reversed ends return an error and run no query, so the screen can ask again.
	 *
	 * @param int    $product_id The product (stored product or variation id).
	 * @param string $from       The lower end as typed.
	 * @param string $to         The upper end as typed.
	 * @param string $status     '', 'shipped' or 'returned'.
	 * @param int    $page       1-based page.
	 * @return array{from_key: string, to_key: string, error: ''|'missing'|'reversed', rows: list<array<string,mixed>>, total: int}
	 */
	public function range( int $product_id, string $from, string $to, string $status = '', int $page = 1 ): array {
		global $wpdb;
		$bounds = $this->range_bounds( $product_id, $from, $to );
		if ( '' !== $bounds['error'] ) {
			return array_merge(
				$bounds,
				array(
					'rows'  => array(),
					'total' => 0,
				)
			);
		}
		$table                = esc_sql( Table::name() );
		list( $where, $args ) = $this->range_where( $bounds['from_key'], $bounds['to_key'], $product_id, $status );
		$total                = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $args ) );
		$offset               = max( 0, $page - 1 ) * Repository::PER_PAGE;
		/**
		 * The page, or null when the query fails.
		 *
		 * @var list<array<string,mixed>>|null $rows
		 */
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} ORDER BY serial_key ASC, id ASC LIMIT %d OFFSET %d",
				array_merge( $args, array( Repository::PER_PAGE, $offset ) )
			),
			ARRAY_A
		);
		return array_merge(
			$bounds,
			array(
				'rows'  => is_array( $rows ) ? $rows : array(),
				'total' => $total,
			)
		);
	}

	/**
	 * The next batch of a range for the CSV export (F11 and F10): keyset after (serial_key, id), no OFFSET.
	 *
	 * @param int    $product_id The product.
	 * @param string $from       The lower end as typed.
	 * @param string $to         The upper end as typed.
	 * @param string $status     '', 'shipped' or 'returned'.
	 * @param string $after_key  Last serial_key already read ('' to start).
	 * @param int    $after_id   Last id already read.
	 * @param int    $limit      Batch size.
	 * @return list<array<string,mixed>>
	 */
	public function range_batch( int $product_id, string $from, string $to, string $status, string $after_key, int $after_id, int $limit ): array {
		global $wpdb;
		$bounds = $this->range_bounds( $product_id, $from, $to );
		if ( '' !== $bounds['error'] ) {
			return array();
		}
		$table                = esc_sql( Table::name() );
		list( $where, $args ) = $this->range_where( $bounds['from_key'], $bounds['to_key'], $product_id, $status );
		$args                 = array_merge( $args, array( $after_key, $after_key, $after_id, $limit ) );
		$rows                 = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} AND ( serial_key > %s OR ( serial_key = %s AND id > %d ) ) ORDER BY serial_key ASC, id ASC LIMIT %d",
				$args
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * The comparison keys of a range, and why it cannot run ('missing' or 'reversed', or '' when it can).
	 *
	 * @param int    $product_id The product.
	 * @param string $from       The lower end as typed.
	 * @param string $to         The upper end as typed.
	 * @return array{from_key: string, to_key: string, error: ''|'missing'|'reversed'}
	 */
	private function range_bounds( int $product_id, string $from, string $to ): array {
		$from_key = Key::of( $from );
		$to_key   = Key::of( $to );
		$error    = '';
		if ( $product_id <= 0 || '' === $from_key || '' === $to_key ) {
			$error = 'missing';
		} elseif ( strcmp( $from_key, $to_key ) > 0 ) {
			$error = 'reversed';
		}
		return array(
			'from_key' => $from_key,
			'to_key'   => $to_key,
			'error'    => $error,
		);
	}

	/**
	 * The WHERE clause and arguments for a range: our key index first (serial_key, product_id).
	 *
	 * @param string $from_key   The lower key.
	 * @param string $to_key     The upper key.
	 * @param int    $product_id The product.
	 * @param string $status     '', 'shipped' or 'returned'.
	 * @return array{0: string, 1: array<int,mixed>}
	 */
	private function range_where( string $from_key, string $to_key, int $product_id, string $status ): array {
		return $this->with_status(
			'product_id = %d AND serial_key BETWEEN %s AND %s',
			array( $product_id, $from_key, $to_key ),
			$status
		);
	}

	/**
	 * The next batch of a search for the CSV export (F10): keyset after (serial_key, id), no OFFSET.
	 *
	 * @param string $term     What the owner typed.
	 * @param string $status   '', 'shipped' or 'returned'.
	 * @param string $after_key Last serial_key already read ('' to start).
	 * @param int    $after_id  Last id already read.
	 * @param int    $limit     Batch size.
	 * @return list<array<string,mixed>>
	 */
	public function export_batch( string $term, string $status, string $after_key, int $after_id, int $limit ): array {
		global $wpdb;
		$table = esc_sql( Table::name() );
		$key   = Key::of( $term );
		if ( '' === $key ) {
			return array();
		}
		list( $where, $args ) = $this->search_where( $key, mb_strlen( $key ) >= 3, $status );
		$args                 = array_merge( $args, array( $after_key, $after_key, $after_id, $limit ) );
		$rows                 = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} AND ( serial_key > %s OR ( serial_key = %s AND id > %d ) ) ORDER BY serial_key ASC, id ASC LIMIT %d",
				$args
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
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
		$table = esc_sql( Table::name() );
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
		$table = esc_sql( Table::name() );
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
	 * One row, or null.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;
		$table = esc_sql( Table::name() );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether the table holds any row at all (one indexed read), for the screen's empty state.
	 */
	public function has_rows(): bool {
		global $wpdb;
		$table = esc_sql( Table::name() );
		return null !== $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" );
	}

	/**
	 * Count every row, for the cap.
	 */
	public function count_rows(): int {
		global $wpdb;
		$table = esc_sql( Table::name() );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}
}
