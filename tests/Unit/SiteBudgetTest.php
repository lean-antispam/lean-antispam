<?php
/**
 * T13 — the site budget is shown, never enforced (ADR-066).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Support\SiteBudget;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * One install cannot see the others, so the only honest behaviour is to count what it can see, say
 * so, and keep the extras on.
 */
final class SiteBudgetTest extends WordPressTestCase {

	/**
	 * A single-site install is one site, and a licence for one is not exceeded.
	 *
	 * @return void
	 */
	public function test_a_single_site_install_counts_one(): void {
		$budget = new SiteBudget( Entitlement::of( Plan::Solo, LicenseStatus::Active, 1 ) );

		self::assertSame( 1, $budget->used() );
		self::assertSame( 1, $budget->limit() );
		self::assertFalse( $budget->isExceeded() );
	}

	/**
	 * A network is counted site by site.
	 *
	 * @return void
	 */
	public function test_a_network_counts_its_sites(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( array( 1, 2, 3 ) );

		$budget = new SiteBudget( Entitlement::of( Plan::Studio, LicenseStatus::Active, 2 ) );

		self::assertSame( 3, $budget->used() );
		self::assertTrue( $budget->isExceeded() );
	}

	/**
	 * Lapsed licences and keys without a claim have no budget to compare against.
	 *
	 * @return void
	 */
	public function test_without_a_live_claim_there_is_no_budget(): void {
		self::assertNull( ( new SiteBudget( Entitlement::free() ) )->limit() );
		self::assertNull( ( new SiteBudget( Entitlement::of( Plan::Agency, LicenseStatus::Expired, 5 ) ) )->limit() );
		self::assertNull( ( new SiteBudget( Entitlement::of( Plan::Solo, LicenseStatus::Active ) ) )->limit() );
		self::assertFalse( ( new SiteBudget( Entitlement::of( Plan::Solo, LicenseStatus::Active, 5 ) ) )->isExceeded() );
	}
}
