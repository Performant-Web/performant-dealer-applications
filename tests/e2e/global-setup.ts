import { request, type FullConfig } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

const WOOCOMMERCE = 'woocommerce/woocommerce';

// Log in once as the administrator (wp-stack's account in CI, see playwright.config.ts;
// admin / password in plain wp-env) and save the session for every test.
export default async function globalSetup( config: FullConfig ) {
	const { storageState, baseURL } = config.projects[ 0 ].use;
	const requestContext = await request.newContext( { baseURL } );
	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath: typeof storageState === 'string' ? storageState : undefined,
	} );
	await requestUtils.setupRest();
	await activateWooCommerce( requestUtils );
	await requestContext.dispose();
}

// The scheduled CI run resets the tests site before Playwright starts, and that reset leaves
// WooCommerce inactive. Our plugin refuses to load its screens without it, so every spec would fail
// with plugin_missing_dependencies. Activate it once here, and fail loudly if it was never installed.
async function activateWooCommerce( requestUtils: RequestUtils ): Promise< void > {
	const plugins: Array< { plugin: string } > = await requestUtils.rest( { method: 'GET', path: '/wp/v2/plugins' } );
	if ( ! plugins.some( ( { plugin } ) => plugin === WOOCOMMERCE ) ) {
		throw new Error( 'WooCommerce is not installed on this stack' );
	}
	await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ WOOCOMMERCE }`, data: { status: 'active' } } );
}
