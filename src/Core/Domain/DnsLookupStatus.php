<?php
/**
 * What a DNS lookup managed to establish about a mail domain (P7.4).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Three outcomes, and the third one is the important one: `Unknown` means "we did not find out",
 * which is never a signal. A resolver that times out, is missing on the host or answers with
 * garbage must look exactly like a resolver that was never asked (ADR-103).
 */
enum DnsLookupStatus: string {

	/**
	 * The domain can receive mail — an MX record, or the implicit MX of RFC 5321 §5.1 (an A/AAAA
	 * record on the domain itself).
	 */
	case Deliverable = 'deliverable';

	/**
	 * The domain exists in the request but resolves to nothing that accepts mail.
	 */
	case Missing = 'missing';

	/**
	 * No answer: resolver unavailable, timed out, or the name is not worth asking about.
	 */
	case Unknown = 'unknown';
}
