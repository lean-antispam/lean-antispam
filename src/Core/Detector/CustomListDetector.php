<?php
/**
 * The site's deny list as a detector: an explicit "block this" beats every heuristic (ADR-078).
 *
 * @package AntiSpam\Core\Detector
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Detector;

use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Full weight on purpose: the site owner wrote the pattern, so there is nothing for the heuristics to
 * second-guess. Only the patterns are logged, never the value that matched them.
 */
final class CustomListDetector implements DetectorInterface {

	/**
	 * Weight of a deny match: enough to reach Block on its own.
	 */
	public const WEIGHT = 100;

	/**
	 * How many matched patterns are reported.
	 */
	private const REPORTED = 3;

	/**
	 * Builds the detector.
	 *
	 * @param CustomListInterface $lists Site lists.
	 */
	public function __construct( private readonly CustomListInterface $lists ) {
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return DetectorKey::fromString( 'custom_list' );
	}

	/**
	 * Every entry point can match: an address, a domain or a user agent is present everywhere.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		unset( $kind );

		return true;
	}

	/**
	 * Reports a deny match.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		unset( $context );

		$patterns = $this->lists->denies( $submission );

		if ( array() === $patterns ) {
			return Detection::none( $this->key() );
		}

		return new Detection(
			$this->key(),
			self::WEIGHT,
			Reason::CustomList,
			array( 'patterns' => \substr( \implode( ',', \array_slice( $patterns, 0, self::REPORTED ) ), 0, 191 ) )
		);
	}
}
