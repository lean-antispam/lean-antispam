/**
 * Accessibility gate: every screen this plugin owns must pass axe at WCAG 2.1 AA.
 *
 * readme.txt claims WCAG 2.1 AA, so the claim is a test, not a sentence. WordPress core chrome is
 * not ours to fix and is excluded by selector where it is known to be noisy — never by switching a
 * rule off wholesale.
 */
import { expect, test } from '@playwright/test';
import { expectNoA11yViolations, login, SETTINGS_PATH } from './support';

test.describe( 'accessibility (axe, WCAG 2.1 AA)', () => {
	test( 'the settings screen is clean', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		await expect( page.locator( 'h1' ).first() ).toContainText( /anti-?spam/i );

		// The admin bar and the folded menu are core WordPress widgets: they are on every screen of
		// every plugin and their colour contrast is core's decision, not this plugin's.
		await expectNoA11yViolations( page, [ '#wpadminbar', '#adminmenuwrap' ] );
	} );

	test( 'the login screen is clean', async ( { page } ) => {
		await page.goto( '/wp-login.php' );
		await expect( page.locator( '#loginform' ) ).toBeVisible();

		await expectNoA11yViolations( page );
	} );

	test( 'the comment form is clean', async ( { page } ) => {
		// A stock install ships the "Hello world!" post with comments open — the exact place a
		// visitor meets this plugin.
		await page.goto( '/?p=1' );
		await expect( page.locator( '#commentform' ) ).toBeVisible();

		// The theme's block navigation ships a <ul> with non-<li> children in the current default
		// theme; that markup is the theme's, and it is on every page of the site, not on ours.
		await expectNoA11yViolations( page, [ '#wpadminbar', '.wp-block-navigation__container' ] );
	} );
} );
