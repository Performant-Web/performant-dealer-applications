import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from '../utils/main-flow';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { formKey, signedToken } from '../utils/token';

// The conflict suite (QUALITY §6, SPEC §11): apply → approve with whatever plugins are active beside ours.
// The nightly loads the conflict set as stack companions; on a stack with WooCommerce only it is the same
// flow with nothing else in the way. One submission stores one row, and nothing of ours reaches debug.log.
function storedRows( table: string, email: string ): number {
	return Number( wpCli( `db query "SELECT COUNT(*) FROM ${ table } WHERE email = '${ email }'" --skip-column-names` ).trim() );
}

/**
 * The rate-limit transients, so this spec neither depends on nor leaves a count for other specs. `option list`
 * leaves transients out unless asked with --transients.
 */
function clearRateLimits(): void {
	testsCli( "wp option list --transients --search='*perfda_rl_*' --field=option_name | xargs -r -n1 wp option delete || true" );
}

test( 'apply → approve works with the active plugins, once, with a clean debug.log', async ( { admin, page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const active = wpCli( 'plugin list --status=active --field=name' ).trim().split( '\n' );
	test.info().annotations.push( { type: 'active plugins', description: active.join( ', ' ) } );

	const table = wpCli( "eval 'echo \\Performant\\DealerApplications\\Lifecycle::table_name();'" ).trim();
	const email = `conflict-${ Date.now() }@example.com`;
	const created = await requestUtils.createPage( { title: 'Apply', content: '[perfda_form]', status: 'publish' } );
	clearRateLimits();
	clearDebugLog();
	try {
		const consoleErrors: string[] = [];
		// A resource another host refuses (core's admin-bar Gravatar in a sandbox) is the network's, not a conflict.
		const offSite = ( url: string ) => /^https?:/.test( url ) && new URL( url ).origin !== new URL( created.link ).origin;
		page.on( 'console', ( message ) => {
			const url = message.location().url;
			if ( message.type() === 'error' && ! ( message.text().startsWith( 'Failed to load resource' ) && offSite( url ) ) ) {
				consoleErrors.push( `${ message.text() } ${ url }` );
			}
		} );
		page.on( 'pageerror', ( error ) => consoleErrors.push( error.message ) );

		// A token signed 10 seconds ago passes SpamGuard's minimum without a sleep (as cached-page.spec.ts).
		const key = formKey();
		await page.goto( created.link );
		await page.locator( 'input[name="perfda_t"]' ).evaluate( ( el: { value: string }, value: string ) => {
			el.value = value;
		}, signedToken( 10, key ) );
		await page.getByLabel( 'Company' ).fill( 'Conflict Co' );
		await page.getByLabel( 'Name' ).fill( 'Ann Dealer' );
		await page.getByLabel( 'Email' ).fill( email );
		await page.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( page.getByText( /Thanks\. We'll email you/ ) ).toBeVisible();
		expect( consoleErrors, 'no console error on the form page' ).toEqual( [] );
		expect( storedRows( table, email ), 'exactly one row for one submission' ).toBe( 1 );

		wpCli( `option update perfda_trade_roles '["customer"]' --format=json` );
		await admin.visitAdminPage( 'admin.php', 'page=perfda-applications&status=pending' );
		await page.locator( 'tbody tr', { hasText: email } ).getByRole( 'button', { name: 'Approve' } ).click();
		await expect( page.getByText( 'Application approved.' ) ).toBeVisible();
		await page.getByRole( 'link', { name: /^Approved/ } ).click();
		await expect( page.locator( 'tbody tr', { hasText: email } ) ).toBeVisible();
		expect( storedRows( table, email ), 'approving keeps one row' ).toBe( 1 );

		expect( ourLogLines( readDebugLog() ), 'no fatal, and nothing from our files, in debug.log' ).toEqual( [] );
	} finally {
		clearRateLimits();
		wpCli( `option update perfda_trade_roles '[]' --format=json` );
		wpCli( `db query "DELETE FROM ${ table } WHERE email = '${ email }'"` );
		wpCli( `user delete ${ email } --yes` );
		wpCli( `post delete ${ Number( created.id ) } --force` );
	}
} );
