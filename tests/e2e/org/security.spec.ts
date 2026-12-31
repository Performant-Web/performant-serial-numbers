import type { APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. The PR that adds an entry point
// (a REST route, an admin-ajax or admin-post action) lists it here and adds its refusals: anonymous,
// a subscriber with their own valid nonce, and the administrator with a missing or wrong one.
// tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's own nonce for
// an action (`nonce_for`).
const REST: string[] = [
	'/performant-serial/v1',
	'/performant-serial/v1/items/(?P<item_id>\\d+)/serials',
	'/performant-serial/v1/serials/(?P<id>\\d+)',
	'/performant-serial/v1/import/lines',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfserial_export_csv', 'admin_post_perfserial_keep_data', 'admin_post_perfserial_repair' ];
// The admin-post actions, by name without the hook prefix.
const ACTIONS: string[] = [ 'perfserial_export_csv', 'perfserial_keep_data', 'perfserial_repair' ];

// Rest\SerialsController's five routes (the import lines route is F12), on ids that need no data: the permission check answers first.
const REST_CALLS: [ string, string ][] = [
	[ 'GET', '/performant-serial/v1/items/1/serials' ],
	[ 'POST', '/performant-serial/v1/items/1/serials' ],
	[ 'PATCH', '/performant-serial/v1/serials/1' ],
	[ 'DELETE', '/performant-serial/v1/serials/1' ],
	[ 'POST', '/performant-serial/v1/import/lines' ],
];

// A body every route accepts (the import route needs `rows`; WordPress checks arguments before permission).
const body = ( serial: string ) => ( { serials: [ serial ], status: 'returned', rows: [ { order: '1', sku: serial } ] } );

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

// The two options the admin-post actions write: the keep-data switch (SearchScreen) and the stored
// version, which Repair deletes (Header). The CSV download (CsvExport) writes nothing.
const options = () => ( {
	keepData: wpCli( 'option get perfserial_keep_data' ).trim(),
	version: wpCli( 'option get perfserial_db_version' ).trim(),
} );

async function probe( request: APIRequestContext, query = '' ): Promise< Probe > {
	const response = await request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe${ query }` );
	expect( response.status(), 'the security probe answers' ).toBe( 200 );
	return ( await response.json() ) as Probe;
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const found = await probe( page.request );
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'refuse anonymous users', async ( { playwright, baseURL } ) => {
		const anonymous = await playwright.request.newContext( { baseURL } );
		const before = options();
		for ( const [ method, path ] of REST_CALLS ) {
			const response = await anonymous.fetch( `/index.php?rest_route=${ path }`, { method, data: body( 'ANON-1' ) } );
			expect( [ 401, 403 ], `${ method } ${ path } as anonymous` ).toContain( response.status() );
		}
		for ( const action of ACTIONS ) {
			const response = await anonymous.post( '/wp-admin/admin-post.php', { form: { action, keep_data: '1' }, maxRedirects: 0 } );
			expect( response.status(), `admin-post ${ action } as anonymous` ).toBeGreaterThanOrEqual( 400 );
		}
		expect( options(), 'nothing changed' ).toEqual( before );
		await anonymous.dispose();
	} );

	test( 'refuse a subscriber with their own valid nonces', async ( { browser, baseURL, requestUtils } ) => {
		const stamp = Date.now();
		const password = `Pw-${ stamp }-aA1!`;
		const user = await requestUtils.createUser( { username: `sub${ stamp }`, email: `sub${ stamp }@example.com`, password, roles: [ 'subscriber' ] } );
		const context = await browser.newContext( { baseURL } );
		try {
			await submitLoginForm( await context.newPage(), `sub${ stamp }`, password );
			const before = options();
			const restNonce = ( await probe( context.request, '&nonce_for=wp_rest' ) ).nonce;
			for ( const [ method, path ] of REST_CALLS ) {
				const response = await context.request.fetch( `/index.php?rest_route=${ path }`, {
					method,
					headers: { 'X-WP-Nonce': restNonce },
					data: body( 'SUB-1' ),
				} );
				expect( response.status(), `${ method } ${ path } as a subscriber` ).toBe( 403 );
			}
			for ( const action of ACTIONS ) {
				const nonce = ( await probe( context.request, `&nonce_for=${ action }` ) ).nonce;
				const response = await context.request.post( '/wp-admin/admin-post.php', {
					form: { action, _wpnonce: nonce, keep_data: '1' },
					maxRedirects: 0,
				} );
				expect( response.status(), `admin-post ${ action } as a subscriber` ).toBe( 403 );
			}
			expect( options(), 'nothing changed' ).toEqual( before );
		} finally {
			await context.close();
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'refuse the administrator without a valid nonce', async ( { page } ) => {
		const before = options();
		for ( const action of ACTIONS ) {
			for ( const form of [ { action, keep_data: '1' }, { action, keep_data: '1', _wpnonce: 'wrong-nonce' } ] ) {
				const response = await page.request.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } );
				expect( response.status(), `admin-post ${ action } with ${ '_wpnonce' in form ? 'a wrong' : 'no' } nonce` ).toBe( 403 );
			}
		}
		const response = await page.request.fetch( '/index.php?rest_route=/performant-serial/v1/items/1/serials', { method: 'GET' } );
		expect( response.status(), 'REST without the nonce is treated as anonymous' ).toBeGreaterThanOrEqual( 401 );
		expect( options(), 'nothing changed' ).toEqual( before );
	} );
} );
