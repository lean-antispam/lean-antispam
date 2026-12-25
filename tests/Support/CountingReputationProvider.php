<?php
/**
 * Test double: reputation provider with a preset result and a call counter.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Support\Result;

/**
 * Used to prove caching (call count stays 1) and chain ordering.
 */
final class CountingReputationProvider implements ReputationProviderInterface {

	/**
	 * Number of lookups performed.
	 *
	 * @var int
	 */
	public int $calls = 0;

	/**
	 * Builds the provider.
	 *
	 * @param Result<\AntiSpam\Core\Domain\ReputationRecord> $result Result returned for every lookup.
	 * @param string                                         $identity Provider identity for cache keys.
	 */
	public function __construct(
		private Result $result,
		private readonly string $identity = 'counting'
	) {
	}

	/**
	 * Swaps the preset result, so a test can flip an upstream from failing to healthy (T9.17).
	 *
	 * @param Result<\AntiSpam\Core\Domain\ReputationRecord> $result New result.
	 * @return void
	 */
	public function respondWith( Result $result ): void {
		$this->result = $result;
	}

	/**
	 * Identity used in cache keys.
	 *
	 * @return string
	 */
	public function hashCode(): string {
		return $this->identity;
	}

	/**
	 * Returns the preset result.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		unset( $ip, $email );
		++$this->calls;

		return $this->result;
	}
}
