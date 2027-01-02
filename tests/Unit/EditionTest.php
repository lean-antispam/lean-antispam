<?php
/**
 * ADR-083 / ADR-084 — separation of builds: the paid rows live in the add-on package, which the
 * catalog build does not ship.
 *
 * The packages themselves are checked by `bin/build-package.sh --edition=free|pro` and by the gates in
 * `bin/release-check.sh`; here the mechanism underneath is pinned: a table with no rows sells nothing,
 * every gate in the plugin answers "no" for it, and nothing is sold until an add-on declares rows.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Support\Edition;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Pro\ListPolicy;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The empty table is what a `.org` build resolves to once `PaidPlanTable.php` is gone.
 */
final class EditionTest extends WordPressTestCase {

	/**
	 * A build without the paid table sells nothing, for every plan and every status.
	 *
	 * @return void
	 */
	public function test_an_empty_table_sells_nothing(): void {
		$matrix = new PlanMatrix( array() );

		foreach ( Plan::cases() as $plan ) {
			self::assertSame( array(), $matrix->featuresOf( $plan ), $plan->value . ' must sell nothing without the paid table' );

			foreach ( Feature::cases() as $feature ) {
				self::assertFalse(
					$matrix->allows( Entitlement::of( $plan, LicenseStatus::Active ), $feature ),
					$plan->value . ' / ' . $feature->value
				);
			}
		}
	}

	/**
	 * The gates that read the matrix follow it: caps fall back to the free ones, nothing is "paid".
	 *
	 * @return void
	 */
	public function test_the_downstream_gates_follow_the_empty_table(): void {
		$paid  = Entitlement::of( Plan::Agency, LicenseStatus::Active );
		$orged = PlanMatrix::withoutPaidRows();

		self::assertSame( RetentionPolicy::FREE_DAYS, ( new RetentionPolicy() )->ceiling(), 'no add-on answers the ceiling' );
		self::assertSame( 0, ( new ListPolicy( $orged ) )->remaining( $paid, 0 ) );
	}

	/**
	 * With the add-on's rows declared — what these suites boot as — every existing behaviour holds.
	 *
	 * @return void
	 */
	public function test_an_install_with_the_add_on_sells_the_paid_plans(): void {
		self::assertTrue( Edition::hasPaidFeatures(), 'the add-on declares the paid rows' );
		self::assertNotSame( array(), ( new PlanMatrix() )->featuresOf( Plan::Solo ) );
	}

	/**
	 * Without the add-on there is nothing to sell and nothing to unlock — the catalog build.
	 *
	 * @return void
	 */
	public function test_without_the_add_on_nothing_is_sold(): void {
		EntitlementRegistry::reset();

		try {
			self::assertFalse( Edition::hasPaidFeatures() );
			self::assertSame( array(), ( new PlanMatrix() )->featuresOf( Plan::Agency ) );
		} finally {
			EntitlementRegistry::declareRows( PlanTable::rows() );
		}
	}

	/**
	 * ADR-163 — the free artifact ships inside `lean-antispam/`, like the add-on ships inside
	 * `lean-antispam-pro/`.
	 *
	 * WordPress installs a *folder*: an archive with files at its root is unpacked into a throwaway
	 * `lean-antispam-1.2.0-XXXX` directory, so `wp plugin install --force` reports success while the
	 * old plugin stays in place. That is how staging ended up with a Dec-24 free build and a fresh
	 * add-on, and the site fatalled on a constant the old free half did not define.
	 *
	 * @return void
	 */
	public function test_the_free_artifact_ships_inside_the_plugin_folder(): void {
		$script = (string) \file_get_contents( \dirname( __DIR__, 2 ) . '/bin/build-package.sh' );

		self::assertStringContainsString( 'stage="$work/pkg"', $script, 'the free build stages into its own directory' );
		self::assertStringContainsString( 'mkdir -p "$stage/lean-antispam"', $script, 'the archive root is the plugin folder' );
		self::assertStringContainsString( '( cd "$stage" && zip -qr "$artifact" lean-antispam )', $script, 'the zip is made from the folder, not from the tree' );
		self::assertStringContainsString( 'grep -qx -- "lean-antispam/$dev"', $script, 'dev-path gates speak the prefixed layout' );
		self::assertStringContainsString( 'grep -q -- "^lean-antispam/$dir"', $script, 'dev-directory gates speak the prefixed layout' );
	}

	/**
	 * ADR-233 — the artifact is a ZIP at an absolute path, or the build says why it is not.
	 *
	 * Both failures cost a deploy on 2026-12-29: on the self-hosted runner (no `zip`) the free build
	 * quietly produced a `.tar.gz` while `site.yml` uploads `dist/lean-antispam-*.zip`, and
	 * `addon.yml`'s relative `--out dist` wrote into the staging directory after `cd "$stage"`.
	 *
	 * @return void
	 */
	public function test_the_package_path_is_absolute_and_a_missing_zip_fails_loudly(): void {
		$script = (string) \file_get_contents( \dirname( __DIR__, 2 ) . '/bin/build-package.sh' );

		self::assertStringContainsString( 'out="$(cd "$out" && pwd)"', $script, '--out is resolved before any cd into the staging directory' );
		self::assertStringContainsString( 'FAIL zip is not installed', $script, 'a missing zip is a failure, not a silent .tar.gz' );
		self::assertStringContainsString( 'if [ "$format" = "zip" ] && ! command -v zip', $script, 'the guard fires before anything is archived' );
	}

	/**
	 * ADR-166 — dev and server-side files never travel to WordPress.org inside the free package.
	 *
	 * `deploy/` is the worst of them: nginx/FPM/cloud-init configs for the vendor's VPS. No runtime
	 * code reads any of these files, and the archive is what a reviewer unzips.
	 *
	 * @return void
	 */
	public function test_dev_and_infra_paths_are_export_ignored(): void {
		$attributes = (string) \file_get_contents( \dirname( __DIR__, 2 ) . '/.gitattributes' );

		foreach ( array( '/docker-compose.yml', '/infection.json5', '/reasonix.toml', '/bench-baseline.json', '/deploy' ) as $path ) {
			self::assertMatchesRegularExpression(
				'#^' . \preg_quote( $path, '#' ) . ' export-ignore$#m',
				$attributes,
				$path . ' must stay out of the release archive'
			);
		}

		$build = (string) \file_get_contents( \dirname( __DIR__, 2 ) . '/bin/build-package.sh' );
		self::assertStringContainsString( 'docker-compose.yml infection.json5 reasonix.toml bench-baseline.json', $build, 'the package gate names the dev files' );
		self::assertStringContainsString( 'for dir in tests/ docs/ bin/ pro/ .github/ deploy/; do', $build, 'and the dev directories, including deploy/' );
	}

	/**
	 * ADR-167 — the source-size gate measures what ships, and the listing gates cannot die of SIGPIPE.
	 *
	 * `du -sb .` minus a hand-written exclude list counted `site/`, `deploy/` and build scratch, so the
	 * gate reported 6.7 MB for sources that ship 3.0 MB. And `printf … | grep -q …` under
	 * `set -o pipefail` fails *because* grep matched early: printf gets SIGPIPE, the pipeline returns
	 * 141, and the release check reported "artifact has no POT file" while the POT was in the archive.
	 *
	 * @return void
	 */
	public function test_the_release_gates_measure_shipped_bytes_and_do_not_sigpipe(): void {
		$check = (string) \file_get_contents( \dirname( __DIR__, 2 ) . '/bin/release-check.sh' );

		self::assertStringContainsString(
			"git archive HEAD | tar -xO --exclude='pro/*' --exclude='composer.lock' | wc -c",
			$check,
			'the size gate measures the bytes that ship: pro/ and composer.lock never reach the package'
		);
		self::assertStringNotContainsString( 'printf \'%s\\n\' "$listing" | grep', $check, 'a herestring keeps pipefail off the listing gates' );
		self::assertStringContainsString( 'grep -qx \'lean-antispam/license-key.pub\'', $check, 'artifact paths carry the plugin folder prefix' );
	}
}
