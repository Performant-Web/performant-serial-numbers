import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';

// The supplier import's main flow (SPEC F12): a file of 300 rows over 40 orders, the preview, Save, the refused rows.
test.describe( 'Supplier import', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
	} );

	test( 'preview, save and copy out the refused rows', async ( { admin, page, requestUtils } ) => {
		test.setTimeout( 240000 );
		const stamp = Date.now();
		const products: Record< number, any > = {};
		const makeOrder = async ( index: number, quantity: number ) => {
			products[ index ] ??= await requestUtils.rest( {
				method: 'POST',
				path: '/wc/v3/products',
				data: { name: `Import ${ stamp } ${ index }`, sku: `IM-${ stamp }-${ index }`, regular_price: '10' },
			} );
			const product = products[ index ];
			const order = await requestUtils.rest( {
				method: 'POST',
				path: '/wc/v3/orders',
				data: { status: 'processing', line_items: [ { product_id: product.id, quantity } ] },
			} );
			return { number: String( order.number ), sku: `IM-${ stamp }-${ index }`, item: order.line_items[ 0 ].id as number };
		};

		const file: string[] = [ 'Order,SKU,Serial' ];
		const lines: number[] = [];
		for ( let i = 0; i < 37; i++ ) {
			const quantity = i === 36 ? 7 : 8;
			const made = await makeOrder( i, quantity );
			lines.push( made.item );
			for ( let n = 0; n < quantity; n++ ) {
				file.push( `${ made.number },${ made.sku },SN-${ stamp }-${ i }-${ n }` );
			}
		}
		const over = await makeOrder( 100, 1 );
		lines.push( over.item );
		file.push( `${ over.number },${ over.sku },SN-${ stamp }-over-a`, `${ over.number },${ over.sku },SN-${ stamp }-over-b` );
		file.push( `99999999,NOPE,SN-${ stamp }-unknown` );
		file.push( `${ over.number },NOT-ON-ORDER,SN-${ stamp }-wrong-sku` );

		const shipped = await makeOrder( 101, 1 );
		const target = await makeOrder( 101, 1 );
		lines.push( target.item );
		const duplicate = `DUP-${ stamp }`;
		await requestUtils.rest( {
			method: 'POST',
			path: `/performant-serial/v1/items/${ shipped.item }/serials`,
			data: { serials: [ duplicate ] },
		} );
		file.push( `${ target.number },${ target.sku },${ duplicate }` );
		expect( file.length - 1 ).toBe( 300 );

		const requests: { url: string; body: string }[] = [];
		page.on( 'request', ( request ) => requests.push( { url: request.url(), body: request.postData() ?? '' } ) );

		await admin.visitAdminPage( 'admin.php', 'page=perfserial' );
		await page.getByRole( 'link', { name: "Import a supplier's file" } ).click();
		// Only what the import itself sends counts: the admin page's own loads are not ours.
		requests.length = 0;
		await page.locator( '#perfserial-import-file' ).setInputFiles( {
			name: 'supplier.csv',
			mimeType: 'text/csv',
			buffer: Buffer.from( file.join( '\n' ) ),
		} );

		await expect( page.locator( '#perfserial-import-message' ) ).toHaveText( '297 rows ready, 3 refused.' );
		await expect( page.locator( '#perfserial-import-preview tbody tr' ) ).toHaveCount( 300 );
		const row = ( text: string ) => page.locator( '#perfserial-import-preview tbody tr', { hasText: text } );
		await expect( row( `SN-${ stamp }-unknown` ) ).toContainText( 'Refused: No order #99999999' );
		await expect( row( `SN-${ stamp }-wrong-sku` ) ).toContainText( 'Refused: SKU NOT-ON-ORDER is not a line of order' );
		await expect( row( `SN-${ stamp }-over-b` ) ).toContainText( "Refused: more than the line's quantity (1)" );
		await expect( row( `SN-${ stamp }-0-0` ) ).toContainText( 'Ready' );

		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '#perfserial-import-message' ) ).toContainText( '296 rows saved.', { timeout: 120000 } );
		await expect( row( duplicate ) ).toContainText( `Refused: Already shipped on order #${ shipped.number }` );

		const refused = ( await page.locator( '#perfserial-import-refused' ).inputValue() ).split( '\n' );
		expect( refused ).toHaveLength( 4 );
		expect( refused ).toContain( `99999999,NOPE,SN-${ stamp }-unknown,No order #99999999` );
		expect( refused.some( ( r ) => r.startsWith( `${ target.number },${ target.sku },${ duplicate },Already shipped on order #${ shipped.number }` ) ) ).toBe( true );

		let entered = 0;
		for ( const item of lines ) {
			const list = await requestUtils.rest( { path: `/performant-serial/v1/items/${ item }/serials` } );
			entered += list.entered;
		}
		expect( entered ).toBe( 296 );

		const origin = new URL( page.url() ).origin;
		for ( const request of requests ) {
			expect( request.url.startsWith( origin ) || request.url.startsWith( 'data:' ) ).toBe( true );
			expect( request.body ).not.toContain( 'Order,SKU,Serial' );
		}
	} );
} );
