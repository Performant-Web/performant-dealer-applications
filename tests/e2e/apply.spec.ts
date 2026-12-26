import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';
import { signedToken, formKey } from './utils/token';

// F1's main flow with JavaScript off: an error keeps the typed values, a valid submission says thanks.
test.use( { javaScriptEnabled: false } );

test( 'the form shows errors with typed values, then thanks', async ( { page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const created = await requestUtils.createPage( { title: 'Apply', content: '[perfda_form]', status: 'publish' } );
	await page.goto( created.link );
	// Scripts are off, so swap the time token in the posted body: each submit carries a token signed 10
	// seconds ago, above SpamGuard's 3-second minimum, with no sleep. The key exists once the form has rendered.
	const key = formKey();
	await page.route( '**/admin-post.php', async ( route ) => {
		const body = new URLSearchParams( route.request().postData() ?? '' );
		body.set( 'perfda_t', signedToken( 10, key ) );
		await route.continue( { postData: body.toString() } );
	} );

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
