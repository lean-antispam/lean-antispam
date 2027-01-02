<?php
/**
 * How often this site refreshes its datasets, decided by the licence (ADR-063).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Platform\WordPress\Cron;

/**
 * The paid feature is *fresher* lists, not lists at all: every install keeps the daily refresh it
 * already had, and a plan with `Feature::PriorityDatasetRefresh` gets the hourly cadence. Nothing here
 * can make the job run less often than before, which is what keeps `Free` honest (ADR-062).
 */
final class DatasetRefreshPolicy {

	/**
	 * Builds the policy.
	 *
	 * @param PlanMatrix $matrix Feature table.
	 */
	public function __construct( private readonly PlanMatrix $matrix = new PlanMatrix() ) {
	}

	/**
	 * Recurrence for the dataset job under this entitlement.
	 *
	 * @param Entitlement $entitlement Current entitlement.
	 * @return string Cron recurrence name.
	 */
	public function recurrence( Entitlement $entitlement ): string {
		return $this->matrix->allows( $entitlement, Feature::PriorityDatasetRefresh )
			? Cron::RECURRENCE_PRIORITY
			: Cron::RECURRENCE_DEFAULT;
	}
}
