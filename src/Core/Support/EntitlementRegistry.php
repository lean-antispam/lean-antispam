<?php
/**
 * Where an add-on declares what this install sells and what it bought — the only seam (ADR-084).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\Plan;

/**
 * Core cannot call WordPress hooks (`apply_filters` is a WP function), and the gates call
 * `new PlanMatrix()` in a dozen places, so the paid half of the product is declared here instead:
 * the add-on plugin registers its rows and its licence provider on `plugins_loaded`, and every
 * gate downstream keeps asking the same question it always asked.
 *
 * The default state is "nothing declared": an empty table sells nothing and
 * `NullLicenseProvider` says the site has no licence. That is exactly what a WordPress.org build
 * ships, and it is what an install with the add-on deactivated falls back to — no flag to flip, no
 * branch to forget (ADR-083).
 */
final class EntitlementRegistry {

	/**
	 * Plan slug => features it unlocks. Empty until an add-on declares them.
	 *
	 * @var array<string,list<Feature>>
	 */
	private static array $rows = array();

	/**
	 * Licence provider supplied by the add-on, null while none is declared.
	 *
	 * @var LicenseProviderInterface|null
	 */
	private static ?LicenseProviderInterface $provider = null;

	/**
	 * Declares the plan table. Called by the add-on, once, before the gates read it.
	 *
	 * Unknown plan slugs and values that are not `Feature` cases are dropped rather than trusted: a
	 * third-party add-on with a typo must sell less, never more.
	 *
	 * @param array<string,mixed> $rows Plan slug => features.
	 * @return void
	 */
	public static function declareRows( array $rows ): void {
		$clean = array();

		foreach ( Plan::cases() as $plan ) {
			$features = $rows[ $plan->value ] ?? array();

			if ( ! \is_array( $features ) ) {
				continue;
			}

			$valid = array();

			foreach ( $features as $feature ) {
				if ( $feature instanceof Feature && ! \in_array( $feature, $valid, true ) ) {
					$valid[] = $feature;
				}
			}

			if ( array() !== $valid ) {
				$clean[ $plan->value ] = $valid;
			}
		}

		self::$rows = $clean;
	}

	/**
	 * Declares the licence provider. The last declaration wins, so a white-label build can replace it.
	 *
	 * @param LicenseProviderInterface $provider Provider that answers `entitlement()`.
	 * @return void
	 */
	public static function declareProvider( LicenseProviderInterface $provider ): void {
		self::$provider = $provider;
	}

	/**
	 * Rows this install sells, or an empty array when no add-on declared any.
	 *
	 * @return array<string,list<Feature>>
	 */
	public static function rows(): array {
		return self::$rows;
	}

	/**
	 * Licence provider of this install.
	 *
	 * @return LicenseProviderInterface
	 */
	public static function provider(): LicenseProviderInterface {
		return self::$provider ?? new NullLicenseProvider();
	}

	/**
	 * Forgets every declaration — tests, and plugin deactivation.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$rows     = array();
		self::$provider = null;
	}
}
