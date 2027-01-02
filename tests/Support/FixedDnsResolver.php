<?php
/**
 * Test double: a resolver whose answer is decided by the test.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Domain\DnsAnswer;
use RuntimeException;

/**
 * Also records what was asked, so a test can prove the detector stayed offline for a domain it should
 * never resolve (reserved TLDs) instead of merely happening to produce no signal.
 */
final class FixedDnsResolver implements DnsResolverInterface {

	/**
	 * Domains asked about, in order.
	 *
	 * @var list<string>
	 */
	public array $asked = array();

	/**
	 * Builds the stub.
	 *
	 * @param DnsAnswer|null $answer Answer to return; null makes every call throw.
	 * @param bool           $failing Whether to simulate a broken resolver.
	 */
	public function __construct(
		private readonly ?DnsAnswer $answer = null,
		private readonly bool $failing = false
	) {
	}

	/**
	 * Answers every domain the same way.
	 *
	 * @param string $domain Domain.
	 * @return DnsAnswer
	 *
	 * @throws RuntimeException When the test asked for a broken resolver.
	 */
	public function mx( string $domain ): DnsAnswer {
		$this->asked[] = $domain;

		if ( $this->failing || null === $this->answer ) {
			throw new RuntimeException( 'resolver unavailable' );
		}

		return $this->answer;
	}
}
