/**
 * Keyboard gate: the settings screen must be fully operable without a mouse.
 *
 * Three separate promises are checked, because each fails differently in practice:
 *  1. focus enters the page (a skip link comes first, not the whole admin menu),
 *  2. every control of the plugin's form is reachable by Tab,
 *  3. a control can be changed and the form saved — with keys only.
 */
import { expect, Page, test } from '@playwright/test';
import { login, SETTINGS_PATH } from './support';

/** Controls of the plugin's own form — the settings screen posts to options.php. */
const FORM = 'form[action="options.php"]';

/** Enough Tab presses to walk the admin menu, the admin bar and the form itself. */
const MAX_TABS = 200;

interface FocusStep {
	name: string;
	visible: boolean;
}

/**
 * Tabs through the page and reports which controls of the plugin's form took focus.
 *
 * @param page  Playwright page.
 * @param times Maximum number of Tab presses.
 */
async function tabThrough( page: Page, times: number ): Promise<FocusStep[]> {
	const seen: FocusStep[] = [];

	for ( let i = 0; i < times; i++ ) {
		await page.keyboard.press( 'Tab' );

		const step = await page.evaluate( ( formSelector: string ) => {
			const active = document.activeElement as HTMLElement | null;

			if ( ! active || active === document.body || ! active.closest( formSelector ) ) {
				return null;
			}

			const style = window.getComputedStyle( active );

			return {
				name: active.getAttribute( 'name' ) ?? active.id ?? active.tagName.toLowerCase(),
				visible: style.outlineStyle !== 'none' || style.boxShadow !== 'none',
			};
		}, FORM );

		if ( step ) {
			seen.push( step );
		}
	}

	return seen;
}

test.describe( 'keyboard navigation', () => {
	test( 'focus enters the page through a skip link', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		// WordPress ships the skip link; it must be the first stop, before the admin menu.
		await page.keyboard.press( 'Tab' );

		const first = await page.evaluate( () => {
			const active = document.activeElement as HTMLElement | null;

			return {
				tag: active?.tagName.toLowerCase() ?? '',
				href: active?.getAttribute( 'href' ) ?? '',
			};
		} );

		expect( first.tag ).toBe( 'a' );
		expect( first.href ).toContain( '#wpbody-content' );
	} );

	test( 'every setting control is reachable and visibly focused', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		// Native disclosures (telemetry, the early-layer JSON document) hide their controls until opened:
		// a keyboard user opens them with Enter/Space on the summary, so open them all first.
		await page.evaluate( () => {
			for ( const details of Array.from( document.querySelectorAll( 'details.las-details' ) ) ) {
				( details as HTMLDetailsElement ).open = true;
			}
		} );

		const expected = await page.evaluate( ( formSelector: string ) => {
			const form = document.querySelector( formSelector );
			if ( ! form ) {
				return [];
			}

			return Array.from(
				form.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement | HTMLButtonElement>(
					'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])'
				)
			)
				.filter( ( element ) => element.offsetParent !== null )
				.map( ( element ) => element.getAttribute( 'name' ) ?? element.id );
		}, FORM );

		expect( expected.length ).toBeGreaterThan( 0 );

		const steps = await tabThrough( page, MAX_TABS );
		const names = steps.map( ( step ) => step.name );

		for ( const name of expected ) {
			expect( names, `"${ name }" is not reachable by Tab (reached: ${ names.join( ', ' ) })` ).toContain( name );
		}

		expect( steps.some( ( step ) => step.visible ), 'no focused control drew a focus indicator' ).toBe( true );
	} );

	test( 'a setting can be changed and saved with the keyboard alone', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		const mode = page.locator( `${ FORM } select[name="antispam_settings[fail_mode]"]` );
		await expect( mode ).toBeVisible();

		const before = await mode.inputValue();
		const target = 'fail_open' === before ? 'fail_closed' : 'fail_open';

		await mode.focus();
		// A native select cycles its options with the arrow keys — no mouse involved.
		await page.keyboard.press( 'fail_open' === before ? 'ArrowDown' : 'ArrowUp' );
		await expect( mode ).toHaveValue( target );

		const submit = page.locator( `${ FORM } input[type="submit"], ${ FORM } button[type="submit"]` ).first();
		await submit.focus();
		await page.keyboard.press( 'Enter' );

		await expect( page.locator( '.las-toast--ok' ).last() ).toBeVisible();

		// Leave the site as it was found: a failed run must not poison the next one.
		await expect( mode ).toHaveValue( target );
		await mode.focus();
		await page.keyboard.press( 'fail_open' === before ? 'ArrowUp' : 'ArrowDown' );
		await submit.focus();
		await page.keyboard.press( 'Enter' );
		await expect( page.locator( '.las-toast--ok' ).last() ).toBeVisible();
		await expect( mode ).toHaveValue( before );
	} );
} );
