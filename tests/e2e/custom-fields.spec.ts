import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';
import { signedToken, formKey } from './utils/token';
import { wpCli } from './utils/debug-log';

// F9's main flow: the owner defines two fields, a visitor answers, the owner sees the answers in the list.
test( 'extra fields: defined, answered, shown in the list', async ( { admin, page, browser, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const email = `fields-${ Date.now() }@example.com`;
	try {
		await admin.visitAdminPage( 'admin.php', 'page=perfda-applications&tab=settings' );
		await page.getByLabel( 'Question 1' ).fill( 'VAT number' );
		await page.locator( 'input[name="perfda_custom_fields[0][required]"]' ).check();
		await page.getByLabel( 'Question 2' ).fill( 'Website' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.getByLabel( 'Question 1' ) ).toHaveValue( 'VAT number' );

		const created = await requestUtils.createPage( { title: 'Apply fields', content: '[perfda_form]', status: 'publish' } );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const vpage = await visitor.newPage();
		await vpage.goto( created.link );
		const key = formKey();
		await expect( vpage.getByLabel( 'VAT number' ) ).toBeVisible();
		await expect( vpage.getByLabel( 'Website' ) ).toBeVisible();

		// Skip the browser's own required check so the server's error shows.
		await vpage.locator( 'form' ).filter( { has: vpage.getByLabel( 'VAT number' ) } ).evaluate( ( f: HTMLFormElement ) => {
			f.noValidate = true;
		} );
		await vpage.locator( 'input[name="perfda_t"]' ).evaluate( ( el: { value: string }, value: string ) => {
			el.value = value;
		}, signedToken( 10, key ) );
		await vpage.getByLabel( 'Name' ).fill( 'Ann Dealer' );
		await vpage.getByLabel( 'Email' ).fill( email );
		await vpage.getByLabel( 'Website' ).fill( 'ann.example' );
		await vpage.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( vpage.getByText( /VAT number/ ).first() ).toBeVisible();
		await expect( vpage.getByLabel( 'Website' ) ).toHaveValue( 'ann.example' );
		await expect( vpage.getByLabel( 'Name' ) ).toHaveValue( 'Ann Dealer' );

		// The error page printed a fresh token, too young for SpamGuard: swap it again.
		await vpage.locator( 'input[name="perfda_t"]' ).evaluate( ( el: { value: string }, value: string ) => {
			el.value = value;
		}, signedToken( 10, key ) );
		await vpage.getByLabel( 'VAT number' ).fill( 'GB123456' );
		await vpage.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( vpage.getByText( /Thanks\. We'll email you/ ) ).toBeVisible();
		await visitor.close();

		await admin.visitAdminPage( 'admin.php', 'page=perfda-applications' );
		const row = page.locator( 'tbody tr', { hasText: email } );
		await expect( row ).toContainText( 'VAT number: GB123456' );
		await expect( row ).toContainText( 'Website: ann.example' );
	} finally {
		wpCli( `eval '\\Performant\\DealerApplications\\Applications::delete_by_email( "${ email }" );'` );
		wpCli( 'option delete perfda_custom_fields' );
	}
} );
