<?php
/**
 * Pipeline decorator that throttles a subject before any detector runs (ADR-022).
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Domain\Submission;

/**
 * Rate limiting needs storage, and detectors must stay free of I/O, so throttling lives in a
 * decorator around the pipeline instead of inside a detector.
 */
final class RateLimitedPipeline implements PipelineInterface {

	/**
	 * Builds the decorator.
	 *
	 * @param PipelineInterface    $inner Inner pipeline.
	 * @param RateLimiterInterface $limiter Rate limiter port.
	 * @param RateLimitPolicy      $policy Shape of the limit.
	 */
	public function __construct(
		private readonly PipelineInterface $inner,
		private readonly RateLimiterInterface $limiter,
		private readonly RateLimitPolicy $policy = new RateLimitPolicy( 5, 600 )
	) {
	}

	/**
	 * Throttles, then delegates.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Decision
	 */
	public function process( Submission $submission, Context $context ): Decision {
		$ip = $submission->ip();

		if ( null === $ip || $ip->isLoopback() ) {
			// Loopback means "this machine" (WP-CLI, cron, a local proxy): throttling it only
			// punishes our own tooling and can lock a site out of its own REST API.
			return $this->inner->process( $submission, $context );
		}

		$key    = RateLimitKey::fromSubject( Subject::fromIp( $ip ), $submission->kind()->value );
		$result = $this->limiter->consume( $key, $this->policy );

		if ( $result->isAllowed() ) {
			return $this->inner->process( $submission, $context );
		}

		$detection = new Detection(
			DetectorKey::fromString( 'rate_limit' ),
			100,
			Reason::RateLimited,
			array(
				'limit'       => (string) $this->policy->limit(),
				'window'      => (string) $this->policy->windowSeconds(),
				'retry_after' => (string) $result->retryAfterSeconds(),
			)
		);

		return Decision::of( Action::Block, Score::zero()->add( $detection ) );
	}

	/**
	 * Detector keys, with the rate-limit gate reported first because it runs first.
	 *
	 * @return list<\AntiSpam\Core\Domain\DetectorKey>
	 */
	public function detectorKeys(): array {
		$keys   = $this->inner->detectorKeys();
		$keys[] = DetectorKey::fromString( 'rate_limit' );

		return $keys;
	}
}
