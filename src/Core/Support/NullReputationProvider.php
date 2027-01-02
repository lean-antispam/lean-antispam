<?php
/**
 * Reputation provider used when remote enrichment is disabled.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;

/**
 * Null Object instead of nullable collaborators (ADR-007): callers never branch on null.
 */
final class NullReputationProvider implements ReputationProviderInterface {

	/**
	 * Provider identity for cache keys and logs.
	 *
	 * @return string
	 */
	public function hashCode(): string {
		return 'null';
	}

	/**
	 * Always reports that enrichment is not configured.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		return Result::err( new Failure( 'reputation.disabled' ) );
	}
}
