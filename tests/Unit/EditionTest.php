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
}
