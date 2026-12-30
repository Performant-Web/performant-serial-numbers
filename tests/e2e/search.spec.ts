import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';

// The search screen's main flow (SPEC §9 #11, F5): enter a serial through the REST route, find it by its first 3 characters.
test.describe( 'Search screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
	} );

	test( 'find a serial by its first 3 characters and open its order', async ( { admin, page, requestUtils } ) => {
		const stamp = Date.now();
		const product = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: `Widget ${ stamp }`, sku: `SR-${ stamp }`, regular_price: '10' },
		} );
		const order = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: { status: 'processing', line_items: [ { product_id: product.id, quantity: 1 } ] },
		} );
		const serial = `ZQX-${ stamp }`;
		await requestUtils.rest( {
			method: 'POST',
			path: `/performant-serial/v1/items/${ order.line_items[ 0 ].id }/serials`,
			data: { serials: [ serial ] },
		} );

		await admin.visitAdminPage( 'admin.php', 'page=perfserial' );
		await page.getByRole( 'searchbox' ).fill( 'zqx' );
		await page.getByRole( 'button', { name: 'Search' } ).click();

		const row = page.locator( 'table.wp-list-table tbody tr', { hasText: serial } );
		await expect( row ).toBeVisible();
		await expect( row ).toContainText( 'Shipped' );
		await expect( row.getByRole( 'link', { name: `#${ order.number }` } ) ).toHaveAttribute( 'href', /wc-orders|post=/ );
	} );

	test( 'recall a range of serials and download it', async ( { admin, page, requestUtils } ) => {
		const stamp = Date.now();
		const product = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: `Ranged ${ stamp }`, sku: `RG-${ stamp }`, regular_price: '10' },
		} );
		const order = await requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: { status: 'processing', line_items: [ { product_id: product.id, quantity: 3 } ] },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/performant-serial/v1/items/${ order.line_items[ 0 ].id }/serials`,
			data: { serials: [ `RA${ stamp }-1`, `RA${ stamp }-2`, `RA${ stamp }-3` ] },
		} );

		await admin.visitAdminPage( 'admin.php', 'page=perfserial' );
		await page.getByRole( 'link', { name: 'Range' } ).click();
		await page.locator( '.select2-selection' ).first().click();
		await page.locator( '.select2-search__field' ).fill( `RG-${ stamp }` );
		await page.locator( '.select2-results__option', { hasText: `Ranged ${ stamp }` } ).click();
		await page.locator( '#perfserial-from' ).fill( `RA${ stamp }-1` );
		await page.locator( '#perfserial-to' ).fill( `RA${ stamp }-2` );
		await page.getByRole( 'button', { name: 'Find range' } ).click();

		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 2 );
		const href = await page.getByRole( 'link', { name: 'Download CSV' } ).getAttribute( 'href' );
		const response = await page.request.get( href! );
		expect( response.headers()[ 'content-type' ] ).toContain( 'text/csv' );
		expect( response.headers()[ 'content-disposition' ] ).toContain( 'attachment' );
		const lines = ( await response.text() ).trim().split( '\n' );
		expect( lines.length - 1 ).toBe( 2 );
	} );
} );
