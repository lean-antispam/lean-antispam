/**
 * P5 of docs/EARLY-POLICY-UI-PLAN.md — "reset to the plugin defaults" in a real browser.
 *
 * The build adds one control to the early-layer card: a native `<details>` disclosure that names
 * what disappears, and a button that clears the stored policy inside the same options form. What
 * only a browser can prove is the part unit tests stub out: the form really posts the button's name,
 * the card really swaps to the empty state, and the one-render note arrives after the redirect.
 */
import { expect, Page, test } from '@playwright/test';
import { ADDON_MISSING, ensurePaidPlan, expectNoA11yViolations, hasAddon, SETTINGS_PATH } from './support';

/** The policy the screen is given before the reset: one route, one address, one bot marker. */
const POLICY = '{"enabled":true,"routes":[{"path":"/checkout","limit":5,"window":60}],"ips":["192.0.2.1"],"bots":{"deny":["bytespider"]}}';

/** Waits for the no-reload save to answer, then for the toast (ADR-263). */
async function settled( page: Page ): Promise<void> {
	const form = 'form[action="options.php"]';

	await expect( page.locator( `${ form }[data-las-busy]` ) ).toHaveCount( 0 );
	await expect( page.locator( '.las-toast' ).last() ).toBeVisible();
}

test.describe( 'early-layer policy reset', () => {
	test.skip( ! hasAddon(), ADDON_MISSING );

	test( 'the disclosure names what disappears and clears the policy', async ( { page } ) => {
		await ensurePaidPlan( page );
		await page.goto( SETTINGS_PATH );

		// A stored policy, typed where git and the CLI would put it: the JSON document.
		const advanced = page.locator( 'details.las-details', { has: page.locator( '#antispam_early_policy' ) } );
		await advanced.locator( 'summary' ).click();
		await page.locator( '#antispam_early_policy' ).fill( POLICY );
		await page.locator( '#antispam-save-early-policy' ).click();
		await settled( page );

		// The control exists only now, and it names what it is about to remove.
		const reset = page.locator( 'details.las-danger' );
		await expect( reset ).toHaveCount( 1 );
		await expect( reset.locator( 'summary' ) ).toContainText( 'Reset to the plugin defaults' );
		await expect( reset ).toContainText( 'Removes route rules: 1, addresses: 1, bot markers: 1.' );

		// Nothing happens until the second step is opened: the disclosure is the confirmation.
		await expect( reset.locator( 'button[name="antispam_settings[antispam_early][reset]"]' ) ).toBeHidden();
		await reset.locator( 'summary' ).click();
		await expectNoA11yViolations( page, [ '#wpadminbar', '#adminmenuwrap' ] );
		await reset.locator( 'button[name="antispam_settings[antispam_early][reset]"]' ).click();
		await settled( page );

		// The policy is gone, the card says the defaults apply, and the note confirms the action once.
		await expect( page.locator( 'details.las-danger' ) ).toHaveCount( 0 );
		await expect( page.locator( '.las-note[role="status"]' ) ).toContainText( 'the plugin defaults are in effect now' );
		await expect( page.locator( '#antispam_early_policy' ) ).toHaveValue( '' );
		await expect( page.locator( '.las-rows p.description' ).first() ).toContainText( 'the plugin defaults apply' );

		// A reload is the plain empty card: the note was read once and is not a stored notice.
		await page.reload();
		await expect( page.locator( `.las-note[role="status"]` ) ).toHaveCount( 0 );
	} );
} );

/**
 * The same control with JavaScript switched off: the design claim of P5 is that the disclosure is the
 * confirmation, not the admin script. Without JS the form posts to `options.php` and the page comes
 * back through a redirect — the note has to survive that trip on its own (R13, R15).
 */
test.describe( 'early-layer policy reset without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );
	test.skip( ! hasAddon(), ADDON_MISSING );

	test( 'the reset still asks and still clears the policy', async ( { page } ) => {
		await ensurePaidPlan( page );
		await page.goto( SETTINGS_PATH );

		const advanced = page.locator( 'details.las-details', { has: page.locator( '#antispam_early_policy' ) } );
		await advanced.locator( 'summary' ).click();
		await page.locator( '#antispam_early_policy' ).fill( POLICY );
		await page.locator( '#antispam-save-early-policy' ).click();

		// The save is a full page load here, and the reset control only exists once a policy is stored.
		const reset = page.locator( 'details.las-danger' );
		await expect( reset ).toHaveCount( 1 );
		await reset.locator( 'summary' ).click();
		await reset.locator( 'button[name="antispam_settings[antispam_early][reset]"]' ).click();

		// A full page load, not an ajax swap: the note travels in the transient across the redirect.
		await expect( page.locator( '.las-note[role="status"]' ) ).toContainText( 'the plugin defaults are in effect now' );
		await expect( page.locator( 'details.las-danger' ) ).toHaveCount( 0 );
		await expect( page.locator( '#antispam_early_policy' ) ).toHaveValue( '' );
	} );
} );
