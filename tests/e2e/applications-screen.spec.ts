import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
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

type Counts = { all: number; pending: number; approved: number; declined: number; failed: number };

// The counts straight from the table, read with WP-CLI at the moment of the call (the source of truth).
function countsFromDatabase(): Counts {
	const table = wpCli( "eval 'echo \\Performant\\DealerApplications\\Lifecycle::table_name();'" ).trim();
	const byStatus = wpCli( `db query "SELECT status, COUNT(*) FROM ${ table } GROUP BY status" --skip-column-names` );
	const counts: Counts = { all: 0, pending: 0, approved: 0, declined: 0, failed: 0 };
	for ( const line of byStatus.split( '\n' ) ) {
		const [ status, n ] = line.trim().split( /\s+/ );
		if ( status === 'pending' || status === 'approved' || status === 'declined' ) {
			counts[ status ] = Number( n );
		}
	}
	counts.all = Number( wpCli( `db query "SELECT COUNT(*) FROM ${ table }" --skip-column-names` ).trim() );
	counts.failed = Number( wpCli( `db query "SELECT COUNT(*) FROM ${ table } WHERE mail_status = 'failed'" --skip-column-names` ).trim() );
	return counts;
}

// Seeds 3 pending, 2 approved and 1 declined rows with unique emails; one pending row has a failed mail.
function seedKnownState( stamp: number ): string[] {
	const seeded: string[] = [];
	const seed = ( status: string, label: string ): number => {
		const email = `counts-${ stamp }-${ label }@example.com`;
		seeded.push( email );
		const id = Number(
			wpCli(
				`eval 'echo \\Performant\\DealerApplications\\Applications::insert( array( "name" => "Ann Dealer", "company" => "Dealer Co", "email" => "${ email }", "phone" => "123", "message" => "" ) );'`
			).trim()
		);
		if ( status !== 'pending' ) {
			wpCli( `eval '\\Performant\\DealerApplications\\Applications::decide( ${ id }, "${ status }" );'` );
		}
		return id;
	};
	seed( 'pending', 'p1' );
	seed( 'pending', 'p2' );
	const failedId = seed( 'pending', 'p3' );
	seed( 'approved', 'a1' );
	seed( 'approved', 'a2' );
	seed( 'declined', 'd1' );
	wpCli( `eval '\\Performant\\DealerApplications\\Applications::set_mail_status( ${ failedId }, "failed" );'` );
	return seeded;
}

// The number in a status view's link, e.g. "Pending (3)"; WordPress formats thousands with commas.
async function viewCount( page: Page, label: string ): Promise< number > {
	const text = await page.getByRole( 'link', { name: new RegExp( `^${ label } \\(` ) } ).textContent();
	return Number( ( text?.match( /\(([\d,]+)\)/ )?.[ 1 ] ?? '0' ).replace( /,/g, '' ) );
}

// F3, QUALITY §9: the views and Copy diagnostics show the counts the database holds, for a known state.
test( 'status views and Copy diagnostics match the database counts', async ( { admin, page, requestUtils } ) => {
	await setPluginStatus( requestUtils, 'active' );
	const seeded = seedKnownState( Date.now() );
	try {
		const db = countsFromDatabase();

		await admin.visitAdminPage( 'admin.php', 'page=perfda-applications' );
		await expect( page.getByRole( 'heading', { name: 'Dealer Applications' } ) ).toBeVisible();
		expect( await viewCount( page, 'All' ) ).toBe( db.all );
		expect( await viewCount( page, 'Pending' ) ).toBe( db.pending );
		expect( await viewCount( page, 'Approved' ) ).toBe( db.approved );
		expect( await viewCount( page, 'Declined' ) ).toBe( db.declined );

		await admin.visitAdminPage( 'admin.php', 'page=perfda-applications&tab=settings' );
		const diagnostics = await page.locator( '#perfda_diagnostics' ).inputValue();
		expect( diagnostics ).toContain( `Applications: pending ${ db.pending }, approved ${ db.approved }, declined ${ db.declined }` );
		expect( diagnostics ).toContain( `Applications, email failed: ${ db.failed }` );
	} finally {
		for ( const email of seeded ) {
			wpCli( `eval '\\Performant\\DealerApplications\\Applications::delete_by_email( "${ email }" );'` );
		}
	}
} );
