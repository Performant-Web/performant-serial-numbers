import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';

// CSV import for one order line (SPEC F2, §13): the read function case by case, then the panel.
test.describe( 'CSV import', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
	} );

	async function openPanel( admin: any, page: any, requestUtils: any, qty: number ) {
		const product = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: `CSV ${ Date.now() }`, sku: `C-${ Date.now() }`, regular_price: '10' },
		} );
		const order = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: { status: 'processing', line_items: [ { product_id: product.id, quantity: qty } ] },
		} );
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ order.id }` );
		await page.getByRole( 'button', { name: 'Enter serials' } ).click();
	}

	test( 'perfserialReadCsv cases', async ( { admin, page, requestUtils } ) => {
		await openPanel( admin, page, requestUtils, 1 );
		const read = ( text: string ) => page.evaluate( ( t: string ) => ( window as any ).perfserialReadCsv( t ), text );

		const rows = Array.from( { length: 50 }, ( _, i ) => `A${ i }` );
		expect( await read( [ 'Serial', ...rows ].join( '\n' ) ) ).toEqual( { serials: rows } );
		expect( await read( rows.join( '\n' ) ) ).toEqual( { serials: rows } );
		expect( await read( '﻿serial;note\r\n"a,b";x\r\n"q""r";y\r\n' ) ).toEqual( { serials: [ 'a,b', 'q"r' ] } );
		expect( await read( '"a,b",1\r\n C ,2\r\n,3\r\n' ) ).toEqual( { serials: [ 'a,b', 'C' ] } );
		expect( await read( '=SUM(1)\nX' ) ).toEqual( { serials: [ '=SUM(1)', 'X' ] } );

		const big = Array.from( { length: 5001 }, ( _, i ) => `B${ i }` ).join( '\n' );
		expect( await read( big ) ).toEqual( { error: 'The file has more than 5,000 rows.' } );
		expect( await read( 'ab\u0000cd' ) ).toEqual( { error: 'This is not a CSV or text file.' } );

		// Supplier files (SPEC F12): order number, SKU, serial by position.
		const supplier = ( text: string ) => page.evaluate( ( t: string ) => ( window as any ).perfserialReadSupplierCsv( t ), text );
		const data = Array.from( { length: 300 }, ( _, i ) => `ORD-${ i },SKU-${ i },SN-${ i }` );
		const expected = ( lines: string[], first: number ) => lines.map( ( row, i ) => {
			const [ order, sku, serial ] = row.split( ',' );
			return { line: first + i, order, sku, serial };
		} );
		expect( await supplier( [ 'Order,SKU,Serial', ...data ].join( '\n' ) ) ).toEqual( { rows: expected( data, 2 ) } );
		expect( await supplier( data.join( '\n' ) ) ).toEqual( { rows: expected( data, 1 ) } );
		expect( await supplier( '﻿Order;SKU;Serial\r\n"A;1";"S K U";"q""r"\r\n' ) ).toEqual( {
			rows: [ { line: 2, order: 'A;1', sku: 'S K U', serial: 'q"r' } ],
		} );
		expect( await supplier( '=1+1,-2,@x\n' ) ).toEqual( { rows: [ { line: 1, order: '=1+1', sku: '-2', serial: '@x' } ] } );
		expect( await supplier( 'A,B,\n,,\nX,Y,Z' ) ).toEqual( {
			rows: [ { line: 1, order: 'A', sku: 'B', serial: '' }, { line: 3, order: 'X', sku: 'Y', serial: 'Z' } ],
		} );
		const bigSupplier = Array.from( { length: 5001 }, ( _, i ) => `O${ i },S${ i },N${ i }` ).join( '\n' );
		expect( await supplier( bigSupplier ) ).toEqual( { error: 'The file has more than 5,000 rows.' } );
		expect( await supplier( 'ab\u0000cd' ) ).toEqual( { error: 'This is not a CSV or text file.' } );
		expect( await supplier( 'Order,SKU,Serial\n' ) ).toEqual( { error: 'No serial numbers were found in this file.' } );
		expect( await supplier( '' ) ).toEqual( { error: 'No serial numbers were found in this file.' } );
	} );

	test( 'the panel imports, rejects, and never uploads', async ( { admin, page, requestUtils } ) => {
		const requests: string[] = [];
		page.on( 'request', ( request ) => {
			if ( request.method() === 'POST' ) {
				requests.push( request.postData() ?? '' );
			}
		} );
		await openPanel( admin, page, requestUtils, 50 );
		const box = page.getByLabel( 'Serial numbers, one per line' );
		const stamp = Date.now();
		const rows = Array.from( { length: 50 }, ( _, i ) => `CSV-${ stamp }-${ i }` );

		await page.getByLabel( 'Import CSV' ).setInputFiles( {
			name: 'serials.csv',
			mimeType: 'text/csv',
			buffer: Buffer.from( 'Serial\n' + rows.join( '\n' ) ),
		} );
		await expect( box ).toHaveValue( rows.join( '\n' ) );
		expect( requests.filter( ( body ) => body.includes( 'CSV-' + stamp ) ) ).toHaveLength( 0 );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.perfserial-count' ) ).toHaveText( '50 of 50 entered' );

		await box.fill( '' );
		await page.getByLabel( 'Import CSV' ).setInputFiles( {
			name: 'big.csv',
			mimeType: 'text/csv',
			buffer: Buffer.alloc( 1100 * 1024, 'a\n' ),
		} );
		await expect( page.locator( '.perfserial-status' ) ).toHaveText( 'The file is larger than 1 MB.' );
		await expect( box ).toHaveValue( '' );

		await page.getByLabel( 'Import CSV' ).setInputFiles( {
			name: 'image.csv',
			mimeType: 'text/csv',
			buffer: Buffer.from( [ 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0x00, 0x00, 0x00, 0x0d ] ),
		} );
		await expect( page.locator( '.perfserial-status' ) ).toHaveText( 'This is not a CSV or text file.' );
		await expect( box ).toHaveValue( '' );

		await box.fill( 'KEEP-1' );
		await page.getByLabel( 'Import CSV' ).setInputFiles( {
			name: 'header-only.csv',
			mimeType: 'text/csv',
			buffer: Buffer.from( 'Serial\n' ),
		} );
		await expect( page.locator( '.perfserial-status' ) ).toHaveText( 'No serial numbers found in this file.' );
		await expect( box ).toHaveValue( 'KEEP-1' );
	} );
} );
