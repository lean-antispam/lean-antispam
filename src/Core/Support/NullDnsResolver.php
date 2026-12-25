<?php
/**
 * The resolver a host uses when it refuses to do DNS behind the site owner's back.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Domain\DnsAnswer;

/**
 * Always "unknown", which the detector reads as "no signal": a deployment without DNS support scores
 * exactly like a deployment whose resolver is down. Used by the standalone adapter, whose host
 * injects a real resolver or none at all.
 */
final class NullDnsResolver implements DnsResolverInterface {

	/**
	 * Never finds out anything.
	 *
	 * @param string $domain Domain.
	 * @return DnsAnswer
	 */
	public function mx( string $domain ): DnsAnswer {
		unset( $domain );

		return DnsAnswer::unknown();
	}
}
