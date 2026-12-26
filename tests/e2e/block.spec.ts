import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';

// The Dealer application block: inserted in the editor, published, and shown logged out with the same form.
test( 'the block inserts the form, and the page loads no script of ours', async ( { admin, editor, page, browser, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	await admin.createNewPost( { postType: 'page', title: `Block form ${ Date.now() }` } );
	await editor.insertBlock( { name: 'perfda/form' } );
	await editor.publishPost();

	const postId = new URL( page.url() ).searchParams.get( 'post' );
	const { link } = ( await requestUtils.rest( { path: `/wp/v2/pages/${ postId }` } ) ) as { link: string };

	const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const visitorPage = await visitor.newPage();
	await visitorPage.goto( link );
	for ( const label of [ 'Name', 'Company', 'Email', 'Phone', 'Message' ] ) {
		await expect( visitorPage.getByLabel( label ) ).toBeVisible();
	}
	await expect( visitorPage.getByRole( 'button', { name: 'Apply' } ) ).toBeVisible();
	await expect( visitorPage.locator( 'script[src*="performant-dealer-applications"]' ) ).toHaveCount( 0 );
	await visitor.close();
} );
