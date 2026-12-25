<?php
/**
 * Combines detector output into one score.
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\Score;

/**
 * Deliberately simple and additive: a weighted sum capped at Score::MAX keeps the scoring
 * explainable in support tickets and stable under mutation testing (T11).
 */
final class ScoreAggregator {

	/**
	 * Adds one detection to a score.
	 *
	 * @param Score     $score Current score.
	 * @param Detection $detection New signal.
	 * @return Score
	 */
	public function add( Score $score, Detection $detection ): Score {
		return $score->add( $detection );
	}

	/**
	 * Folds many detections into one score.
	 *
	 * @param iterable<Detection> $detections Signals.
	 * @return Score
	 */
	public function aggregate( iterable $detections ): Score {
		$score = Score::zero();

		foreach ( $detections as $detection ) {
			$score = $score->add( $detection );
		}

		return $score;
	}
}
