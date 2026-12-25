<?php
/**
 * Test double: a reputation provider that raises whatever it was given (T9.1).
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Support\Result;
use Throwable;

/**
 * A throwing transport is the case the port boundary exists for: the decorator has to turn the
 * exception into a `Failure`, so tests need a provider that raises on demand.
 */
final class ThrowingReputationProvider implements ReputationProviderInterface {

	/**
	 * Builds the double.
	 *
	 * @param Throwable $throwable Exception raised by every lookup.
	 * @param string    $identity Provider identity for cache keys.
	 */
	public function __construct(
		private readonly Throwable $throwable,
		private readonly string $identity = 'throwing'
	) {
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
	 * Raises the preset exception.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @throws Throwable Always.
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		unset( $ip, $email );

		throw $this->throwable;
	}
}
