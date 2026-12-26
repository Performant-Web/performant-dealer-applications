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
