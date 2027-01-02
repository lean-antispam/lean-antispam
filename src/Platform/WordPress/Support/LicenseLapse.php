<?php
/**
 * The day a paid plan was lost — and the 30 days of grace that follow it (docs/WP-UI-PLAN.md U3.1).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Shared\SystemClock;
use Psr\Clock\ClockInterface;

/**
 * Losing a plan used to lose data the same night: the ceiling dropped from 365 days to 30, and the
 * next daily purge deleted the rest of the log — while the CSV export, gated by the very same
 * feature, disappeared in the same minute (docs/WP-UI-PLAN.md F-16, F-17).
 *
 * So the moment a plan is lost is written down once (`antispam_license_lapsed_at`, not autoloaded) and
 * bought back for 30 days: the retention ceiling stays where it was, and the export works for as long
 * as there is something the next purge would delete. When a plan comes back the record is cleared, so
 * a second lapse is its own grace window.
 *
 * A site that never had a plan never lapses: `antispam_license_was_entitled` is what tells "lost" from
 * "never had", and only "lost" starts the clock — otherwise every free install would keep 365 days.
 */
final class LicenseLapse {

	/**
	 * Unix timestamp of the moment the paid plan was lost. Never autoloaded; written once per lapse.
	 */
	public const OPTION = 'antispam_license_lapsed_at';

	/**
	 * Whether this site has ever had a plan — the difference between a lapse and a fresh install.
	 */
	public const WAS_ENTITLED = 'antispam_license_was_entitled';

	/**
	 * Days the ceiling and the export survive a lapse.
	 */
	public const GRACE_DAYS = 30;

	/**
	 * Builds the tracker.
	 *
	 * @param LicenseProviderInterface|null $licence Entitlement source; the registry by default.
	 * @param ClockInterface                $clock Injected clock.
	 */
	public function __construct(
		private readonly ?LicenseProviderInterface $licence = null,
		private readonly ClockInterface $clock = new SystemClock()
	) {
	}

	/**
	 * Writes the lapse, clears it, or does nothing — the steady state writes no option at all.
	 *
	 * Called on `admin_init` and before the daily purge, so the record exists whichever comes first.
	 *
	 * @return void
	 */
	public function sync(): void {
		if ( $this->entitlement()->isEntitled() ) {
			if ( null !== $this->lapsedAt() ) {
				\delete_option( self::OPTION );
			}

			if ( '1' !== (string) \get_option( self::WAS_ENTITLED, '' ) ) {
				\update_option( self::WAS_ENTITLED, '1', false );
			}

			return;
		}

		if ( '1' !== (string) \get_option( self::WAS_ENTITLED, '' ) ) {
			return;
		}

		\update_option( self::OPTION, (string) $this->clock->now()->getTimestamp(), false );
		\delete_option( self::WAS_ENTITLED );
	}

	/**
	 * When the plan was lost, or null when this site never lost one.
	 *
	 * @return int|null Unix timestamp.
	 */
	public function lapsedAt(): ?int {
		return self::storedLapse();
	}

	/**
	 * The last day of grace, or null when there is no lapse to count from.
	 *
	 * @return int|null Unix timestamp.
	 */
	public function graceEndsAt(): ?int {
		$lapsed = $this->lapsedAt();

		return null === $lapsed ? null : $lapsed + ( self::GRACE_DAYS * \DAY_IN_SECONDS );
	}

	/**
	 * Whether the grace window is open right now.
	 *
	 * @return bool
	 */
	public function inGrace(): bool {
		$ends = $this->graceEndsAt();

		return null !== $ends && $this->clock->now()->getTimestamp() < $ends;
	}

	/**
	 * The same answer for callers that hold no clock — `RetentionCeiling`, `ExportGate`.
	 *
	 * @param ClockInterface|null $clock Injected clock.
	 * @return bool
	 */
	public static function graceActive( ?ClockInterface $clock = null ): bool {
		$lapsed = self::storedLapse();

		if ( null === $lapsed ) {
			return false;
		}

		return ( $clock ?? new SystemClock() )->now()->getTimestamp() < $lapsed + ( self::GRACE_DAYS * \DAY_IN_SECONDS );
	}

	/**
	 * Entitlement the tracker watches.
	 *
	 * @return Entitlement
	 */
	private function entitlement(): Entitlement {
		return ( $this->licence ?? EntitlementRegistry::provider() )->entitlement();
	}

	/**
	 * The stored lapse, if any.
	 *
	 * @return int|null Unix timestamp.
	 */
	private static function storedLapse(): ?int {
		$stored = \get_option( self::OPTION, '' );
		$lapsed = \is_scalar( $stored ) ? (int) $stored : 0;

		return $lapsed > 0 ? $lapsed : null;
	}
}
