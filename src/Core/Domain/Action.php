<?php
/**
 * What the engine decided to do with a submission.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Ordered by severity: Allow < Challenge < Review < Block.
 */
enum Action: string {

	case Allow     = 'allow';
	case Challenge = 'challenge';
	case Review    = 'review';
	case Block     = 'block';

	/**
	 * Whether the submission must not be persisted by the platform.
	 *
	 * @return bool
	 */
	public function isBlocking(): bool {
		return self::Block === $this;
	}

	/**
	 * Higher value wins when several policies apply.
	 *
	 * @return int
	 */
	public function severity(): int {
		return match ( $this ) {
			self::Allow     => 0,
			self::Challenge => 1,
			self::Review    => 2,
			self::Block     => 3,
		};
	}
}
