import { createHmac } from 'node:crypto';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser } from '@playwright/test';
import { setPluginStatus } from './utils/main-flow';
import { testsCli, wpCli } from './utils/debug-log';

// F2 and pain P5: a page with the form can sit in a cache for a day, so its signed time token must be
// checked against the form key, not a session or a nonce. A token signed 23 hours ago is accepted; one
// 25 hours old (past SpamGuard's one-day limit) is refused and stores nothing.

const FORM_KEY_OPTION = 'perfda_form_key';
const HOUR = 3600;

/** The token SpamGuard would have printed at `ageSeconds` ago: "{ts}.{hmac of perfda|ts with the form key}". */
function signedToken( ageSeconds: number, key: string ): string {
	const ts = Math.floor( Date.now() / 1000 ) - ageSeconds;
	const signature = createHmac( 'sha256', key ).update( `perfda|${ ts }` ).digest( 'hex' );
	return `${ ts }.${ signature }`;
}

function applicationsTable(): string {
	return wpCli( "eval 'echo \\Performant\\DealerApplications\\Lifecycle::table_name();'" ).trim();
}

/** Pending rows stored for one email; the last output line is the count. */
function pendingRows( email: string ): number {
	const out = wpCli( `db query "SELECT COUNT(*) FROM ${ applicationsTable() } WHERE email = '${ email }' AND status = 'pending'"` );
	return Number( out.trim().split( '\n' ).pop() );
}

function deleteRows( stamp: number ): void {
	wpCli( `db query "DELETE FROM ${ applicationsTable() } WHERE email LIKE 'cached-${ stamp }%'"` );
}

/** The rate-limit transients, so the spec's submissions neither depend on nor leave a count for other specs. */
function clearRateLimits(): void {
	testsCli( "wp option list --search='*perfda_rl_*' --field=option_name | xargs -r -n1 wp option delete || true" );
}

/**
 * Open the form in a logged-out browser (no cookies, no storage state), swap its time token for one of
 * the given age, and submit. The page's HTML is what a cache would have served.
 */
async function submitCachedForm( browser: Browser, url: string, ageSeconds: number, email: string, expected: RegExp ): Promise< void > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	try {
		const page = await context.newPage();
		await page.goto( url );
		const key = wpCli( `option get ${ FORM_KEY_OPTION }` ).trim();
		await page.locator( 'input[name="perfda_t"]' ).evaluate( ( el: { value: string }, value: string ) => {
			el.value = value;
		}, signedToken( ageSeconds, key ) );

		await page.getByLabel( 'Company' ).fill( 'Cached Co' );
		await page.getByLabel( 'Name' ).fill( 'Ann Dealer' );
		await page.getByLabel( 'Email' ).fill( email );
		await page.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( page.getByText( expected ) ).toBeVisible();
	} finally {
		await context.close();
	}
}

test( 'a form page cached a day still accepts, one 25 hours old does not', async ( { browser, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	clearRateLimits();
	const created = await requestUtils.createPage( { title: 'Cached apply', content: '[perfda_form]', status: 'publish' } );
	const stamp = Date.now();
	const fresh = `cached-${ stamp }@example.com`;
	const stale = `cached-${ stamp }-stale@example.com`;

	try {
		expect( pendingRows( fresh ) ).toBe( 0 );
		await submitCachedForm( browser, created.link, 23 * HOUR, fresh, /Thanks\. We'll email you/ );
		expect( pendingRows( fresh ) ).toBe( 1 );

		expect( pendingRows( stale ) ).toBe( 0 );
		await submitCachedForm( browser, created.link, 25 * HOUR, stale, /Please wait a moment and try again\./ );
		expect( pendingRows( stale ) ).toBe( 0 );
	} finally {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ created.id }`, params: { force: true } } );
		deleteRows( stamp );
		clearRateLimits();
	}
} );
