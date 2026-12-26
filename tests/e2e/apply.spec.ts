import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';

// F1's main flow with JavaScript off: an error keeps the typed values, a valid submission says thanks.
test.use( { javaScriptEnabled: false } );

test( 'the form shows errors with typed values, then thanks', async ( { page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const created = await requestUtils.createPage( { title: 'Apply', content: '[perfda_form]', status: 'publish' } );
	await page.goto( created.link );
	// The signed token must be 3 seconds old.
	await page.waitForTimeout( 3500 );

	await page.getByLabel( 'Company' ).fill( 'Kept Co' );
	await page.getByLabel( 'Name' ).fill( '   ' ); // blank once trimmed; the browser's own required check passes
	await page.getByLabel( 'Email' ).fill( `e2e-${ Date.now() }@example.com` );
	await page.getByRole( 'button', { name: 'Apply' } ).click();
	await expect( page.getByText( 'Enter your name.' ) ).toBeVisible();
	await expect( page.getByLabel( 'Company' ) ).toHaveValue( 'Kept Co' );

	await page.waitForTimeout( 3500 );
	await page.getByLabel( 'Name' ).fill( 'Ann Dealer' );
	await page.getByRole( 'button', { name: 'Apply' } ).click();
	await expect( page.getByText( /Thanks\. We'll email you/ ) ).toBeVisible();
} );
