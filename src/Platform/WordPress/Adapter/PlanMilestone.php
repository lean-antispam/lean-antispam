<?php
/**
 * The moment the effective plan changes: the only growth signal that can be measured offline.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\TelemetryInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\TelemetryEvent;
use AntiSpam\Core\Domain\TelemetryName;

/**
 * A licence is a signed key with no phone-home (ADR-062), so the vendor cannot count conversions on a
 * server: free → paid and paid → free only exist on the site itself. This class keeps the last plan it
 * saw in one non-autoloaded option and records a `plan_changed` event when the answer differs, which
 * makes "trial started", "converted" and "churned" countable in exactly one place (ADR-092).
 *
 * Two rules keep it honest: the **first** observation is a starting point, not a change (a fresh
 * install must not report a conversion), and nothing is recorded when the site owner has not opted in
 * — counters are local and opt-in, as the settings screen says.
 */
final class PlanMilestone {

	/**
	 * Option holding the last plan slug seen. Not autoloaded: read once per request at most.
	 */
	public const OPTION = 'antispam_plan_seen';

	/**
	 * Builds the observer.
	 *
	 * @param TelemetryInterface $telemetry Counter sink (a Null implementation when telemetry is off).
	 */
	public function __construct( private readonly TelemetryInterface $telemetry ) {
	}

	/**
	 * Compares the plan in force with the last one seen and records the difference.
	 *
	 * @param Entitlement $entitlement Entitlement resolved for this request.
	 * @return void
	 */
	public function observe( Entitlement $entitlement ): void {
		$current = $entitlement->effectivePlan()->value;
		$seen    = $this->seen();

		if ( $current === $seen ) {
			return;
		}

		\update_option( self::OPTION, $current, false );

		if ( '' === $seen ) {
			// First sight: remember where the site started, count nothing.
			return;
		}

		$this->telemetry->record(
			TelemetryEvent::of( TelemetryName::PlanChanged )
				->with( 'from', $seen )
				->with( 'to', $current )
		);
	}

	/**
	 * Plan recorded by a previous request, or an empty string on a site that never had one.
	 *
	 * @return string
	 */
	public function seen(): string {
		$stored = \get_option( self::OPTION, '' );

		return \is_string( $stored ) ? $stored : '';
	}

	/**
	 * Deletes the remembered plan. Called on uninstall, with the other owned options.
	 *
	 * @return void
	 */
	public static function clear(): void {
		\delete_option( self::OPTION );
	}
}
