<?php
/**
 * Ambient facts a detector is allowed to see: site identity, locale, clock.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Everything from the current request that is *not* the submission itself. Immutable.
 */
final class Context {

	/**
	 * Builds a context.
	 *
	 * @param string         $siteId Opaque site identifier (hash in adapters, never a URL).
	 * @param bool           $canModerate Whether the caller may moderate the site (admin or editor).
	 *                                    Trusted callers are never blocked, reviewed or challenged
	 *                                    (ADR-097) — a site owner must not fight their own plugin.
	 * @param string         $locale Locale code, e.g. "uk" or "pt_BR".
	 * @param string         $requestId Correlation id for logs.
	 * @param ClockInterface $clock Injected time source (ADR-008).
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		private readonly string $siteId,
		private readonly bool $canModerate,
		private readonly string $locale,
		private readonly string $requestId,
		private readonly ClockInterface $clock
	) {
		if ( '' === $siteId ) {
			throw new InvalidArgumentException( 'Context site id must not be empty.' );
		}

		if ( 1 !== \preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?$/', $locale ) ) {
			throw new InvalidArgumentException( 'Context locale must look like "uk" or "pt_BR".' );
		}

		if ( '' === $requestId ) {
			throw new InvalidArgumentException( 'Context request id must not be empty.' );
		}
	}

	/**
	 * Opaque site identifier.
	 *
	 * @return string
	 */
	public function siteId(): string {
		return $this->siteId;
	}

	/**
	 * Whether the caller may moderate the site: an administrator or someone with
	 * `moderate_comments`. Only the adapter decides this; Core just honours it (ADR-097).
	 *
	 * @return bool
	 */
	public function canModerate(): bool {
		return $this->canModerate;
	}

	/**
	 * Locale code.
	 *
	 * @return string
	 */
	public function locale(): string {
		return $this->locale;
	}

	/**
	 * Correlation id.
	 *
	 * @return string
	 */
	public function requestId(): string {
		return $this->requestId;
	}

	/**
	 * Injected clock.
	 *
	 * @return ClockInterface
	 */
	public function clock(): ClockInterface {
		return $this->clock;
	}

	/**
	 * Copy marked as trusted (used by tests and admin-triggered checks).
	 *
	 * @param bool $canModerate New flag.
	 * @return self
	 */
	public function withCanModerate( bool $canModerate ): self {
		return new self( $this->siteId, $canModerate, $this->locale, $this->requestId, $this->clock );
	}
}
