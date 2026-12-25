<?php
/**
 * Content heuristics: spam keywords, link density, shouting and character flooding.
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
 * All sub-signals are summed and capped, so no single trick can push a submission to Block alone.
 */
final class KeywordDetector implements DetectorInterface {

	/**
	 * Hard cap of this detector's contribution.
	 */
	private const MAX_WEIGHT = 60;

	/**
	 * Keyword hits needed before keywords count at all.
	 */
	private const KEYWORDS_TO_SIGNAL = 1;

	/**
	 * Builds the detector.
	 *
	 * @param int $maxWeight Contribution ceiling, 0..100.
	 */
	public function __construct( private readonly int $maxWeight = self::MAX_WEIGHT ) {
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return DetectorKey::fromString( 'keywords' );
	}

	/**
	 * Only free-text submissions can be analysed.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		return \in_array( $kind, array( SubmissionKind::Comment, SubmissionKind::ContactForm, SubmissionKind::Registration ), true );
	}

	/**
	 * Scores the text.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		unset( $context );

		$text = $submission->content()->text();

		if ( $submission->content()->isBlank() ) {
			return Detection::none( $this->key() );
		}

		$keywords = SpamKeywords::matches( $text );
		$links    = $submission->content()->linkCount();
		$caps     = $this->capsRatio( $text );
		$flooded  = 1 === \preg_match( '/(.)\1{7,}/u', $text );
		$weight   = 0;

		if ( \count( $keywords ) >= self::KEYWORDS_TO_SIGNAL ) {
			$weight += \min( 40, 10 * \count( $keywords ) );
		}

		if ( $links >= 6 ) {
			$weight += 20;
		} elseif ( $links >= 3 ) {
			$weight += 15;
		}

		if ( $caps >= 0.6 ) {
			$weight += 10;
		}

		if ( $flooded ) {
			$weight += 5;
		}

		$weight = \min( $this->maxWeight, $weight );

		if ( 0 === $weight ) {
			return Detection::none( $this->key() );
		}

		return new Detection(
			$this->key(),
			$weight,
			Reason::KeywordScore,
			array(
				'keywords' => (string) \count( $keywords ),
				'links'    => (string) $links,
				'caps'     => \number_format( $caps, 2, '.', '' ),
				'flooded'  => $flooded ? '1' : '0',
			)
		);
	}

	/**
	 * Share of uppercase letters, 0.0 when there are no letters at all.
	 *
	 * @param string $text Text.
	 * @return float
	 */
	private function capsRatio( string $text ): float {
		$letters = \preg_match_all( '/\p{L}/u', $text );
		$uppers  = \preg_match_all( '/\p{Lu}/u', $text );

		if ( false === $letters || false === $uppers || 0 === $letters ) {
			return 0.0;
		}

		return $uppers / $letters;
	}
}
