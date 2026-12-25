/**
 * Playwright gates (docs/TESTING.md §E2E): accessibility and keyboard navigation against a real
 * WordPress. The site comes from bin/e2e-env.sh — MariaDB + WordPress under PHP's built-in server,
 * so no Docker daemon is involved. `npm run e2e` is the whole contract: it provisions the site,
 * serves it, runs the specs and tears the server down again.
 */
import { defineConfig, devices } from '@playwright/test';

const port = Number( process.env.E2E_PORT ?? 8088 );
const baseURL = `http://127.0.0.1:${port}`;

export default defineConfig( {
	testDir: './tests/E2E',
	// One WordPress and one database: specs must not interleave their writes.
	fullyParallel: false,
	workers: 1,
	forbidOnly: !! process.env.CI,
	retries: process.env.CI ? 1 : 0,
	timeout: 60_000,
	expect: { timeout: 10_000 },
	reporter: process.env.CI ? [ [ 'list' ], [ 'html', { open: 'never' } ] ] : 'list',
	use: {
		baseURL,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		video: 'off',
		...devices[ 'Desktop Chrome' ],
	},
	webServer: {
		command: 'bin/e2e-env.sh',
		url: `${ baseURL }/wp-login.php`,
		reuseExistingServer: ! process.env.CI,
		timeout: 240_000,
		stdout: 'pipe',
		stderr: 'pipe',
	},
} );
