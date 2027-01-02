/**
 * The Data card's backup controls in a real browser (docs/WP-UI-PLAN.md U3.3, ADR-267):
 * download a JSON, delete everything, restore the file, and the site has its data back.
 *
 * What only a browser proves here: the download link really carries a nonce and a file, the restore
 * form really uploads one (a plain multipart post, no script), and the notice after the redirect
 * comes back from the transient the handler wrote.
 */
import { expect, Page, test } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { ADDON_MISSING, ensurePaidPlan, expectNoA11yViolations, hasAddon, saveSettings, SETTINGS_PATH } from './support';

/** The Status screen: the dashboard, with the Data tab and its buttons (StatusPage::PAGE). */
const STATUS_PATH = '/wp-admin/admin.php?page=antispam-status';

const TELEMETRY = 'input[name="antispam_settings[telemetry_enabled]"]';

/** Turns the usage counters on, so the backup has a setting of its own to bring back. */
async function enableTelemetry( page: Page ): Promise<void> {
	await page.goto( SETTINGS_PATH );

	// The telemetry switch lives inside a collapsed disclosure, like every "advanced" group on this
	// screen: open them all, the way a keyboard user would with Enter on the summary.
	await page.evaluate( () => {
		for ( const details of Array.from( document.querySelectorAll( 'details.las-details' ) ) ) {
			( details as HTMLDetailsElement ).open = true;
		}
	} );

	const box = page.locator( TELEMETRY );

	if ( await box.isChecked() ) {
		return;
	}

	await box.check();
	await saveSettings( page );
}

test.describe( 'site backup and restore', () => {
	test.skip( ! hasAddon(), ADDON_MISSING );

	test( 'the card downloads the data, deletes it and brings it back from the file', async ( { page } ) => {
		await ensurePaidPlan( page );
		await enableTelemetry( page );

		// 1. The download: a link with a nonce, answered with a file.
		await page.goto( STATUS_PATH );

		const [ download ] = await Promise.all( [
			page.waitForEvent( 'download' ),
			page.getByRole( 'link', { name: 'Download the backup (JSON)' } ).click(),
		] );

		expect( download.suggestedFilename() ).toMatch( /^antispam-backup-\d{4}-\d{2}-\d{2}-\d{6}\.json$/ );

		const path = await download.path();
		const file = JSON.parse( await readFile( path, 'utf8' ) ) as Record< string, any >;

		expect( file.format ).toBe( 'lean-antispam-backup' );
		expect( file.version ).toBe( 1 );
		expect( file.options['antispam_settings']?.telemetry_enabled ).toBe( '1' );
		expect( file.options ).not.toHaveProperty( 'antispam_license_key' );
		expect( file.tables ).toHaveProperty( 'decisions' );

		await expectNoA11yViolations( page, [ '#wpadminbar', '#adminmenuwrap' ] );

		// 2. Delete everything, the way the card does it: the modal is the confirmation (ADR-263).
		await page.locator( 'button:has-text("Delete all data now")' ).click();
		await expect( page.locator( '.las-modal' ) ).toBeVisible();
		await page.locator( '.las-modal__ok' ).click();
		await expect( page.locator( '.las-toast--ok' ).last() ).toBeVisible();

		await page.goto( SETTINGS_PATH );
		await expect( page.locator( TELEMETRY ) ).not.toBeChecked();

		// "Delete all data" is the plugin's own uninstall, so the licence/trial rows are gone too and
		// the backup card (paid, ADR-267) hides again: re-entitle the site before restoring.
		await ensurePaidPlan( page );

		// 3. Restore: a plain multipart post, so the browser really uploads the file.
		await page.goto( STATUS_PATH );
		await page.locator( 'input[name="antispam_backup_file"]' ).setInputFiles( path );
		await page.locator( '#antispam-backup-restore' ).click();

		await expect( page.locator( '.notice-success' ) ).toContainText( 'Backup restored:' );
		await expect( page.getByRole( 'link', { name: 'Download the copy saved before the last restore' } ) ).toBeVisible();

		// 4. The setting the file carried is back on the settings screen.
		await page.goto( SETTINGS_PATH );
		await expect( page.locator( TELEMETRY ) ).toBeChecked();
	} );
} );
