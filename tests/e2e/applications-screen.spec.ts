import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';

// WooCommerce → Dealer Applications: filter Pending, delete one row, see the count notice.
test( 'filters Pending and deletes a row', async ( { admin, page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	await admin.visitAdminPage( 'admin.php', 'page=perfda-applications' );
	await expect( page.getByRole( 'heading', { name: 'Dealer Applications' } ) ).toBeVisible();

	await page.getByRole( 'link', { name: /^Pending/ } ).click();
	await expect( page ).toHaveURL( /status=pending/ );

	const rows = page.locator( 'tbody tr:has(input[name="ids[]"])' );
	if ( ( await rows.count() ) === 0 ) {
		await expect( page.getByText( 'No applications with this status.' ) ).toBeVisible();
		return;
	}
	await rows.first().hover();
	await rows.first().getByRole( 'link', { name: 'Delete' } ).click();
	await expect( page.getByText( '1 application deleted.' ) ).toBeVisible();
} );
