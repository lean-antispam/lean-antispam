<?php
/**
 * Port: entropy source, injected so tests stay deterministic (ADR-008).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

/**
 * Core must never call random_bytes() directly; tests use a frozen implementation.
 */
interface RandomInterface {

	/**
	 * Cryptographically strong random bytes.
	 *
	 * @param int $length Byte count, ≥ 1.
	 * @return string Raw bytes.
	 */
	public function bytes( int $length ): string;
}
