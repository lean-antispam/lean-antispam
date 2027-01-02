<?php
/**
 * One declarative table: which plan sells which optional feature (ADR-062).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use AntiSpam\Core\Support\EntitlementRegistry;

/**
 * The only place where a feature is tied to money. Every gate calls `allows()` with an `Entitlement`
 * — never with a raw `Plan` — so an expired licence loses the options and keeps the protection.
 * `Free` is absent on purpose: it sells nothing, and "not listed" must mean "not sold", never
 * "unknown, so allow".
 */
final class PlanMatrix {

	/**
	 * Plan slug => features it unlocks, ascending. Every higher plan keeps the lower plan's features.
	 *
	 * @var array<string,list<Feature>>
	 */
	private readonly array $matrix;

	/**
	 * Builds the table.
	 *
	 * @param array<string,list<Feature>>|null $matrix Rows to use, null to ask the current edition.
	 */
	public function __construct( ?array $matrix = null ) {
		$this->matrix = $matrix ?? self::editionRows();
	}

	/**
	 * A table that sells nothing — what a build without `PaidPlanTable` resolves to (ADR-083).
	 *
	 * Exists so a test can exercise the WordPress.org edition on a checkout that still has the paid
	 * file, without deleting it from the working tree.
	 *
	 * @return self
	 */
	public static function withoutPaidRows(): self {
		return new self( array() );
	}

	/**
	 * Rows this build is allowed to sell.
	 *
	 * Nothing is declared in a WordPress.org build — the paid rows live in the add-on plugin, which
	 * is not in that archive — so the table is empty and every gate answers "no" (ADR-083, ADR-084).
	 *
	 * @return array<string,list<Feature>>
	 */
	private static function editionRows(): array {
		return EntitlementRegistry::rows();
	}

	/**
	 * Whether the site may use a feature right now.
	 *
	 * @param Entitlement $entitlement Current entitlement.
	 * @param Feature     $feature Feature to check.
	 * @return bool
	 */
	public function allows( Entitlement $entitlement, Feature $feature ): bool {
		return \in_array( $feature, $this->featuresOf( $entitlement->effectivePlan() ), true );
	}

	/**
	 * Features a plan sells, in declaration order.
	 *
	 * @param Plan $plan Plan.
	 * @return list<Feature>
	 */
	public function featuresOf( Plan $plan ): array {
		return \array_values( $this->matrix[ $plan->value ] ?? array() );
	}

	/**
	 * Plans that sell a feature — the completeness gate uses this to catch a feature nobody sells.
	 *
	 * @param Feature $feature Feature.
	 * @return list<Plan>
	 */
	public function plansWith( Feature $feature ): array {
		$plans = array();

		foreach ( Plan::cases() as $plan ) {
			if ( \in_array( $feature, $this->featuresOf( $plan ), true ) ) {
				$plans[] = $plan;
			}
		}

		return $plans;
	}
}
