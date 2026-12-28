import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// F3 and F5: with a trade role ticked the owner approves a pending application; with none ticked Approve is disabled.
function seedApplication( email: string ): void {
	wpCli(
		`eval '\\Performant\\DealerApplications\\Applications::insert( array( "name" => "Ann Dealer", "company" => "Dealer Co", "email" => "${ email }", "phone" => "123", "message" => "" ) );'`
	);
}

test( 'approves with a trade role, and disables Approve when none is ticked', async ( { admin, page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const email = `approve-${ Date.now() }@example.com`;
	seedApplication( email );

	wpCli( `option update perfda_trade_roles '[]' --format=json` );
	await admin.visitAdminPage( 'admin.php', 'page=perfda-applications&status=pending' );
	const row = page.locator( 'tbody tr', { hasText: email } );
	await expect( row.getByText( 'Choose a trade role in Settings first.' ) ).toBeVisible();
	await expect( row.getByRole( 'button', { name: 'Approve' } ) ).toBeDisabled();

	wpCli( `option update perfda_trade_roles '["customer"]' --format=json` );
	await admin.visitAdminPage( 'admin.php', 'page=perfda-applications&status=pending' );
	await row.getByRole( 'button', { name: 'Approve' } ).click();
	await expect( page.getByText( 'Application approved.' ) ).toBeVisible();

	await page.getByRole( 'link', { name: /^Approved/ } ).click();
	await expect( page.locator( 'tbody tr', { hasText: email } ) ).toBeVisible();
	wpCli( `option update perfda_trade_roles '[]' --format=json` );
} );

// Removes the applications a test seeded, so later specs that count rows see the same data as before.
function removeApplications( emails: string[] ): void {
	const table = wpCli( "eval 'echo \\Performant\\DealerApplications\\Lifecycle::table_name();'" ).trim();
	const list = emails.map( ( email ) => `'${ email }'` ).join( ',' );
	wpCli( `db query "DELETE FROM ${ table } WHERE email IN (${ list })"` );
	const left = wpCli( `db query "SELECT COUNT(*) FROM ${ table } WHERE email IN (${ list })" --skip-column-names` );
	expect( Number( left.trim() ) ).toBe( 0 );
}

// F3: decline one application with a note, then bulk-decline two more. Approve is not a bulk action.
test( 'declines with a note, and bulk-declines two applications', async ( { admin, page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const stamp = Date.now();
	const single = `decline-${ stamp }-a@example.com`;
	const first = `decline-${ stamp }-b@example.com`;
	const second = `decline-${ stamp }-c@example.com`;
	const seeded = [ single, first, second ];
	try {
		seeded.forEach( seedApplication );

		wpCli( `option update perfda_trade_roles '["customer"]' --format=json` );
		await admin.visitAdminPage( 'admin.php', 'page=perfda-applications&status=pending' );
		const row = page.locator( 'tbody tr', { hasText: single } );
		await row.getByLabel( 'Message to the applicant (optional, sent with Decline)' ).fill( 'Sorry, we have filled this role.' );
		await row.getByRole( 'button', { name: 'Decline' } ).click();
		await expect( page.getByText( 'Application declined.' ) ).toBeVisible();

		await page.getByRole( 'link', { name: /^Declined/ } ).click();
		await expect( page.locator( 'tbody tr', { hasText: single } ) ).toBeVisible();

		await admin.visitAdminPage( 'admin.php', 'page=perfda-applications&status=pending' );
		await expect( page.locator( '#bulk-action-selector-top option', { hasText: 'Approve' } ) ).toHaveCount( 0 );
		await page.locator( 'tbody tr', { hasText: first } ).getByRole( 'checkbox' ).check();
		await page.locator( 'tbody tr', { hasText: second } ).getByRole( 'checkbox' ).check();
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'decline' );
		await page.locator( '#doaction' ).click();
		await expect( page.getByText( '2 applications declined.' ) ).toBeVisible();

		await page.getByRole( 'link', { name: /^Declined/ } ).click();
		await expect( page.locator( 'tbody tr', { hasText: first } ) ).toBeVisible();
		await expect( page.locator( 'tbody tr', { hasText: second } ) ).toBeVisible();
	} finally {
		wpCli( `option update perfda_trade_roles '[]' --format=json` );
		removeApplications( seeded );
	}
} );
