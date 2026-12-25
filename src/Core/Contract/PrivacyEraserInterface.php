<?php
/**
 * Port: GDPR personal-data eraser (docs/TESTING.md T14).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

/**
 * Erasure must also purge derived cache entries and rate-limit buckets.
 */
interface PrivacyEraserInterface {

	/**
	 * Deletes everything held for an email address.
	 *
	 * @param string $email Address to erase.
	 * @return int Number of removed records.
	 */
	public function erase( string $email ): int;
}
