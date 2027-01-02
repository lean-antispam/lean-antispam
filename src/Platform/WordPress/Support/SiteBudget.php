<?php
/**
 * How many sites the licence was sold for, against how many this install can see (ADR-066).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

use AntiSpam\Core\Domain\Entitlement;

/**
 * A budget, not a lock: one install cannot see the others, so a local count is only ever a hint. The
 * screen says "you are over" and nothing is switched off — a false positive here would punish a
 * paying customer, which is worse than a missed upsell.
 */
final class SiteBudget {

	/**
	 * Builds the budget.
	 *
	 * @param Entitlement $entitlement Current entitlement.
	 */
	public function __construct( private readonly Entitlement $entitlement ) {
	}

	/**
	 * Sites the licence covers, or null when the key does not say (or the licence lapsed).
	 *
	 * @return int|null
	 */
	public function limit(): ?int {
		return $this->entitlement->isEntitled() ? $this->entitlement->sites() : null;
	}

	/**
	 * Sites this install can see: the whole network on multisite, one otherwise.
	 *
	 * @return int
	 */
	public function used(): int {
		if ( ! \is_multisite() || ! \function_exists( 'get_sites' ) ) {
			return 1;
		}

		return \count(
			\get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		);
	}

	/**
	 * Whether the install appears to be over its budget.
	 *
	 * @return bool
	 */
	public function isExceeded(): bool {
		$limit = $this->limit();

		return null !== $limit && $this->used() > $limit;
	}
}
