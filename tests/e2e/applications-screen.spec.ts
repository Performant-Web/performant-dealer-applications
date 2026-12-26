import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// WooCommerce → Dealer Applications: filter Pending, delete one row, see the count notice.
test( 'filters Pending and deletes a row', async ( { admin, page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const email = `delete-${ Date.now() }@example.com`;
	wpCli(
		`eval '\\Performant\\DealerApplications\\Applications::insert( array( "name" => "Ann Dealer", "company" => "Dealer Co", "email" => "${ email }", "phone" => "123", "message" => "" ) );'`
	);
	try {
		await admin.visitAdminPage( 'admin.php', 'page=perfda-applications' );
		await expect( page.getByRole( 'heading', { name: 'Dealer Applications' } ) ).toBeVisible();

		await page.getByRole( 'link', { name: /^Pending/ } ).click();
		await expect( page ).toHaveURL( /status=pending/ );

		const row = page.locator( 'tbody tr', { hasText: email } );
		await row.hover();
		await row.getByRole( 'link', { name: 'Delete', exact: true } ).click();
		await expect( page.getByText( '1 application deleted.' ) ).toBeVisible();
		await expect( page.locator( 'tbody tr', { hasText: email } ) ).toHaveCount( 0 );
	} finally {
		wpCli(
			`eval '\\Performant\\DealerApplications\\Applications::delete_by_email( "${ email }" );'`
		);
	}
} );
