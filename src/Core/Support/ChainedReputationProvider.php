<?php
/**
 * Composite: tries providers in order and returns the first successful answer.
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
 * Ordering is a policy decision made by the platform adapter: local datasets first, then
 * a user-supplied key, then our cloud — each cheaper and more private than the next.
 */
final class ChainedReputationProvider implements ReputationProviderInterface {

	/**
	 * Providers in priority order.
	 *
	 * @var list<ReputationProviderInterface>
	 */
	private readonly array $providers;

	/**
	 * Builds the chain.
	 *
	 * @param iterable<ReputationProviderInterface> $providers Providers, highest priority first.
	 */
	public function __construct( iterable $providers ) {
		$list = array();

		foreach ( $providers as $provider ) {
			$list[] = $provider;
		}

		$this->providers = $list;
	}

	/**
	 * Identity of the whole chain.
	 *
	 * @return string
	 */
	public function hashCode(): string {
		$hashes = array_map(
			static fn ( ReputationProviderInterface $provider ): string => $provider->hashCode(),
			$this->providers
		);

		return 'chain:' . \implode( '+', $hashes );
	}

	/**
	 * First successful provider wins; all failures collapse into the last one.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		$last = null;

		foreach ( $this->providers as $provider ) {
			$result = $provider->lookup( $ip, $email );

			if ( $result->isOk() ) {
				return $result;
			}

			$last = $result;
		}

		return $last ?? Result::err( new Failure( 'reputation.no_provider' ) );
	}
}
