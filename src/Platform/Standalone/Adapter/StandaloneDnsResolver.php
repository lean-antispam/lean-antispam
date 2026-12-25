<?php
/**
 * No DNS from the library's own initiative (P7.4, ADR-103).
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Domain\DnsAnswer;

/**
 * The opposite of a hole in the adapter: a non-WordPress host decides what may go on the network, so
 * the default answers "unknown" and the email domain signal stays silent until the host injects its
 * own resolver through the container. Nothing here knows about `dns_get_record`.
 */
final class StandaloneDnsResolver implements DnsResolverInterface {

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
