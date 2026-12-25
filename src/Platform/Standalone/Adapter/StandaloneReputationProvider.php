<?php
/**
 * Remote reputation for a standalone host that has not configured an endpoint: no call is made.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Support\Result;

/**
 * ADR-004: no key, no call. Answering "not configured" instead of inventing a score keeps the
 * pipeline honest — the decision is made by local detectors alone, and the degradation is logged by
 * `BreakerReputationProvider` like any other provider failure.
 */
final class StandaloneReputationProvider implements ReputationProviderInterface {

	/**
	 * Provider identity for cache keys and logs.
	 *
	 * @return string
	 */
	public function hashCode(): string {
		return 'standalone';
	}

	/**
	 * Reports that enrichment is not configured, without touching the network.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		unset( $ip, $email );

		return Result::err( new Failure( 'reputation.not_configured' ) );
	}
}
