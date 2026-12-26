import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';

// The entry panel's main flow (SPEC §9 #6, F1, F4): paste, save, refused list, Mark returned, Remove, escaping.
test.describe( 'Entry panel', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
	} );

	async function makeProduct( requestUtils: any, sku: string ) {
		return requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/products',
			data: { name: `Widget ${ sku }`, sku, regular_price: '10' },
		} );
	}

	async function makeOrder( requestUtils: any, product: any, qty: number ) {
		return requestUtils.rest( {
			method: 'POST',
			path: '/wc/v3/orders',
			data: { status: 'processing', line_items: [ { product_id: product.id, quantity: qty } ] },
		} );
	}

	test( 'paste, save, refuse, mark returned, remove', async ( { admin, page, requestUtils } ) => {
		const stamp = Date.now();
		const product = await makeProduct( requestUtils, `E-${ stamp }` );
		const other = await makeOrder( requestUtils, product, 1 );
		const order = await makeOrder( requestUtils, product, 200 );

		// Put a serial on the other order so the panel's refusal has something to find.
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ other.id }` );
		await page.getByRole( 'button', { name: 'Enter serials' } ).click();
		await page.getByLabel( 'Serial numbers, one per line' ).fill( `TAKEN-${ stamp }` );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.perfserial-count' ) ).toHaveText( '1 of 1 entered' );

		page.on( 'dialog', ( dialog ) => {
			if ( dialog.type() === 'alert' ) {
				throw new Error( 'An alert opened: ' + dialog.message() );
			}
			void dialog.accept();
		} );

		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ order.id }` );
		await page.getByRole( 'button', { name: 'Enter serials' } ).click();
		const box = page.getByLabel( 'Serial numbers, one per line' );
		await expect( box ).toBeFocused();

		const serials = Array.from( { length: 200 }, ( _, i ) => `S-${ stamp }-${ i }` );
		await box.fill( serials.join( '\n' ) );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.perfserial-count' ) ).toHaveText( '200 of 200 entered' );

		// Remove one to make room, then try a taken serial and a repeated one.
		await page.getByRole( 'button', { name: 'Remove' } ).first().click();
		await expect( page.locator( '.perfserial-count' ) ).toHaveText( '199 of 200 entered' );

		await box.fill( `TAKEN-${ stamp }\nNEW-${ stamp }\nNEW-${ stamp }` );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.perfserial-refused' ) ).toContainText( 'Already shipped on order #' );
		await expect( page.locator( '.perfserial-refused' ) ).toContainText( 'repeated in this list' );
		await expect( box ).toHaveValue( new RegExp( `TAKEN-${ stamp }` ) );

		// Mark returned changes the row.
		await page.getByRole( 'button', { name: 'Mark returned' } ).first().click();
		await expect( page.getByRole( 'button', { name: 'Mark shipped' } ) ).toHaveCount( 1 );

		// Markup in a serial is text, in the list.
		const xss = await makeOrder( requestUtils, product, 1 );
		await admin.visitAdminPage( 'admin.php', `page=wc-orders&action=edit&id=${ xss.id }` );
		await page.getByRole( 'button', { name: 'Enter serials' } ).click();
		await page.getByLabel( 'Serial numbers, one per line' ).fill( '<img src=x onerror=alert(1)>' );
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.locator( '.perfserial-list' ) ).toContainText( '<img src=x onerror=alert(1)>' );
		await expect( page.locator( '.perfserial-panel img' ) ).toHaveCount( 0 );
	} );
} );
