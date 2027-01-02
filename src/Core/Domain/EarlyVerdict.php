<?php
/**
 * What the early layer decided about one request.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Two questions, not one: *what* was decided and *whether it is enforced*. Keeping them apart is what
 * makes "log only" honest — the same verdict is produced, and the log shows exactly the decision that
 * an operator has not switched on yet (ADR-105).
 */
final class EarlyVerdict {

	/**
	 * Use the named constructors.
	 *
	 * @param Reason|null $reason Why, when the request was refused.
	 * @param bool        $enforced Whether the refusal is applied or only recorded.
	 * @param int         $status HTTP status for an enforced refusal.
	 * @param int         $retryAfter Seconds before retrying makes sense, 0 when not applicable.
	 */
	private function __construct(
		private readonly ?Reason $reason,
		private readonly bool $enforced,
		private readonly int $status = 403,
		private readonly int $retryAfter = 0
	) {
	}

	/**
	 * Nothing to do.
	 *
	 * @return self
	 */
	public static function allow(): self {
		return new self( null, false );
	}

	/**
	 * Refusal, enforced or only recorded.
	 *
	 * @param Reason $reason Why the request was refused.
	 * @param bool   $enforced Whether to apply it.
	 * @param int    $status HTTP status for an enforced refusal.
	 * @param int    $retryAfter Seconds until the window resets, 0 when unknown.
	 * @return self
	 */
	public static function deny( Reason $reason, bool $enforced, int $status = 403, int $retryAfter = 0 ): self {
		return new self( $reason, $enforced, $status, $retryAfter );
	}

	/**
	 * Whether the request is a refusal.
	 *
	 * @return bool
	 */
	public function isDenied(): bool {
		return null !== $this->reason;
	}

	/**
	 * Whether the refusal is applied rather than merely recorded.
	 *
	 * @return bool
	 */
	public function isEnforced(): bool {
		return $this->enforced;
	}

	/**
	 * Why.
	 *
	 * @return Reason|null
	 */
	public function reason(): ?Reason {
		return $this->reason;
	}

	/**
	 * Status code for an enforced refusal: 403 for a listed address (retrying will not help), 429 for a
	 * spent window (retrying later will).
	 *
	 * @return int
	 */
	public function httpStatus(): int {
		return $this->status;
	}

	/**
	 * Seconds until a retry makes sense, 0 when the refusal is not about time.
	 *
	 * @return int
	 */
	public function retryAfterSeconds(): int {
		return $this->retryAfter;
	}
}
