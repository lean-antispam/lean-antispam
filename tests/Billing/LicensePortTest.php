<?php
/**
 * T13 — licensing boundary: the Free default, the degrade-to-Free rule and the port's surface (S8).
 *
 * @package AntiSpam\Tests\Billing
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Billing;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Support\NullLicenseProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The promise this file pins: an install without billing is entitled to the Free plan rather than to
 * a broken licence, and a lapsed licence takes gated features away without touching protection.
 */
final class LicensePortTest extends TestCase {

	/**
	 * A platform that sells nothing registers the null provider and must still get a usable answer.
	 *
	 * @return void
	 */
	public function test_an_install_without_billing_gets_the_free_plan(): void {
		$entitlement = ( new NullLicenseProvider() )->entitlement();

		self::assertSame( Plan::Free, $entitlement->plan() );
		self::assertSame( LicenseStatus::Missing, $entitlement->status() );
		self::assertFalse( $entitlement->isEntitled() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * Statuses that keep the purchased plan usable.
	 *
	 * @return array<string,array{LicenseStatus}>
	 */
	public static function entitledStatuses(): array {
		return array(
			'active licence' => array( LicenseStatus::Active ),
			'trial, no card' => array( LicenseStatus::Trial ),
		);
	}

	/**
	 * An active licence or a trial keeps the plan that was bought.
	 *
	 * @param LicenseStatus $status Entitled status under test.
	 * @return void
	 */
	#[DataProvider( 'entitledStatuses' )]
	public function test_an_entitled_licence_keeps_the_purchased_plan( LicenseStatus $status ): void {
		$entitlement = Entitlement::of( Plan::Agency, $status );

		self::assertTrue( $entitlement->isEntitled() );
		self::assertSame( Plan::Agency, $entitlement->plan() );
		self::assertSame( Plan::Agency, $entitlement->effectivePlan() );
	}

	/**
	 * Statuses that must fall back to Free.
	 *
	 * @return array<string,array{LicenseStatus}>
	 */
	public static function lapsedStatuses(): array {
		return array(
			'expired licence'  => array( LicenseStatus::Expired ),
			'refused key'      => array( LicenseStatus::Invalid ),
			'never configured' => array( LicenseStatus::Missing ),
		);
	}

	/**
	 * Every lapsed status reads as Free for gating.
	 *
	 * @param LicenseStatus $status Lapsed status under test.
	 * @return void
	 */
	#[DataProvider( 'lapsedStatuses' )]
	public function test_a_lapsed_licence_degrades_gates_to_free( LicenseStatus $status ): void {
		$entitlement = Entitlement::of( Plan::Studio, $status );

		self::assertFalse( $entitlement->isEntitled() );
		self::assertSame( Plan::Studio, $entitlement->plan(), 'The settings screen still shows what was bought.' );
		self::assertSame( Plan::Free, $entitlement->effectivePlan(), 'Feature gates must read effectivePlan().' );
	}

	/**
	 * A new status must be decided, not inherited: this list is the decision.
	 *
	 * @return void
	 */
	public function test_every_licence_status_is_classified(): void {
		$entitled = array();

		foreach ( LicenseStatus::cases() as $status ) {
			if ( $status->isEntitled() ) {
				$entitled[] = $status->value;
			}
		}

		self::assertSame( array( 'active', 'trial' ), $entitled );
	}

	/**
	 * Free is the only plan an unlicensed install may be on.
	 *
	 * @return void
	 */
	public function test_free_is_the_only_plan_that_is_not_sold(): void {
		foreach ( Plan::cases() as $plan ) {
			self::assertSame( Plan::Free !== $plan, $plan->isPaid(), $plan->value . ' must be classified as paid or free.' );
		}
	}

	/**
	 * Core must not learn about keys, renewals or a vendor: a wider port means billing logic leaked in.
	 *
	 * @return void
	 */
	public function test_the_port_stays_one_question(): void {
		$interface = new ReflectionClass( LicenseProviderInterface::class );
		$methods   = array();

		foreach ( $interface->getMethods() as $method ) {
			$methods[] = $method->getName();
		}

		self::assertSame( array( 'entitlement' ), $methods );
	}
}
