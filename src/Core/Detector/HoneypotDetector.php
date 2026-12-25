<?php
/**
 * Honeypot field detector: hidden inputs that humans never fill in.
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

/**
 * Adapters pass the submitted values of the trap fields through submission meta, so the
 * detector stays free of I/O and works the same on every platform.
 */
final class HoneypotDetector implements DetectorInterface {

	/**
	 * Contribution when a trap field is filled.
	 */
	private const WEIGHT = 85;

	/**
	 * Meta keys treated as traps.
	 *
	 * @var list<string>
	 */
	private const DEFAULT_FIELDS = array( 'honeypot', 'hp_field', 'antispam_hp', 'website_url_confirm' );

	/**
	 * Builds the detector.
	 *
	 * @param list<string> $fields Meta keys that must stay empty.
	 * @param int          $weight Contribution, 0..100.
	 */
	public function __construct(
		private readonly array $fields = self::DEFAULT_FIELDS,
		private readonly int $weight = self::WEIGHT
	) {
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return DetectorKey::fromString( 'honeypot' );
	}

	/**
	 * Honeypots make no sense for API submissions.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		return SubmissionKind::Api !== $kind;
	}

	/**
	 * Reports a filled trap field.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		unset( $context );

		foreach ( $this->fields as $field ) {
			$value = $submission->meta( $field );

			if ( null === $value || '' === \trim( $value ) ) {
				continue;
			}

			return new Detection(
				$this->key(),
				$this->weight,
				Reason::Honeypot,
				array(
					'field'  => $field,
					'length' => (string) \strlen( $value ),
				)
			);
		}

		return Detection::none( $this->key() );
	}
}
