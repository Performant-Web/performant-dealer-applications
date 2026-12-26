import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';
import { signedToken, formKey } from './utils/token';

// F1's main flow with JavaScript off: an error keeps the typed values, a valid submission says thanks.
test.use( { javaScriptEnabled: false } );

test( 'the form shows errors with typed values, then thanks', async ( { page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const created = await requestUtils.createPage( { title: 'Apply', content: '[perfda_form]', status: 'publish' } );
	// Scripts are off, so rewrite the served HTML: every render (the error reload too) carries a 10-second-old
	// signed token, above SpamGuard's 3-second minimum, with no sleep.
	await page.route( ( url ) => url.pathname === new URL( created.link ).pathname, async ( route ) => {
		const response = await route.fetch();
		const key = formKey(); // read after a render: the key is created on first use
		const body = ( await response.text() ).replace(
			/(name="perfda_t" value=")[^"]*(")/,
			`$1${ signedToken( 10, key ) }$2`
		);
		await route.fulfill( { response, body } );
	} );
	await page.goto( created.link );

	await page.getByLabel( 'Company' ).fill( 'Kept Co' );
	await page.getByLabel( 'Name' ).fill( '   ' ); // blank once trimmed; the browser's own required check passes
	await page.getByLabel( 'Email' ).fill( `e2e-${ Date.now() }@example.com` );
	await page.getByRole( 'button', { name: 'Apply' } ).click();
	await expect( page.getByText( 'Enter your name.' ) ).toBeVisible();
	await expect( page.getByLabel( 'Company' ) ).toHaveValue( 'Kept Co' );

	await page.getByLabel( 'Name' ).fill( 'Ann Dealer' );
	await page.getByRole( 'button', { name: 'Apply' } ).click();
	await expect( page.getByText( /Thanks\. We'll email you/ ) ).toBeVisible();
} );
