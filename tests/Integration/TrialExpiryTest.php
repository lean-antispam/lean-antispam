<?php
/**
 * Trial expiry on a real WordPress: fourteen days of the top plan, then Free with nothing lost.
 *
 * The unit suite proves `TrialPolicy` arithmetic against a frozen clock; what only a real site shows
 * is that the rows the screen writes are the rows the provider reads — the trial starts once, it
 * survives a second request, and the day after it ends every paid gate answers no while the free
 * protection stays exactly as it was (ADR-062/064).
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Pro\TrialPolicy;
use AntiSpam\Pro\WpLicenseProvider;
use AntiSpam\Tests\Support\AddonPresence;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\LicenseKeyFactory;

/**
 * The trial, the plan it buys, and the morning it stops.
 */
final class TrialExpiryTest extends WordPressTestCase {

	/**
	 * Schema and the paid plan rows.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		AddonPresence::skipIfMissing( $this );

		Installer::activate();
		\AntiSpam\Core\Support\EntitlementRegistry::declareRows( PlanTable::rows() );
	}

	/**
	 * While the trial runs the site is on Agency — every paid feature is allowed.
	 *
	 * @return void
	 */
	public function test_a_started_trial_gives_the_agency_plan(): void {
		$clock = new FrozenClock( '2026-12-01T12:00:00+00:00' );

		( new TrialPolicy( $clock ) )->start();

		self::assertNotSame( '', (string) \get_option( LicenseOptions::TRIAL_STARTED, '' ), 'the trial row was not written' );

		$entitlement = $this->provider( $clock )->entitlement();
		$matrix      = new PlanMatrix();

		self::assertSame( Plan::Agency, $entitlement->plan() );
		self::assertSame( LicenseStatus::Trial, $entitlement->status() );

		foreach ( array( Feature::BulkCleanup, Feature::CustomLists, Feature::PowChallenge, Feature::EarlyTuning, Feature::PriorityDatasetRefresh ) as $feature ) {
			self::assertTrue( $matrix->allows( $entitlement, $feature ), 'the trial does not sell ' . $feature->value );
		}

		self::assertSame( 14, ( new TrialPolicy( $clock ) )->daysLeft() );
	}

	/**
	 * On day 15 the site is Free, silently, and every paid gate says no.
	 *
	 * @return void
	 */
	public function test_the_day_after_the_trial_every_paid_gate_answers_no(): void {
		$start = new FrozenClock( '2026-12-01T12:00:00+00:00' );
		( new TrialPolicy( $start ) )->start();

		$after  = new FrozenClock( '2026-12-15T12:00:01+00:00' );
		$trial  = new TrialPolicy( $after );
		$matrix = new PlanMatrix();

		self::assertTrue( $trial->isOver(), 'the trial did not end after fourteen days' );
		self::assertFalse( $trial->isActive() );
		self::assertSame( 0, $trial->daysLeft() );

		$entitlement = $this->provider( $after )->entitlement();

		self::assertSame( Plan::Free, $entitlement->plan(), 'an ended trial still returns a paid plan' );
		self::assertSame( LicenseStatus::Missing, $entitlement->status() );

		foreach ( Feature::cases() as $feature ) {
			self::assertFalse( $matrix->allows( $entitlement, $feature ), 'an ended trial still sells ' . $feature->value );
		}
	}

	/**
	 * The trial is one-shot: a second click neither restarts nor extends it.
	 *
	 * @return void
	 */
	public function test_the_trial_cannot_be_restarted(): void {
		$clock = new FrozenClock( '2026-12-01T12:00:00+00:00' );

		( new TrialPolicy( $clock ) )->start();
		$first = (string) \get_option( LicenseOptions::TRIAL_STARTED, '' );

		( new TrialPolicy( new FrozenClock( '2026-12-10T12:00:00+00:00' ) ) )->start();

		self::assertSame( $first, (string) \get_option( LicenseOptions::TRIAL_STARTED, '' ), 'a second start moved the trial date' );
	}

	/**
	 * A stored licence key always decides; the trial never overrides it.
	 *
	 * @return void
	 */
	public function test_a_stored_key_is_never_overridden_by_the_trial(): void {
		$clock = new FrozenClock( '2026-12-01T12:00:00+00:00' );
		( new TrialPolicy( $clock ) )->start();

		// A key signed by somebody else's keypair: well-formed, never verifiable on this site.
		$trusted = LicenseKeyFactory::create();
		$forged  = LicenseKeyFactory::create();

		\update_option( LicenseOptions::KEY, $forged->key(), false );

		$entitlement = ( new WpLicenseProvider( $clock, $trusted->publicKey(), new TrialPolicy( $clock ) ) )->entitlement();

		self::assertSame( LicenseStatus::Invalid, $entitlement->status(), 'the trial masked a stored-but-unverifiable key' );
		self::assertSame( Plan::Free, $entitlement->plan() );
	}

	/**
	 * The provider the add-on really declares, on the clock under test.
	 *
	 * @param FrozenClock $clock Time source.
	 * @return WpLicenseProvider
	 */
	private function provider( FrozenClock $clock ): WpLicenseProvider {
		// An empty public key keeps the vendor key file out of the test: the trial path is what is
		// under test, and `VendorKey::tampered()` would make the answer depend on the checkout.
		return new WpLicenseProvider( $clock, '', new TrialPolicy( $clock ) );
	}
}
