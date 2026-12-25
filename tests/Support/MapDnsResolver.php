<?php
/**
 * Test double: a resolver that answers per domain, and records what it was asked.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Domain\DnsAnswer;

/**
 * The audit walks a whole base, so the interesting property is "one lookup per domain" — which needs a
 * stub that can be asked about many domains and still be counted.
 */
final class MapDnsResolver implements DnsResolverInterface {

	/**
	 * Domains asked about, in order.
	 *
	 * @var list<string>
	 */
	public array $asked = array();

	/**
	 * Builds the stub.
	 *
	 * @param array<string,DnsAnswer> $answers Domain => answer.
	 * @param DnsAnswer|null          $fallback Answer for anything not in the map.
	 */
	public function __construct(
		private readonly array $answers = array(),
		private readonly ?DnsAnswer $fallback = null
	) {
	}

	/**
	 * Answers from the map, or with the fallback.
	 *
	 * @param string $domain Domain.
	 * @return DnsAnswer
	 */
	public function mx( string $domain ): DnsAnswer {
		$this->asked[] = $domain;

		return $this->answers[ $domain ] ?? $this->fallback ?? DnsAnswer::unknown();
	}
}
