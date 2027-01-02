<?php
/**
 * Port: does this mail domain accept mail? (P7.4)
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\DnsAnswer;

/**
 * One method on purpose: the caller only ever asks about MX reachability, and the port-size rule
 * keeps a port honest (ADR-007).
 *
 * Implementations may do I/O, so they are injected — detectors themselves stay pure. They must
 * never throw for a hostile or malformed domain: an unresolvable name is `DnsAnswer::unknown()`,
 * not an exception, because the request is somebody filling in a form (ADR-103).
 */
interface DnsResolverInterface {

	/**
	 * Whether the domain can receive mail.
	 *
	 * @param string $domain Lowercased domain part of an email address.
	 * @return DnsAnswer
	 */
	public function mx( string $domain ): DnsAnswer;
}
