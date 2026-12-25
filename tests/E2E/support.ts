/**
 * Shared helpers for the browser gates: a logged-in admin session and an axe scan.
 *
 * The credentials match bin/e2e-env.sh, which is what the specs talk to. Both are overridable so a
 * CI job (or a developer's own WordPress) can point the same specs somewhere else.
 */
import { expect, Page } from '@playwright/test';
import { existsSync } from 'node:fs';
import { join } from 'node:path';
import AxeBuilder from '@axe-core/playwright';

export const ADMIN_USER = process.env.E2E_ADMIN_USER ?? 'admin';
export const ADMIN_PASS = process.env.E2E_ADMIN_PASS ?? 'adminpass123';

/** The plugin's own screen: Settings → Anti-Spam. */
export const SETTINGS_PATH = '/wp-admin/admin.php?page=antispam';

/** Plugin slug — the directory bin/e2e-env.sh symlinks into the stand. */
export const PLUGIN_SLUG = 'lean-antispam';

/**
 * Absolute path of the WordPress the stand serves. bin/e2e-env.sh derives it from the same TMPDIR,
 * so a check that has to look at the file system (debug.log) needs no extra plumbing.
 */
export const WP_ROOT = process.env.E2E_WP_ROOT ?? join( process.env.TMPDIR ?? '/tmp', 'anti-spam-e2e', 'wordpress' );

/** WCAG 2.1 level A + AA — the level readme.txt claims. */
export const WCAG_TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ];

/**
 * Whether the paid add-on (`pro/`) is part of this tree. The public repository ships the free plugin
 * only (ADR-123), so the specs that drive the licence block, the trial and the paid screens skip
 * there instead of failing on a screen the free plugin does not render.
 *
 * Mirrors `tests/Support/AddonPresence.php`: `ANTISPAM_PRO_DIR` wins, otherwise `<root>/pro`.
 */
export function hasAddon(): boolean {
	const dir = process.env.ANTISPAM_PRO_DIR ?? join( __dirname, '..', '..', 'pro' );
	return existsSync( join( dir, 'autoload.php' ) );
}

/** Description for a skipped paid-only spec — one wording so the report says why. */
export const ADDON_MISSING = 'the paid add-on (pro/) is not part of this tree';

/**
 * Logs in through the real form, so the session the specs use is the one a person would get.
 *
 * @param page Playwright page.
 */
export async function login( page: Page ): Promise<void> {
	await page.goto( '/wp-login.php' );
	await page.locator( '#user_login' ).fill( ADMIN_USER );
	await page.locator( '#user_pass' ).fill( ADMIN_PASS );
	await page.locator( '#wp-submit' ).click();
	await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
}

/**
 * Runs axe and turns a violation list into one readable failure message.
 *
 * The raw axe output is unusable in CI logs — it prints the whole rule catalogue. This keeps the
 * failure to "which rule, on which element, and what to do about it".
 *
 * @param page   Playwright page.
 * @param ignore Elements that are not ours to fix (WordPress core chrome), as CSS selectors.
 */
export async function expectNoA11yViolations( page: Page, ignore: string[] = [] ): Promise<void> {
	let builder = new AxeBuilder( { page } ).withTags( WCAG_TAGS );

	for ( const selector of ignore ) {
		builder = builder.exclude( selector );
	}

	const results = await builder.analyze();
	const summary = results.violations.map( ( violation ) => {
		const nodes = violation.nodes.map( ( node ) => `  ${ node.target.join( ' ' ) }` ).join( '\n' );
		return `${ violation.id } (${ violation.impact }): ${ violation.help }\n${ nodes }`;
	} );

	expect( summary, `axe violations:\n${ summary.join( '\n\n' ) }` ).toEqual( [] );
}
