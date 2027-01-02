<?php
/**
 * Kinds of submissions the engine can score.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Every platform adapter maps its entry points onto one of these cases.
 */
enum SubmissionKind: string {

	case Comment      = 'comment';
	case Registration = 'registration';
	case Checkout     = 'checkout';
	case ContactForm  = 'contact_form';
	case Api          = 'api';

	/**
	 * Whether a challenge (proof-of-work / captcha) is acceptable UX for this kind.
	 *
	 * @return bool
	 */
	public function allowsChallenge(): bool {
		return self::Api !== $this;
	}
}
