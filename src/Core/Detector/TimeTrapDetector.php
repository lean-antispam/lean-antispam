<?php
/**
 * Time trap: a genuine human takes longer than a bot to fill a form.
 *
 * @package AntiSpam\Core\Detector
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Detector;

use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionKind;
use InvalidArgumentException;

/**
 * Reads `form_age_seconds` from meta. A negative age means clock skew or a replayed form and is
 * *not* treated as spam (T9.12) — the detector reports nothing rather than blocking a human.
 */
final class TimeTrapDetector implements DetectorInterface {

	/**
	 * Meta key carrying the elapsed seconds since the form was rendered.
	 */
	public const META_KEY = 'form_age_seconds';

	/**
	 * Builds the detector.
	 *
	 * @param int $minSeconds Fastest plausible human submission.
	 * @param int $weight Contribution, 0..100.
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		private readonly int $minSeconds = 2,
		private readonly int $weight = 35
	) {
		if ( $minSeconds < 0 ) {
			throw new InvalidArgumentException( 'Time trap threshold cannot be negative.' );
		}
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return DetectorKey::fromString( 'time_trap' );
	}

	/**
	 * Timing only applies to form-like submissions.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		return SubmissionKind::Api !== $kind;
	}

	/**
	 * Reports submissions that arrived faster than a human could type.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		unset( $context );

		$raw = $submission->meta( self::META_KEY );

		if ( null === $raw || 1 !== \preg_match( '/^-?\d{1,6}$/', $raw ) ) {
			return Detection::none( $this->key() );
		}

		$age = (int) $raw;

		if ( $age < 0 ) {
			return Detection::none( $this->key() );
		}

		if ( $age >= $this->minSeconds ) {
			return Detection::none( $this->key() );
		}

		return new Detection(
			$this->key(),
			$this->weight,
			Reason::TooFast,
			array(
				'age_seconds' => (string) $age,
				'min_seconds' => (string) $this->minSeconds,
			)
		);
	}
}
