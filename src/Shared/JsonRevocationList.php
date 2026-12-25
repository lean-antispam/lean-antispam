<?php
/**
 * Loads the vendor's revocation list, and refuses to use one that is too old (ADR-065).
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use AntiSpam\Core\Domain\RevocationList;
use Psr\Clock\ClockInterface;

/**
 * Grace window instead of a hard dependency: a site whose list is older than `MAX_AGE_DAYS` is not
 * punished for it — an expired copy could revoke a licence that the vendor already reinstated, so the
 * safe answer is "unknown". Downloads never happen here; the file arrives with the datasets.
 */
final class JsonRevocationList {

	/**
	 * How old a list may be before it is ignored. Long enough to survive a forgotten update, short
	 * enough that a refund takes effect within a month.
	 */
	public const MAX_AGE_DAYS = 30;

	/**
	 * Builds the loader.
	 *
	 * @param string         $path Path of the bundled list that shipped with the plugin.
	 * @param ClockInterface $clock Injected clock.
	 * @param string|null    $downloadedPath Path of the list the update channel wrote, if any.
	 * @param string         $publicKey base64url Ed25519 key a downloaded list must be signed with.
	 */
	public function __construct(
		private readonly string $path,
		private readonly ClockInterface $clock,
		private readonly ?string $downloadedPath = null,
		private readonly string $publicKey = ''
	) {
	}

	/**
	 * List to apply, or null when there is nothing trustworthy to apply.
	 *
	 * A downloaded list wins over the bundled one only when its signature verifies and it is not a
	 * replay; otherwise the site keeps using what shipped with the plugin (ADR-074).
	 *
	 * @return RevocationList|null
	 */
	public function load(): ?RevocationList {
		return $this->downloaded() ?? $this->bundled();
	}

	/**
	 * The list the update channel wrote, if it can be proven genuine.
	 *
	 * @return RevocationList|null
	 */
	private function downloaded(): ?RevocationList {
		$path = $this->downloadedPath;

		if ( null === $path || '' === $this->publicKey || ! \is_readable( $path ) ) {
			return null;
		}

		$signaturePath = $path . '.sig';

		if ( ! \is_readable( $signaturePath ) ) {
			return null;
		}

		$payload   = \file_get_contents( $path );
		$signature = \file_get_contents( $signaturePath );

		if ( ! \is_string( $payload ) || ! \is_string( $signature ) ) {
			return null;
		}

		$list = ( new SignedRevocationList( $this->publicKey ) )->verify( $payload, $signature );

		if ( null === $list ) {
			return null;
		}

		if ( $list->sequence() < 1 || $list->sequence() < SignedRevocationList::acceptedSequence( $path . '.state' ) ) {
			return null;
		}

		return $this->fresh( $list );
	}

	/**
	 * The list bundled with the plugin.
	 *
	 * @return RevocationList|null
	 */
	private function bundled(): ?RevocationList {
		if ( ! \is_readable( $this->path ) ) {
			return null;
		}

		$raw = \file_get_contents( $this->path );

		if ( ! \is_string( $raw ) ) {
			return null;
		}

		$list = SignedRevocationList::parse( $raw );

		return null === $list ? null : $this->fresh( $list );
	}

	/**
	 * Drops a list older than the grace window: an expired copy could revoke a reinstated licence.
	 *
	 * @param RevocationList $revocations Parsed list.
	 * @return RevocationList|null
	 */
	private function fresh( RevocationList $revocations ): ?RevocationList {
		$updated = $revocations->updatedAt();

		if ( null === $updated ) {
			return null;
		}

		return $updated->getTimestamp() + ( self::MAX_AGE_DAYS * \DAY_IN_SECONDS ) < $this->clock->now()->getTimestamp()
			? null
			: $revocations;
	}
}
