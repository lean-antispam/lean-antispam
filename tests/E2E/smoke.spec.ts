/**
 * T7 release smoke on a real WordPress: activate the plugin, get the first spam block, and leave no
 * PHP diagnostics behind.
 *
 * The promise from readme.txt ("install → activate → protection works, no configuration") is what
 * this file measures. It activates the plugin through the Plugins screen — not through the API — so
 * the activation hook, the migrations and the guards are exercised exactly as a site owner would.
 */
import { expect, Page, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { login, WP_ROOT } from './support';

/** The claim under test: from clicking "Activate" to a blocked submission. */
const ACTIVATION_BUDGET_MS = 60_000;

/**
 * The plugin's row on the Plugins screen, matched by any link that carries its slug.
 *
 * `data-slug` / `id="activate-<slug>"` are not dependable across WordPress releases, and the stand
 * symlinks the plugin, so the href with `plugin=lean-antispam%2Flean-antispam.php` is the stable bit.
 */
const ROW = 'tr:has(a[href*="lean-antispam"])';

/** Comment text nobody will confuse with a passing comment. */
/**
 * Unique per run. WordPress refuses a comment that duplicates an existing one ("Duplicate comment"),
 * and the stand is reused between runs, so a fixed string would never be stored a second time.
 */
function spamText(): string {
	return `Buy cheap viagra casino online payday loan ${ Date.now() } http://spam-one.example http://spam-two.example http://spam-three.example`;
}

/**
 * Click a plugin action link on the Plugins screen and wait until the row reflects the new state.
 *
 * Waiting for the notice is not enough: it is already on the page from an earlier action, so the
 * caller moves on and can cancel the redirect — the plugin then stays active and the next step reads
 * a stale screen. The row flipping is the real confirmation.
 *
 * @param page   Playwright page, already on plugins.php.
 * @param action "activate" or "deactivate".
 */
async function pluginAction( page: Page, action: 'activate' | 'deactivate' ): Promise<void> {
	const row = ROW;
	const opposite = action === 'activate' ? 'deactivate' : 'activate';

	await expect( page.locator( `${ row } a[href*="action=${ action }"]` ), `no ${ action } link` ).toBeVisible();
	await page.locator( `${ row } a[href*="action=${ action }"]` ).click();
	await expect( page.locator( `${ row } a[href*="action=${ opposite }"]` ), `the row still offers ${ action }` ).toBeVisible();
}

test.describe( 'release smoke', () => {
	test( 'the first spam block lands within 60 s of activation', async ( { page, browser } ) => {
		await login( page );
		await page.goto( '/wp-admin/plugins.php' );

		// Start from a known state: an already-active plugin would make the measurement meaningless.
		const row = ROW;

		if ( await page.locator( `${ row } a[href*="action=deactivate"]` ).isVisible() ) {
			await pluginAction( page, 'deactivate' );
		}

		// The clock starts at the click a site owner makes, not at a WP-CLI call.
		const startedAt = Date.now();
		await pluginAction( page, 'activate' );

		// A visitor, not the admin: the guard must work for anonymous comment authors.
		const text = spamText();
		const visitor = await browser.newContext();
		const visitorPage = await visitor.newPage();

		try {
			await visitorPage.goto( '/?p=1' );
			await visitorPage.locator( '#author' ).fill( 'Smoke Visitor' );
			// A disposable domain plus spam wording clears the default block threshold (70): the two
			// signals are weighted 55 and up to 60, while spam text alone only reaches "review".
			await visitorPage.locator( '#email' ).fill( 'smoke@mailinator.com' );
			await visitorPage.locator( '#comment' ).fill( text );
			await visitorPage.locator( '#commentform #submit' ).click();
			await visitorPage.waitForLoadState( 'networkidle' );
		} finally {
			await visitor.close();
		}

		// Where the block is visible: WordPress files a 'spam' decision under Comments → Spam.
		// The row, not the bare text: WordPress renders the comment body twice (excerpt + hidden
		// full text), so a text locator would resolve to two elements and fail strict mode.
		await page.goto( '/wp-admin/edit-comments.php?comment_status=spam' );
		await expect( page.locator( '#the-comment-list tr', { hasText: text } ).first() ).toBeVisible();

		const elapsed = Date.now() - startedAt;
		expect( elapsed, `activation → first block took ${ elapsed } ms` ).toBeLessThan( ACTIVATION_BUDGET_MS );

		// Leave the stand the way the other specs expect it: the plugin active.
		await page.goto( '/wp-admin/plugins.php' );
		expect( await page.locator( `${ row } a[href*="action=deactivate"]` ).isVisible() ).toBe( true );
	} );

	test( 'the run leaves no PHP diagnostics in debug.log', async () => {
		const log = join( WP_ROOT, 'wp-content', 'debug.log' );

		let contents = '';

		try {
			contents = readFileSync( log, 'utf8' );
		} catch {
			// No debug.log at all is the best case: WordPress only creates it on the first message.
			return;
		}

		const ours = contents
			.split( '\n' )
			.filter( ( line ) => /AntiSpam|lean-antispam|antispam_/i.test( line ) );

		expect( ours, `PHP diagnostics from this plugin:\n${ ours.join( '\n' ) }` ).toEqual( [] );
	} );
} );
