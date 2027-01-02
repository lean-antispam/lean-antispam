<?php
/**
 * Cryptographic randomness implementation of the injected entropy port.
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use AntiSpam\Core\Contract\RandomInterface;
use InvalidArgumentException;

/**
 * Lives in Shared, not Core: tests replace it with a deterministic implementation (ADR-008).
 */
final class SecureRandom implements RandomInterface {

	/**
	 * Random bytes from the platform CSPRNG.
	 *
	 * @param int $length Byte count, ≥ 1.
	 * @return string
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function bytes( int $length ): string {
		if ( $length < 1 ) {
			throw new InvalidArgumentException( 'Random length must be positive.' );
		}

		return \random_bytes( $length );
	}
}
