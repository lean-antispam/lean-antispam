<?php
/**
 * Tor exit nodes, resolved through the dataset port.
 *
 * @package AntiSpam\Core\Detector
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Detector;

use AntiSpam\Core\Contract\DatasetProviderInterface;
use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Tor is a weak signal on its own: privacy-conscious humans use it too, so the weight stays
 * moderate and the decision policy can answer with Challenge instead of Block.
 */
final class TorExitDetector implements DetectorInterface {

	/**
	 * Dataset holding the exit list.
	 */
	public const DATASET = 'tor-exit-nodes';

	/**
	 * Builds the detector.
	 *
	 * @param DatasetProviderInterface $datasets Dataset port.
	 * @param int                      $weight Contribution, 0..100.
	 */
	public function __construct(
		private readonly DatasetProviderInterface $datasets,
		private readonly int $weight = 45
	) {
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return DetectorKey::fromString( 'tor_exit' );
	}

	/**
	 * Any submission that carries a client address.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		return SubmissionKind::Api !== $kind;
	}

	/**
	 * Reports requests coming from a Tor exit node.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		unset( $context );

		$ip = $submission->ip();

		if ( null === $ip ) {
			return Detection::none( $this->key() );
		}

		$dataset = DatasetId::fromString( self::DATASET );

		if ( ! $this->datasets->has( $dataset, Subject::fromIp( $ip ) ) ) {
			return Detection::none( $this->key() );
		}

		return new Detection(
			$this->key(),
			$this->weight,
			Reason::TorExit,
			array( 'dataset_version' => (string) $this->datasets->version( $dataset ) )
		);
	}
}
