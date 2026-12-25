<?php
/**
 * Commercial plan a site is entitled to (ADR-009: Core never trusts the billing vendor with it).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * `Free` is the plan of an install without a licence, so protection itself is never behind a paywall:
 * gated features degrade to this value instead of switching the plugin off.
 */
enum Plan: string {

	case Free   = 'free';
	case Solo   = 'solo';
	case Studio = 'studio';
	case Agency = 'agency';

	/**
	 * Whether this plan is sold.
	 *
	 * @return bool
	 */
	public function isPaid(): bool {
		return self::Free !== $this;
	}
}
