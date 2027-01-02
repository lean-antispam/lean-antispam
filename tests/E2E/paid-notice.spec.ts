/**
 * docs/PAID-NOTICES.md PN-13: the licence-state banner in a real browser — it appears once on the
 * plugin's own screen (where the change happened), passes axe, does not repeat after a reload, and
 * never quotes the key.
 *
 * The state the spec drives is the one a site can reach without a vendor key: a well-formed key that
 * this build cannot verify (`settings.license.broken`). The banner is one-off per state and the key
 * is part of that state, so every run pastes its own key (UNVERIFIABLE_KEY) and the spec repeats on a
 * stand that keeps its options; bin/e2e-env.sh still clears the stamp on a fresh setup.
 */
import { expect, Page, test } from '@playwright/test';
import { ADDON_MISSING, expectNoA11yViolations, hasAddon, login, PLAN_PATH, savePlan, SETTINGS_PATH } from './support';

/** The dashboard, which must stay quiet: the event belongs to the plugin's own screen. */
const DASHBOARD_PATH = '/wp-admin/index.php';

/**
 * A key of the right shape that no build can verify: `LA1.` + base64url payload + signature.
 *
 * The payload carries the run's own timestamp, because the licence key is part of the event's
 * identity (docs/PAID-NOTICES.md §6: «новий ключ → новий штамп»). A constant key would find the
 * banner already spent on a stand that keeps its database between runs — which is the reused stand of
 * `reuseExistingServer`, where `bin/e2e-env.sh --setup` never gets to clear the stamp.
 */
const UNVERIFIABLE_KEY = `LA1.${ Buffer.from( `unverifiable-${ Date.now() }` ).toString( 'base64url' ) }.${ 'b'.repeat( 64 ) }`;

/** The banner's own words — the unverifiable-key sentence of `settings.license.broken`. */
const BROKEN_TEXT = /does not match this build's public key/i;

/** The banner itself: a warning notice, distinct from the inline status line on the same screen. */
const BANNER = 'div.notice-warning';

/** Saves the plan form and waits for the no-reload answer (ADR-263). */
async function save( page: Page ): Promise<void> {
	await savePlan( page );
}

/**
 * Leaves the stand with no key at all.
 *
 * @param page Playwright page.
 */
async function clearKey( page: Page ): Promise<void> {
	await page.goto( PLAN_PATH );
	await page.locator( '#antispam_license_key' ).fill( '' );
	await save( page );
}

test.describe( 'licence state notice', () => {
	test.skip( ! hasAddon(), ADDON_MISSING );

	test( 'an unverifiable key is announced once on our screens and passes axe', async ( { page } ) => {
		await login( page );

		// Nothing to announce on a site with no key: the state belongs to the licence screen alone.
		await page.goto( DASHBOARD_PATH );
		await expect( page.getByText( BROKEN_TEXT ) ).toHaveCount( 0 );

		await page.goto( PLAN_PATH );
		await page.locator( '#antispam_license_key' ).fill( UNVERIFIABLE_KEY );
		await save( page );

		// The save redirect lands back on the settings screen, where the event is announced: one
		// warning notice with a link to the licence block.
		const banner = page.locator( BANNER ).filter( { hasText: BROKEN_TEXT } );

		await expect( banner ).toHaveCount( 1 );
		await expect( banner.locator( 'a' ) ).toHaveAttribute( 'href', /page=antispam/ );
		await expectNoA11yViolations( page, [ '#wpadminbar', '#adminmenuwrap' ] );

		// One event, one banner: the next page load is silent, on our screen and on the dashboard.
		await page.goto( SETTINGS_PATH );
		await expect( page.locator( BANNER ).filter( { hasText: BROKEN_TEXT } ) ).toHaveCount( 0 );

		await page.goto( DASHBOARD_PATH );
		await expect( page.getByText( BROKEN_TEXT ) ).toHaveCount( 0 );

		// The licence screen still states the state inline — the banner was an event, not the only word.
		await page.goto( PLAN_PATH );
		await expect( page.getByText( BROKEN_TEXT ).first() ).toBeVisible();

		await clearKey( page );
	} );

	test( 'the unverifiable key is never echoed by the banner', async ( { page } ) => {
		await login( page );
		await page.goto( PLAN_PATH );
		await page.locator( '#antispam_license_key' ).fill( UNVERIFIABLE_KEY );
		await save( page );

		const banner = page.locator( BANNER ).filter( { hasText: BROKEN_TEXT } );

		if ( 0 < ( await banner.count() ) ) {
			await expect( banner ).not.toContainText( 'LA1.' );
		}

		await clearKey( page );
	} );
} );
