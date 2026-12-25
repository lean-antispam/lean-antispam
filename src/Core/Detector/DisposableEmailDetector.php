<?php
/**
 * Disposable / burner email domains, resolved through the dataset port.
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
 * Only the email *domain* is looked up, so the address itself never leaves the request.
 */
final class DisposableEmailDetector implements DetectorInterface {

	/**
	 * Dataset holding the domain list.
	 */
	public const DATASET = 'disposable-domains';

	/**
	 * Builds the detector.
	 *
	 * @param DatasetProviderInterface $datasets Dataset port.
	 * @param int                      $weight Contribution, 0..100.
	 */
	public function __construct(
		private readonly DatasetProviderInterface $datasets,
		private readonly int $weight = 55
	) {
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return DetectorKey::fromString( 'disposable_email' );
	}

	/**
	 * Submissions that carry an email address.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		return \in_array(
			$kind,
			array( SubmissionKind::Registration, SubmissionKind::Checkout, SubmissionKind::ContactForm, SubmissionKind::Comment ),
			true
		);
	}

	/**
	 * Reports known disposable domains.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		unset( $context );

		$email = $submission->email();

		if ( null === $email ) {
			return Detection::none( $this->key() );
		}

		$domain = $email->domain();

		if ( '' === $domain ) {
			return Detection::none( $this->key() );
		}

		if ( ! $this->datasets->has( DatasetId::fromString( self::DATASET ), Subject::fromDomain( $domain ) ) ) {
			return Detection::none( $this->key() );
		}

		return new Detection(
			$this->key(),
			$this->weight,
			Reason::DisposableEmail,
			array(
				'domain_hash'     => \substr( \hash( 'sha256', $domain ), 0, 12 ),
				'dataset_version' => (string) $this->datasets->version( DatasetId::fromString( self::DATASET ) ),
			)
		);
	}
}
