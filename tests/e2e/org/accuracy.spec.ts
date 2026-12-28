import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from '../utils/main-flow';
import { testsCli } from '../utils/debug-log';

/**
 * Accuracy (QUALITY §9.2, #88): build a known state, then compare what each screen claims with its source of
 * truth: the serials table read with WP-CLI, and WooCommerce's order API for order numbers, quantities and
 * product names. The known state: order A, one line of 2 units with 2 serials; order B, one line of 1 unit
 * with 1 serial, marked returned. Both orders stay processing, so no line counts as short and the header is green.
 */

type Row = { id: number; serial: string; status: string; order_id: number; order_item_id: number; product: string; order_number: string };
type Truth = {
	rows: Row[];
	table_total: number;
	by_status: Record< string, number >;
	version: string;
	quantities: Record< string, number >;
	edit_urls: Record< string, string >;
};

/** Run PHP through `wp eval` on the site under test; the code travels base64-encoded, so no quoting can break it. */
function wpEval< T >( php: string ): T {
	const encoded = Buffer.from( php ).toString( 'base64' );
	return JSON.parse( testsCli( `wp eval "$(echo ${ encoded } | base64 -d)"` ) ) as T;
}

/**
 * The source of truth. The serials table is read here with SQL only to build the expectation (the plugin
 * itself never reads WooCommerce's order tables); order facts come from wc_get_order and wc_get_product.
 */
function truth( prefix: string, orderIds: number[] ): Truth {
	return wpEval< Truth >( `
		global $wpdb;
		$table = $wpdb->prefix . "perfserial_serials";
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, serial, status, order_id, order_item_id, product_id FROM {$table} WHERE serial LIKE %s ORDER BY id", $wpdb->esc_like( "${ prefix }" ) . "%" ), ARRAY_A );
		$out   = array( "rows" => array(), "quantities" => array(), "edit_urls" => array() );
		foreach ( $rows as $row ) {
			$out["rows"][] = array(
				"id"            => (int) $row["id"],
				"serial"        => $row["serial"],
				"status"        => $row["status"],
				"order_id"      => (int) $row["order_id"],
				"order_item_id" => (int) $row["order_item_id"],
				"product"       => wc_get_product( (int) $row["product_id"] )->get_name(),
				"order_number"  => wc_get_order( (int) $row["order_id"] )->get_order_number(),
			);
		}
		foreach ( array( ${ orderIds.join( ', ' ) } ) as $order_id ) {
			$order = wc_get_order( $order_id );
			$out["edit_urls"][ $order_id ] = $order->get_edit_order_url();
			foreach ( $order->get_items() as $item_id => $item ) {
				$out["quantities"][ $item_id ] = (int) $item->get_quantity();
			}
		}
		$out["table_total"] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$out["by_status"]   = array( "shipped" => 0, "returned" => 0 );
		foreach ( $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status", ARRAY_A ) as $group ) {
			$out["by_status"][ $group["status"] ] = (int) $group["n"];
		}
		$out["version"] = (string) get_option( "perfserial_db_version", "" );
		echo wp_json_encode( $out );
	` );
}

/** What the privacy exporter hands WordPress for one email address: one name => value map per item. */
function exported( email: string ): Record< string, string >[] {
	return wpEval< Record< string, string >[] >( `
		$exporters = apply_filters( "wp_privacy_personal_data_exporters", array() );
		$result    = call_user_func( $exporters["performant-serial-numbers"]["callback"], "${ email }", 1 );
		echo wp_json_encode( array_map( static fn( $item ) => array_column( $item["data"], "value", "name" ), $result["data"] ) );
	` );
}

const label = ( status: string ) => ( status === 'returned' ? 'Returned' : 'Shipped' );

test.describe( 'Accuracy: each screen matches its source of truth', () => {
	const stamp = Date.now();
	const prefix = `ACC${ stamp }`;
	const email = `accuracy-${ stamp }@example.com`;
	const orderIds: number[] = [];
	let expected: Truth;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		const product = ( name: string ) =>
			requestUtils.rest( { method: 'POST', path: '/wc/v3/products', data: { name, sku: `${ name.replace( / /g, '-' ) }-${ stamp }`, regular_price: '10' } } );
		const order = ( productId: number, quantity: number ) =>
			requestUtils.rest( {
				method: 'POST',
				path: '/wc/v3/orders',
				data: { status: 'processing', billing: { email }, line_items: [ { product_id: productId, quantity } ] },
			} );
		const enter = ( itemId: number, serials: string[] ) =>
			requestUtils.rest( { method: 'POST', path: `/performant-serial/v1/items/${ itemId }/serials`, data: { serials } } );

		const widget = await product( `Accuracy Widget ${ stamp }` );
		const gadget = await product( `Accuracy Gadget ${ stamp }` );
		const orderA = await order( widget.id, 2 );
		const orderB = await order( gadget.id, 1 );
		orderIds.push( orderA.id, orderB.id );
		await enter( orderA.line_items[ 0 ].id, [ `${ prefix }A1`, `${ prefix }A2` ] );
		await enter( orderB.line_items[ 0 ].id, [ `${ prefix }B1` ] );

		const returned = truth( prefix, orderIds ).rows.find( ( row ) => row.serial === `${ prefix }B1` );
		await requestUtils.rest( { method: 'PATCH', path: `/performant-serial/v1/serials/${ returned!.id }`, data: { status: 'returned' } } );

		// The header caches its short-lines count for an hour; start from what the site holds now.
		testsCli( 'wp transient delete perfserial_short_lines >/dev/null 2>&1 || true' );
		expected = truth( prefix, orderIds );
		// The known state itself: if this is wrong, the fixtures failed, not a screen.
		expect( expected.rows.map( ( row ) => `${ row.serial.slice( prefix.length ) } ${ row.status }` ) ).toEqual( [ 'A1 shipped', 'A2 shipped', 'B1 returned' ] );
		expect( [ expected.quantities[ orderA.line_items[ 0 ].id ], expected.quantities[ orderB.line_items[ 0 ].id ] ] ).toEqual( [ 2, 1 ] );
	} );

	test( 'search results: the total and each row', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', `page=perfserial&s=${ prefix }` );
		await expect( page.locator( '.tablenav.top .displaying-num' ) ).toHaveText( `${ expected.rows.length } items` );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( expected.rows.length );
		for ( const row of expected.rows ) {
			const tr = page.locator( 'table.wp-list-table tbody tr', { has: page.locator( '.column-serial', { hasText: row.serial } ) } );
			await expect( tr.locator( 'td.column-status' ), row.serial ).toHaveText( label( row.status ) );
			await expect( tr.locator( 'td.column-product' ), row.serial ).toHaveText( row.product );
			await expect( tr.locator( 'td.column-order' ), row.serial ).toHaveText( `#${ row.order_number }` );
		}
	} );

	test( 'Order serials box: "n of m entered" per line', async ( { page } ) => {
		for ( const orderId of orderIds ) {
			await page.goto( expected.edit_urls[ orderId ] );
			for ( const [ itemId, quantity ] of Object.entries( expected.quantities ) ) {
				const lineRows = expected.rows.filter( ( row ) => String( row.order_id ) === String( orderId ) && String( row.order_item_id ) === itemId );
				if ( ! lineRows.length ) {
					continue;
				}
				const shipped = lineRows.filter( ( row ) => row.status === 'shipped' ).length;
				await expect( page.locator( `#perfserial-serials .perfserial-count[data-item-id="${ itemId }"]` ) ).toHaveText( `${ shipped } of ${ quantity } entered` );
			}
		}
	} );

	test( 'status header: green, with the table\'s totals', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfserial' );
		const header = page.locator( '.wrap .notice.inline' ).first();
		await expect( header ).toHaveClass( /notice-success/ );
		await expect( header ).toHaveText( 'Recording serial numbers.' );
		const { shipped, returned } = expected.by_status;
		await expect( page.locator( '.wrap p', { hasText: /^Total / } ) ).toContainText(
			`Total ${ expected.table_total }, shipped ${ shipped }, returned ${ returned },`
		);
	} );

	test( 'Site Health: the table test passes and Info matches', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'site-health.php' );
		await expect( page.locator( '#health-check-issues-good' ) ).toContainText( 'The serial numbers table is ready' );
		await expect( page.locator( '#health-check-issues-critical' ) ).not.toContainText( 'serial numbers table' );

		await admin.visitAdminPage( 'site-health.php', 'tab=debug' );
		const section = page.locator( '#health-check-accordion-block-performant-serial-numbers' );
		await expect( section.locator( 'tr', { hasText: 'Row count' } ).locator( 'td' ).last() ).toHaveText( String( expected.table_total ) );
		await expect( section.locator( 'tr', { hasText: 'Table version stored' } ).locator( 'td' ).last() ).toHaveText( expected.version );
	} );

	test( 'Diagnostics: row count and table version', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=perfserial' );
		const text = await page.locator( '#perfserial-diagnostics' ).inputValue();
		expect( text ).toContain( `\nRow count: ${ expected.table_total }\n` );
		expect( text ).toContain( `\nTable version stored: ${ expected.version }\n` );
	} );

	test( 'privacy export: product, order number and status per row', async () => {
		const items = exported( email );
		expect( items ).toHaveLength( expected.rows.length );
		for ( const row of expected.rows ) {
			expect( items ).toContainEqual( { Serial: row.serial, Product: row.product, Order: row.order_number, Status: label( row.status ) } );
		}
	} );
} );
