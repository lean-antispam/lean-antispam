<?php
/**
 * Explicit success/failure without exceptions (ADR-006).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Domain\Failure;
use LogicException;

/**
 * Success or failure with a typed value.
 *
 * `err()` returns `self<never>`: a failed result can stand in for a result of any type,
 * which is what makes `Result` usable as a port return type without casts.
 *
 * @template T
 */
final class Result {

	/**
	 * Whether this result carries a value.
	 *
	 * @var bool
	 */
	private readonly bool $ok;

	/**
	 * Success value.
	 *
	 * @var T
	 */
	private readonly mixed $value;

	/**
	 * Failure, if any.
	 *
	 * @var Failure|null
	 */
	private readonly ?Failure $failure;

	/**
	 * Use ok()/err().
	 *
	 * @param bool         $ok Success flag.
	 * @param T            $value Value.
	 * @param Failure|null $failure Failure.
	 */
	private function __construct( bool $ok, mixed $value, ?Failure $failure ) {
		$this->ok      = $ok;
		$this->value   = $value;
		$this->failure = $failure;
	}

	/**
	 * Successful result.
	 *
	 * @template U
	 * @param U $value Value.
	 * @return self<U>
	 */
	public static function ok( mixed $value ): self {
		return new self( true, $value, null );
	}

	/**
	 * Failed result.
	 *
	 * @param Failure $failure Why.
	 * @return self<never> Usable where a result of any type is expected.
	 */
	public static function err( Failure $failure ): self {
		// @phpstan-ignore-next-line return.type — a failed result carries no value, so T is never bound.
		return new self( false, null, $failure );
	}

	/**
	 * Success flag.
	 *
	 * @return bool
	 */
	public function isOk(): bool {
		return $this->ok;
	}

	/**
	 * Failure flag.
	 *
	 * @return bool
	 */
	public function isErr(): bool {
		return ! $this->ok;
	}

	/**
	 * Value of a successful result.
	 *
	 * @return T
	 * @throws LogicException When the argument is invalid.
	 */
	public function unwrap(): mixed {
		if ( ! $this->ok ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed.
			throw new LogicException( 'Called unwrap() on a failed Result: ' . (string) $this->failure );
		}

		return $this->value;
	}

	/**
	 * Value or a fallback.
	 *
	 * @template U
	 * @param U $fallback Fallback value.
	 * @return T|U
	 */
	public function unwrapOr( mixed $fallback ): mixed {
		return $this->ok ? $this->value : $fallback;
	}

	/**
	 * Failure, if the result is an error.
	 *
	 * @return Failure|null
	 */
	public function failure(): ?Failure {
		return $this->failure;
	}

	/**
	 * Maps the success value, passing failures through untouched.
	 *
	 * @template U
	 * @param callable(T):U $mapper Transformation.
	 * @return self<U>
	 */
	public function map( callable $mapper ): self {
		if ( ! $this->ok ) {
			return self::err( $this->failure ?? new Failure( 'result.unknown_failure' ) );
		}

		return self::ok( $mapper( $this->value ) );
	}
}
