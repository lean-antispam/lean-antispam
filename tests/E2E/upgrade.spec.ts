/**
 * FR-5.14 / ADR-238: the paid add-on reminder in the catalog build — visible on the plugin's own
 * settings screen, clean under axe, reachable by Tab, and gone for good after one click.
 *
 * A build with the add-on prints nothing (the notice asks `Edition::hasPaidFeatures()`), so this
 * spec belongs to the free tree and skips where `pro/` is present.
 */
import { expect, Page, test } from '@playwright/test';
import { expectNoA11yViolations, hasAddon, login, SETTINGS_PATH } from './support';

/** The block itself: an informational notice that is not a WordPress core one. */
const NOTICE = 'div.notice-info[role="status"]';

/** Enough Tab presses to walk the admin menu, the admin bar and the settings screen. */
const MAX_TABS = 200;

/**
 * Tabs until the notice's dismiss button takes focus, and reports whether it got there at all.
 *
 * @param page Playwright page.
 */
async function tabToDismiss( page: Page ): Promise<boolean> {
	for ( let i = 0; i < MAX_TABS; i++ ) {
		await page.keyboard.press( 'Tab' );

		const focused = await page.evaluate( ( selector: string ) => {
			const active = document.activeElement as HTMLElement | null;

			return null !== active && active.matches( selector );
		}, `${ NOTICE } button[type="submit"]` );

		if ( focused ) {
			return true;
		}
	}

	return false;
}

test.describe( 'upgrade notice (catalog build)', () => {
	test.skip( hasAddon(), 'a build that ships the add-on shows no reminder at all' );

	test( 'it shows once, is keyboard-reachable, and dismissing it sticks', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		const notice = page.locator( NOTICE );
		await expect( notice ).toBeVisible();
		await expect( notice.locator( 'h2' ) ).toContainText( /history/i );

		// The whole screen with the notice on it, not the screen without it.
		await expectNoA11yViolations( page, [ '#wpadminbar', '#adminmenuwrap' ] );

		expect( await tabToDismiss( page ), 'the dismiss button is reachable by Tab' ).toBe( true );
		await page.keyboard.press( 'Enter' );

		await expect( page ).toHaveURL( /page=antispam/ );
		await expect( page.locator( NOTICE ) ).toHaveCount( 0 );

		await page.reload();
		await expect( page.locator( NOTICE ) ).toHaveCount( 0 );
	} );
} );
