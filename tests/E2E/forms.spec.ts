/**
 * Contact Form 7 in a real browser (GAP-3): a visitor fills the form and the guard decides.
 *
 * `FormPluginsTest` proves the guard answers CF7's `wpcf7_spam` filter in-process. What only the
 * browser shows is the other half of the promise: the visitor is told the message was not sent, and
 * a clean message really goes through — CF7 answers over its own REST route, and the form's
 * `data-status` is what a visitor sees turn into `spam` or `sent`.
 *
 * The form is seeded by `bin/e2e-env.sh` (`bin/e2e-cf7-seed.php`); without CF7 the file skips.
 */
import { expect, test } from '@playwright/test';
import { login, SETTINGS_PATH } from './support';

/** The seeded page (bin/e2e-cf7-seed.php) with the one contact form. */
const CONTACT_PATH = '/?pagename=e2e-contact';

/** The decision log screen (DecisionLogPage::PAGE). */
const LOG_PATH = '/wp-admin/admin.php?page=antispam-log';

/** The form CF7 renders; `data-status` is the state its script writes back. */
const FORM = 'form.wpcf7-form';

/** A disposable domain the bundled dataset knows, plus spam wording. */
function spamMessage(): string {
	return `Buy cheap viagra casino online payday loan http://spam-one.example ${ Date.now() }`;
}

test.describe( 'contact form 7', () => {
	test( 'a spam submission is marked spam and a clean one is sent', async ( { browser } ) => {
		// The form is a visitor's, so the spec posts it from a logged-out context.
		const visitor = await browser.newContext();
		const visitorPage = await visitor.newPage();

		try {
			await visitorPage.goto( CONTACT_PATH );

			test.skip(
				0 === ( await visitorPage.locator( FORM ).count() ),
				'contact-form-7 is not installed on the stand (bin/e2e-env.sh could not download it)'
			);

			const form = visitorPage.locator( FORM );
			await expect( form ).toHaveCount( 1 );

			await visitorPage.locator( 'input[name="your-name"]' ).fill( 'Browser Visitor' );
			await visitorPage.locator( 'input[name="your-email"]' ).fill( 'visitor@mailinator.com' );
			await visitorPage.locator( 'textarea[name="your-message"]' ).fill( spamMessage() );
			await visitorPage.locator( 'input[type="submit"], button[type="submit"]' ).first().click();

			await expect( form ).toHaveAttribute( 'data-status', 'spam', { timeout: 15_000 } );
			await expect( visitorPage.locator( '.wpcf7-response-output' ) ).not.toBeEmpty();

			// A clean message from a real mailbox is delivered (mail is skipped on the stand).
			await visitorPage.locator( 'input[name="your-email"]' ).fill( 'visitor@example.org' );
			await visitorPage.locator( 'textarea[name="your-message"]' ).fill( 'Hello, I have a question about the plugin.' );
			await visitorPage.locator( 'input[type="submit"], button[type="submit"]' ).first().click();

			await expect( form ).toHaveAttribute( 'data-status', 'sent', { timeout: 15_000 } );
		} finally {
			await visitor.close();
		}
	} );

	test( 'the blocked submission is in the decision log the owner reads', async ( { page, browser } ) => {
		// Vote first, then look: the admin screen is where a site owner finds out why a message went.
		const visitor = await browser.newContext();
		const visitorPage = await visitor.newPage();

		try {
			await visitorPage.goto( CONTACT_PATH );

			test.skip(
				0 === ( await visitorPage.locator( FORM ).count() ),
				'contact-form-7 is not installed on the stand (bin/e2e-env.sh could not download it)'
			);

			await visitorPage.locator( 'input[name="your-name"]' ).fill( 'Browser Visitor' );
			await visitorPage.locator( 'input[name="your-email"]' ).fill( 'visitor@mailinator.com' );
			await visitorPage.locator( 'textarea[name="your-message"]' ).fill( spamMessage() );
			await visitorPage.locator( 'input[type="submit"], button[type="submit"]' ).first().click();
			await expect( visitorPage.locator( FORM ) ).toHaveAttribute( 'data-status', 'spam', { timeout: 15_000 } );
		} finally {
			await visitor.close();
		}

		await login( page );
		await page.goto( LOG_PATH );

		await expect( page.locator( 'h1' ) ).toContainText( /log|decision/i );
		await expect( page.locator( 'table.widefat tbody tr', { hasText: 'Contact form' } ).first() ).toBeVisible();
	} );
} );

test.describe( 'admin forms without a reload (ADR-263)', () => {
	test( 'saving settings stays on the page and shows a toast', async ( { page } ) => {
		await login( page );
		await page.goto( SETTINGS_PATH );

		// `framenavigated` also fires for the history.replaceState the script makes to drop the flag,
		// so count real document requests instead and leave a marker a reload would wipe.
		let documents = 0;
		page.on( 'request', ( request ) => {
			if ( 'document' === request.resourceType() ) {
				documents++;
			}
		} );
		await page.evaluate( () => {
			( window as unknown as { __lasMarker: number } ).__lasMarker = 1;
		} );

		const form = page.locator( 'form[action="options.php"]' );
		await form.locator( 'input[type="submit"], button[type="submit"]' ).first().click();

		const toast = page.locator( '.las-toasts .las-toast--ok' ).last();
		await expect( toast ).toBeVisible();
		await expect( page.locator( '.las-toasts' ) ).toHaveAttribute( 'role', 'status' );
		await expect( page.locator( '.las-toasts' ) ).toHaveAttribute( 'aria-live', 'polite' );

		expect( page.url() ).not.toContain( 'settings-updated' );
		expect( documents, 'the save must not reload the page' ).toBe( 0 );
		expect( await page.evaluate( () => ( window as unknown as { __lasMarker?: number } ).__lasMarker ) ).toBe( 1 );

		// No duplicate banner next to the toast.
		await expect( page.locator( '.las-wrap .notice-success' ) ).toHaveCount( 0 );

		// Focus is returned to the button the admin pressed, not lost to <body>.
		await expect( page.locator( 'form[action="options.php"] input[type="submit"], form[action="options.php"] button[type="submit"]' ).first() ).toBeFocused();
	} );

	test( 'deleting the stored data asks first, and Escape cancels without a request', async ( { page } ) => {
		await login( page );
		await page.goto( '/wp-admin/admin.php?page=antispam-status' );

		let posts = 0;
		page.on( 'request', ( request ) => {
			if ( 'POST' === request.method() && request.url().includes( 'admin-post.php' ) ) {
				posts++;
			}
		} );

		const trigger = page.locator( 'form:has(input[name="action"][value="antispam_data_delete"]) button[type="submit"]' );
		await trigger.click();

		await expect( page.locator( '.las-modal' ) ).toBeVisible();
		await expect( page.locator( '.las-modal__cancel' ) ).toBeFocused();

		await page.keyboard.press( 'Escape' );
		await expect( page.locator( '.las-modal' ) ).not.toBeVisible();
		expect( posts, 'cancel sends nothing' ).toBe( 0 );
		await expect( trigger ).toBeFocused();
	} );
} );
