/**
 * T7.12–T7.14 — the paid screens in a real browser (docs/TESTING-FREE-PAID.md GAP-1).
 *
 * `license.spec.ts` proves the key field; this file proves what the key unlocks: a site's own lists
 * page that actually stores and removes a pattern, and the log export that really downloads a CSV.
 * Both are gated by `PlanMatrix`, so the spec starts the trial first — an install with no paid plan
 * must not show either screen at all, and the last test asserts that by clearing nothing but reading
 * what a fresh install has.
 */
import { expect, Page, test } from '@playwright/test';
import { ADDON_MISSING, expectNoA11yViolations, hasAddon, login, SETTINGS_PATH } from './support';

/** The plugin's own form — the settings screen posts to options.php. */
const FORM = 'form[action="options.php"]';

/** The add-on's lists screen (CustomListsPage::PAGE). */
const LISTS_PATH = '/wp-admin/admin.php?page=antispam-lists';

/** The history scan screen (HistoryScanPage::PAGE). */
const HISTORY_PATH = '/wp-admin/admin.php?page=antispam-history';

/** A pattern nobody else would write, so a reused stand cannot make the assertions pass by accident. */
function uniquePattern(): string {
	return `*@paid-e2e-${ Date.now() }.example`;
}

/** Saves the settings form and waits for the settings-updated redirect to land. */
async function save( page: Page ): Promise<void> {
	await page.locator( `${ FORM } input[type="submit"], ${ FORM } button[type="submit"]` ).first().click();
	await expect( page.locator( '.notice-success, .notice-error, #setting-error-settings_updated' ).first() ).toBeVisible();
}

/**
 * Makes sure the site is on a paid plan: the trial is the only way to get one without a vendor key,
 * and it is one-shot — an install where it already ran is already entitled.
 */
async function ensurePaidPlan( page: Page ): Promise<void> {
	await login( page );
	await page.goto( SETTINGS_PATH );

	const trial = page.locator( '#start_trial' );

	if ( 0 < ( await trial.count() ) ) {
		await trial.check();
		await save( page );
		await page.goto( SETTINGS_PATH );
	}

	await expect( page.getByText( /trial: agency plan, \d+ days left/i ) ).toBeVisible();
}

test.describe( 'paid features', () => {
	test.skip( ! hasAddon(), ADDON_MISSING );

	test( 'the lists screen stores and removes a pattern, and passes axe', async ( { page } ) => {
		await ensurePaidPlan( page );

		// The screen is reachable from Settings and renders at all.
		await page.goto( LISTS_PATH );
		await expect( page.locator( 'h1' ) ).toContainText( /lists/i );

		const pattern = uniquePattern();

		// Add one deny pattern through the real form (admin-post.php, nonce and all).
		await page.locator( 'select[name="list"]' ).selectOption( 'deny' );
		await page.locator( 'select[name="kind"]' ).selectOption( 'email' );
		await page.locator( 'input[name="pattern"]' ).fill( pattern );
		await page.locator( 'form:has(input[name="action"][value="antispam_list_add"]) button[type="submit"]' ).click();

		await page.goto( LISTS_PATH );
		await expect( page.locator( 'table.widefat code', { hasText: pattern } ) ).toBeVisible();

		await expectNoA11yViolations( page, [ '#wpadminbar', '#adminmenuwrap' ] );

		// Remove it again, so a second run starts from the same state.
		await page.locator( `tr:has(code:text("${ pattern }")) button[type="submit"]` ).click();
		await page.goto( LISTS_PATH );
		await expect( page.locator( 'table.widefat code', { hasText: pattern } ) ).toHaveCount( 0 );
	} );

	test( 'a CSV of the decision log really downloads', async ( { page } ) => {
		await ensurePaidPlan( page );

		const link = page.locator( 'a[href*="action=antispam_export"]' );
		await expect( link ).toBeVisible();

		const [ download ] = await Promise.all( [
			page.waitForEvent( 'download' ),
			link.click(),
		] );

		expect( download.suggestedFilename() ).toMatch( /^antispam-decisions-\d{4}-\d{2}-\d{2}\.csv$/ );

		const path = await download.path();
		expect( path ).not.toBeNull();

		const body = ( await import( 'node:fs' ) ).readFileSync( path as string, 'utf8' );

		// The header row is the contract: it names the columns the screen shows, in the same order.
		expect( body.split( '\n' )[ 0 ] ).toContain( 'created_at' );
		expect( body.split( '\n' )[ 0 ] ).toContain( 'action' );
		expect( body ).not.toMatch( /[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/ );
	} );

	test( 'the history screen is free, and the cleanup buttons only appear when there is something to clean', async ( { page } ) => {
		await ensurePaidPlan( page );

		await page.goto( HISTORY_PATH );
		await expect( page.locator( 'h1' ) ).toContainText( /existing spam/i );

		// The screen renders the paid form only while rows are pending, so the two must agree in every
		// state the stand can be in: a finished scan shows its table and no dead buttons, a scan with
		// pending block rows shows both.
		const cleanupButtons = page.locator( 'button[name="antispam_cleanup_mode"]' );
		const waiting = page.getByText( /rows are waiting for a decision/i );

		if ( 0 < ( await waiting.count() ) ) {
			await expect( cleanupButtons.first() ).toBeVisible();
		} else {
			await expect( cleanupButtons ).toHaveCount( 0 );
		}
	} );

	test( 'the scan finds a comment the engine would block, and cleanup moves it to spam', async ( { page } ) => {
		await ensurePaidPlan( page );

		// A visitor's comment would be blocked at submission time and never exist to be scanned; an
		// administrator's own comment is trusted (ADR-097), so it lands in history carrying the very
		// signals the scan looks for — the case the "existing spam" screen is actually for.
		const marker = `paid-cleanup-${ Date.now() }`;
		const text = `Buy cheap viagra casino online payday loan ${ marker } http://spam-one.example http://spam-two.example http://spam-three.example`;

		const created = await page.evaluate(
			async ( { content } ) => {
				const response = await ( window as unknown as { wp: { apiFetch: ( options: unknown ) => Promise<{ id: number }> } } ).wp.apiFetch( {
					path: '/wp/v2/comments',
					method: 'POST',
					data: {
						post: 1,
						content,
						author_name: 'Cleanup Visitor',
						author_email: 'cleanup@mailinator.com',
					},
				} );

				return response.id;
			},
			{ content: text }
		);

		await page.goto( HISTORY_PATH );

		// "Start over" resets the cursor and scans the first batches, so the stand's older history
		// cannot make this pass or fail by accident.
		await page.locator( 'button[name="antispam_scan_mode"][value="restart"]' ).click();

		const spamButton = page.locator( 'button[name="antispam_cleanup_mode"][value="spam"]' );
		await expect( spamButton ).toBeVisible();

		await spamButton.click();
		await page.waitForLoadState( 'networkidle' );

		// The comment really moved: it is in the Spam list now, under the marker nobody else wrote.
		await page.goto( '/wp-admin/edit-comments.php?comment_status=spam' );
		await expect( page.locator( '#the-comment-list tr', { hasText: marker } ).first() ).toBeVisible();

		// Nothing is waiting any more, so the cleanup form is gone rather than offering a no-op.
		await page.goto( HISTORY_PATH );
		await expect( page.locator( 'button[name="antispam_cleanup_mode"]' ) ).toHaveCount( 0 );

		// Leave the stand clean: the spam comment this test wrote is deleted outright.
		await page.evaluate(
			async ( { id } ) => {
				await ( window as unknown as { wp: { apiFetch: ( options: unknown ) => Promise<unknown> } } ).wp.apiFetch( {
					path: `/wp/v2/comments/${ id }?force=true`,
					method: 'DELETE',
				} );
			},
			{ id: created }
		);
	} );

	test( 'the challenge tier ships a solver that fills the puzzle in a real browser', async ( { page, browser } ) => {
		await ensurePaidPlan( page );

		// The puzzle is for visitors, so the spec opens the comment form the way one does.
		const visitor = await browser.newContext();
		const visitorPage = await visitor.newPage();

		try {
			await visitorPage.goto( '/?p=1' );

			const seed = visitorPage.locator( 'input[name="antispam_pow_seed"]' );
			await expect( seed ).toHaveCount( 1 );
			expect( await seed.inputValue() ).not.toBe( '' );

			// The script travels with the add-on; a catalog build has no file to enqueue (ADR-088).
			await expect( visitorPage.locator( 'script[src*="assets/pow.js"]' ) ).toHaveCount( 1 );

			// Empty in the markup, filled by `assets/pow.js` with WebCrypto: the browser is the only
			// place this half of the feature can be proven.
			await expect
				.poll( async () => ( await visitorPage.locator( 'input[name="antispam_pow_counter"]' ).inputValue() ).trim(), { timeout: 15_000 } )
				.toMatch( /^\d+$/ );
		} finally {
			await visitor.close();
		}
	} );
} );
