<?php
/**
 * T13 — the plan matrix is the only place where a feature meets money (S8, ADR-062).
 *
 * @package AntiSpam\Tests\Billing
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Billing;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Tests\Support\AddonPresence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two promises pinned here: Free sells nothing (so nothing already working can be taken away), and an
 * expired licence drops every feature while `Entitlement` keeps reporting what was bought.
 */
final class PlanMatrixTest extends TestCase {

	/**
	 * The rows are the add-on's (`pro/src/PlanTable.php`); a catalog build ships none, so every
	 * assertion here would compare against an empty matrix and mean nothing (ADR-083/116).
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! AddonPresence::available() ) {
			self::markTestSkipped( 'the paid add-on is not present: the plan rows live in pro/ (ADR-116)' );
		}
	}

	/**
	 * Free is the plan an unlicensed site has, so it must unlock none of the paid features.
	 *
	 * @return void
	 */
	public function test_free_sells_nothing(): void {
		$matrix = new PlanMatrix();

		foreach ( Feature::cases() as $feature ) {
			self::assertFalse(
				$matrix->allows( Entitlement::of( Plan::Free, LicenseStatus::Active ), $feature ),
				$feature->value . ' must not be sold on Free: Free keeps what 1.2 already ships.'
			);
		}
	}

	/**
	 * Each plan unlocks exactly its row, and the rows are cumulative.
	 *
	 * @return void
	 */
	public function test_each_plan_unlocks_its_own_row(): void {
		$matrix = new PlanMatrix();

		$expected = array(
			'solo'   => array( Feature::PriorityDatasetRefresh, Feature::LogRetentionExtended, Feature::SuppressionWorkflow, Feature::CustomLists, Feature::BulkCleanup, Feature::EmailAudit ),
			// Studio and Agency sell the same rows as Solo until a feature has code behind it; the policy
			// file (ADR-099) is a Studio row because it is an agency operation, not a solo convenience.
			'studio' => array( Feature::PriorityDatasetRefresh, Feature::LogRetentionExtended, Feature::SuppressionWorkflow, Feature::LogAnalytics, Feature::CustomLists, Feature::PowChallenge, Feature::RepeatOffenderLedger, Feature::ContentHashBlocklist, Feature::PolicyExportImport, Feature::BulkCleanup, Feature::EmailAudit, Feature::EarlyTuning, Feature::TrustedAuthorBadge ),
			'agency' => array( Feature::PriorityDatasetRefresh, Feature::LogRetentionExtended, Feature::SuppressionWorkflow, Feature::LogAnalytics, Feature::CustomLists, Feature::PowChallenge, Feature::WooOrderScoring, Feature::RepeatOffenderLedger, Feature::ContentHashBlocklist, Feature::PolicyExportImport, Feature::BulkCleanup, Feature::EmailAudit, Feature::EarlyTuning, Feature::TrustedAuthorBadge ),
		);

		foreach ( $expected as $slug => $features ) {
			$plan = Plan::from( $slug );

			self::assertSame( $features, $matrix->featuresOf( $plan ), $slug . ' sells the wrong feature set.' );

			foreach ( Feature::cases() as $feature ) {
				self::assertSame(
					\in_array( $feature, $features, true ),
					$matrix->allows( Entitlement::of( $plan, LicenseStatus::Active ), $feature ),
					$slug . ' / ' . $feature->value
				);
			}
		}
	}

	/**
	 * No feature may exist that nobody sells — a dead gate is a promise with no product behind it.
	 *
	 * @return void
	 */
	public function test_every_feature_is_sold_somewhere(): void {
		$matrix = new PlanMatrix();

		foreach ( Feature::cases() as $feature ) {
			self::assertNotSame( array(), $matrix->plansWith( $feature ), $feature->value . ' is sold by no plan.' );
		}
	}

	/**
	 * Every paid plan sells something; an empty row is a pricing decision nobody has taken.
	 *
	 * @return void
	 */
	public function test_every_paid_plan_sells_something(): void {
		$matrix = new PlanMatrix();

		foreach ( Plan::cases() as $plan ) {
			$features = $matrix->featuresOf( $plan );

			if ( Plan::Free === $plan ) {
				self::assertSame( array(), $features );

				continue;
			}

			self::assertNotSame( array(), $features, $plan->value . ' sells nothing.' );
		}
	}

	/**
	 * Moving between plans never shrinks the feature set for a live licence, and coming back to Free
	 * returns exactly the free set — the whole ladder is monotone and reversible (ADR-062).
	 *
	 * @return void
	 */
	public function test_the_plan_ladder_is_monotone_and_reversible(): void {
		$matrix = new PlanMatrix();
		$ladder = array( Plan::Free, Plan::Solo, Plan::Studio, Plan::Agency );

		foreach ( array( LicenseStatus::Active, LicenseStatus::Trial ) as $status ) {
			$entitlements = array_map(
				static fn ( Plan $plan ): Entitlement => Entitlement::of( $plan, $status ),
				$ladder
			);

			$sets = array_map(
				static fn ( Entitlement $entitlement ): array => array_values(
					array_map(
						static fn ( Feature $feature ): string => $feature->value,
						array_filter(
							Feature::cases(),
							static fn ( Feature $feature ): bool => $matrix->allows( $entitlement, $feature )
						)
					)
				),
				$entitlements
			);

			$steps = \count( $sets );

			for ( $step = 1; $step < $steps; $step++ ) {
				self::assertSame(
					array(),
					array_diff( $sets[ $step - 1 ], $sets[ $step ] ),
					$status->value . ': ' . $ladder[ $step ]->value . ' dropped a feature sold by ' . $ladder[ $step - 1 ]->value
				);
			}

			// Downgrade back to Free: the ladder unwinds to exactly the free row.
			self::assertSame( array(), $sets[0], $status->value . ': Free must sell nothing.' );
		}

		// A lapsed licence in the middle of the ladder lands on the same place as no licence at all.
		$free = array();
		foreach ( Feature::cases() as $feature ) {
			$free[ $feature->value ] = $matrix->allows( Entitlement::free(), $feature );
		}

		foreach ( Plan::cases() as $plan ) {
			foreach ( array( LicenseStatus::Expired, LicenseStatus::Revoked, LicenseStatus::Invalid, LicenseStatus::Missing ) as $status ) {
				$entitlement = Entitlement::of( $plan, $status );

				foreach ( Feature::cases() as $feature ) {
					self::assertSame(
						$free[ $feature->value ],
						$matrix->allows( $entitlement, $feature ),
						$plan->value . ' / ' . $status->value . ' must behave exactly like Free for ' . $feature->value
					);
				}
			}
		}
	}

	/**
	 * Statuses that still hold the licence.
	 *
	 * @return array<string,array{LicenseStatus}>
	 */
	public static function entitledStatuses(): array {
		return array(
			'active' => array( LicenseStatus::Active ),
			'trial'  => array( LicenseStatus::Trial ),
		);
	}

	/**
	 * A live licence unlocks the row.
	 *
	 * @param LicenseStatus $status Status under test.
	 * @return void
	 */
	#[DataProvider( 'entitledStatuses' )]
	public function test_a_live_licence_unlocks_the_row( LicenseStatus $status ): void {
		$matrix = new PlanMatrix();

		self::assertTrue( $matrix->allows( Entitlement::of( Plan::Studio, $status ), Feature::PriorityDatasetRefresh ) );
	}

	/**
	 * Statuses that no longer hold.
	 *
	 * @return array<string,array{LicenseStatus}>
	 */
	public static function lapsedStatuses(): array {
		return array(
			'expired' => array( LicenseStatus::Expired ),
			'refused' => array( LicenseStatus::Invalid ),
			'revoked' => array( LicenseStatus::Revoked ),
			'none'    => array( LicenseStatus::Missing ),
		);
	}

	/**
	 * A lapsed licence unlocks nothing, even though the plan is still displayed.
	 *
	 * @param LicenseStatus $status Status under test.
	 * @return void
	 */
	#[DataProvider( 'lapsedStatuses' )]
	public function test_a_lapsed_licence_unlocks_nothing( LicenseStatus $status ): void {
		$matrix      = new PlanMatrix();
		$entitlement = Entitlement::of( Plan::Agency, $status );

		foreach ( Feature::cases() as $feature ) {
			self::assertFalse( $matrix->allows( $entitlement, $feature ), $feature->value . ' must be gated when the licence lapsed.' );
		}
	}
}
