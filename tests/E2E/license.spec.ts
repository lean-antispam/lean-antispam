/**
 * Licence gate: the paid surface must behave like the rest of the settings screen in a real browser.
 *
 * The screen is where money is made, so it is checked end to end rather than through unit doubles:
 * the key is masked on the way back, garbage never replaces a stored key, the trial can be started
 * once, and the block passes axe at the level readme.txt claims.
 */
import { expect, test } from '@playwright/test';
import { ADDON_MISSING, expectNoA11yViolations, hasAddon, login, SETTINGS_PATH } from './support';

/** The plugin's own form — the settings screen posts to options.php. */
const FORM = 'form[action="options.php"]';

/** A key of the right shape: `LA1.` + base64url payload + base64url signature. */
const WELL_FORMED_KEY = `LA1.${ 'a'.repeat( 24 ) }.${ 'b'.repeat( 64 ) }`;

/** Saves the form and waits for the settings-updated redirect to land. */
async function save( page: import('@playwright/test').Page ): Promise<void> {
	await page.locator( `${ FORM } input[type="submit"], ${ FORM } button[type="submit"]` ).first().click();
	await expect( page.locator( '.notice-success, .notice-error, #setting-error-settings_updated' ).first() ).toBeVisible();
}

test.describe( 'plan and licence', () => {
	test.skip( ! hasAddon(), ADDON_MISSING );

	test( 'the licence block is labelled and passes axe', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		await expect( page.getByRole( 'heading', { name: /plan and licence/i } ) ).toBeVisible();

		const key = page.locator( '#antispam_license_key' );
		await expect( key ).toBeVisible();
		await expect( key ).toHaveAttribute( 'type', 'password' );

		// A field without an accessible name is the defect axe caught here before, so assert it too.
		expect( await key.evaluate( ( element ) => ( element as HTMLInputElement ).labels?.length ?? 0 ) ).toBeGreaterThan( 0 );

		const trial = page.locator( '#start_trial' );

		if ( 0 < ( await trial.count() ) ) {
			expect( await trial.evaluate( ( element ) => ( element as HTMLInputElement ).labels?.length ?? 0 ) ).toBeGreaterThan( 0 );
		} else {
			// One-shot: a trial already begun shows its remaining days, an ended one a sentence.
			await expect(
				page.getByText( /trial: agency plan, \d+ days left|trial has ended/i ).first()
			).toBeVisible();
		}

		await expectNoA11yViolations( page, [ '#wpadminbar', '#adminmenuwrap' ] );
	} );

	test( 'a malformed key is refused and a well-formed one is never echoed back', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		const key = page.locator( '#antispam_license_key' );

		await key.fill( 'my licence key' );
		await save( page );

		// The neighbour form save must not have stored it, and the screen must say why. `.first()` is
		// the notice: the description under a stored-but-unverifiable key repeats the same sentence.
		await expect( key ).not.toHaveValue( 'my licence key' );
		await expect( page.getByText( /that key is not valid/i ).first() ).toBeVisible();

		await key.fill( WELL_FORMED_KEY );
		await save( page );
		await page.goto( SETTINGS_PATH );

		// Stored and masked: the plaintext never travels back to the browser.
		await expect( page.locator( '#antispam_license_key' ) ).toHaveValue( '********' );

		// Leave the stand as it was found, so a second run starts from the same state.
		await page.locator( '#antispam_license_key' ).fill( '' );
		await save( page );
		await page.goto( SETTINGS_PATH );
		await expect( page.locator( '#antispam_license_key' ) ).toHaveValue( '' );
	} );

	test( 'the trial unlocks the top plan once and then stops being offered', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		const trial = page.locator( '#start_trial' );

		if ( 0 < ( await trial.count() ) ) {
			await trial.check();
			await save( page );
		}

		await page.goto( SETTINGS_PATH );

		await expect( page.getByText( /trial: agency plan, \d+ days left/i ) ).toBeVisible();
		await expect( page.locator( '#start_trial' ) ).toHaveCount( 0 );
		// The trial is a paid plan, so the dataset job runs on the paid cadence — visible on screen.
		await expect( page.getByText( /dataset refresh: hourly/i ) ).toBeVisible();
	} );
} );
