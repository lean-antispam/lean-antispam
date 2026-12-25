<?php
/**
 * What the site may use right now: the purchased plan, or Free when the licence no longer holds.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * The degrade rule lives here, not in an adapter: an expired licence must drop gated features back to
 * Free and never disable protection (ADR-009).
 */
final class Entitlement {

	/**
	 * Use of()/free().
	 *
	 * @param Plan          $plan   Purchased plan.
	 * @param LicenseStatus $status Validity of the licence behind it.
	 * @param int|null      $sites  Sites the licence was sold for, null when the key does not say.
	 */
	private function __construct(
		private readonly Plan $plan,
		private readonly LicenseStatus $status,
		private readonly ?int $sites = null
	) {}

	/**
	 * Entitlement for a known plan and status.
	 *
	 * @param Plan          $plan   Purchased plan.
	 * @param LicenseStatus $status Validity of the licence behind it.
	 * @param int|null      $sites  Site budget from the key, null when unknown.
	 * @return self
	 */
	public static function of( Plan $plan, LicenseStatus $status, ?int $sites = null ): self {
		return new self( $plan, $status, $sites );
	}

	/**
	 * What an install without any licence has.
	 *
	 * @return self
	 */
	public static function free(): self {
		return new self( Plan::Free, LicenseStatus::Missing );
	}

	/**
	 * Purchased plan, whatever happened to the licence.
	 *
	 * @return Plan
	 */
	public function plan(): Plan {
		return $this->plan;
	}

	/**
	 * Validity of the licence behind the purchased plan.
	 *
	 * @return LicenseStatus
	 */
	public function status(): LicenseStatus {
		return $this->status;
	}

	/**
	 * How many sites the licence was sold for, or null when the key does not say.
	 *
	 * A budget is shown, never enforced locally: one install cannot see the others, so locking a site
	 * on a count it cannot verify would punish paying customers for a guess (ADR-066).
	 *
	 * @return int|null
	 */
	public function sites(): ?int {
		return $this->sites;
	}

	/**
	 * Whether gated features are available.
	 *
	 * @return bool
	 */
	public function isEntitled(): bool {
		return $this->status->isEntitled();
	}

	/**
	 * Plan gates must read this, not `plan()`.
	 *
	 * @return Plan
	 */
	public function effectivePlan(): Plan {
		return $this->status->isEntitled() ? $this->plan : Plan::Free;
	}
}
