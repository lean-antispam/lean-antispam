<?php
/**
 * Port: optional IP/email reputation enrichment (ADR-004).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Support\Result;

/**
 * Never called on the critical path of every request: only above a local score threshold,
 * always through a cache and a circuit breaker.
 */
interface ReputationProviderInterface {

	/**
	 * Identity used in cache keys; must change when the upstream data changes scale.
	 *
	 * @return string
	 */
	public function hashCode(): string;

	/**
	 * Looks the subject up.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address, if any.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord> Successful value is a record; failures carry a Failure.
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result;
}
