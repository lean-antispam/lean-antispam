<?php
/**
 * Test double: a reputation provider that fails the way a network does (T9.1–T9.3).
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Support\Result;
use RuntimeException;

/**
 * Faults a provider can present to the rest of the system:
 *  - `http`     server answered 500
 *  - `timeout`  request exceeded the budget
 *  - `dns`      host did not resolve
 *  - `tls`      certificate/handshake error
 *  - `garbage`  body was not the JSON we expect
 *
 * With `$throw = true` the double raises instead of returning a failure, which is what a transport
 * adapter does when the exception escapes — the port boundary has to catch it (see WpReputationProvider).
 */
final class FaultShimReputationProvider implements ReputationProviderInterface {

	/**
	 * Lookups performed, so a retry storm is visible as a number > 1.
	 *
	 * @var int
	 */
	public int $calls = 0;

	/**
	 * Builds the double.
	 *
	 * @param string $fault Fault kind: http, timeout, dns, tls or garbage.
	 * @param string $identity Provider identity used in cache keys.
	 * @param bool   $raiseException Throw a RuntimeException instead of returning a failure.
	 */
	public function __construct(
		private readonly string $fault = 'timeout',
		private readonly string $identity = 'fault-shim',
		private readonly bool $raiseException = false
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
	 * Always fails; counts how often it was asked.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 * @throws RuntimeException When the double is configured to throw.
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		++$this->calls;
		unset( $ip, $email );

		if ( $this->raiseException ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message is asserted in tests, never rendered.
			throw new RuntimeException( 'transport: ' . $this->fault );
		}

		return Result::err( new Failure( 'reputation.' . $this->fault, 'fault shim' ) );
	}
}
