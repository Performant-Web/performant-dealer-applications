import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';

// WooCommerce → Dealer Applications → Settings: tick a trade role, set retention to 30, save,
// reload and see both kept.
test( 'saves a trade role and the retention days', async ( { admin, page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	await admin.visitAdminPage( 'admin.php', 'page=perfda-applications&tab=settings' );
	await expect( page.getByRole( 'heading', { name: 'Dealer Applications' } ) ).toBeVisible();

	const role = page.locator( 'input[name="perfda_trade_roles[]"]' ).first();
	await role.check();
	const roleValue = await role.getAttribute( 'value' );
	await page.getByLabel( 'Delete declined applications after' ).fill( '30' );
	await page.getByRole( 'button', { name: 'Save Changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

	await page.reload();
	await expect(
		page.locator( `input[name="perfda_trade_roles[]"][value="${ roleValue }"]` )
	).toBeChecked();
	await expect( page.getByLabel( 'Delete declined applications after' ) ).toHaveValue( '30' );
} );
