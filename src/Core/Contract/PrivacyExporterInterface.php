<?php
/**
 * Port: GDPR personal-data exporter (docs/TESTING.md T14).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

/**
 * Only hashed subjects are stored, so the exporter normally returns an empty set —
 * that emptiness is the privacy claim and must stay testable.
 */
interface PrivacyExporterInterface {

	/**
	 * Personal data held for an email address.
	 *
	 * @param string $email Address to look up.
	 * @return array<string,mixed> Export groups in the WordPress privacy format.
	 */
	public function export( string $email ): array;
}
