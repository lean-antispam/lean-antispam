<?php
/**
 * Unit tests for Context, Decision and ScoreAggregator (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Engine\ScoreAggregator;
use AntiSpam\Tests\Support\FrozenClock;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Ambient request facts, decision reporting and score folding.
 */
final class ContextDecisionTest extends TestCase {

	/**
	 * Context exposes what the adapter put in, and can be copied as trusted.
	 *
	 * @return void
	 */
	public function test_context_accessors_and_trusted_copy(): void {
		$clock   = new FrozenClock();
		$context = new Context( 'site-hash', false, 'pt_BR', 'req-7', $clock );

		self::assertSame( 'site-hash', $context->siteId() );
		self::assertFalse( $context->canModerate() );
		self::assertSame( 'pt_BR', $context->locale() );
		self::assertSame( 'req-7', $context->requestId() );
		self::assertSame( $clock, $context->clock() );

		$trusted = $context->withCanModerate( true );

		self::assertTrue( $trusted->canModerate() );
		self::assertFalse( $context->canModerate() );
		self::assertSame( 'req-7', $trusted->requestId() );
	}

	/**
	 * Empty identifiers and odd locales are rejected.
	 *
	 * @return void
	 */
	public function test_context_validation(): void {
		$clock = new FrozenClock();

		$localeThrew = false;

		try {
			new Context( 'site', false, 'not a locale', 'req', $clock );
		} catch ( InvalidArgumentException $exception ) {
			$localeThrew = true;
		}

		$siteThrew = false;

		try {
			new Context( '', false, 'uk', 'req', $clock );
		} catch ( InvalidArgumentException $exception ) {
			$siteThrew = true;
		}

		$requestThrew = false;

		try {
			new Context( 'site', false, 'uk', '', $clock );
		} catch ( InvalidArgumentException $exception ) {
			$requestThrew = true;
		}

		self::assertTrue( $localeThrew );
		self::assertTrue( $siteThrew );
		self::assertTrue( $requestThrew );
	}

	/**
	 * A decision reports action, score and reason codes without PII.
	 *
	 * @return void
	 */
	public function test_decision_reporting(): void {
		$score    = Score::zero()
			->add( new Detection( DetectorKey::fromString( 'honeypot' ), 80, Reason::Honeypot ) );
		$decision = Decision::of( Action::Block, $score );

		self::assertSame( Action::Block, $decision->action() );
		self::assertSame( $score, $decision->score() );
		self::assertTrue( $decision->isBlocking() );
		self::assertSame( array( Reason::Honeypot ), $decision->reasons() );
		self::assertSame( 'action=block score=80 reasons=honeypot', $decision->describe() );
	}

	/**
	 * An empty score is described without reasons.
	 *
	 * @return void
	 */
	public function test_decision_without_signals(): void {
		$decision = Decision::of( Action::Allow, Score::zero() );

		self::assertFalse( $decision->isBlocking() );
		self::assertSame( 'action=allow score=0 reasons=-', $decision->describe() );
	}

	/**
	 * The aggregator folds many detections into one capped score.
	 *
	 * @return void
	 */
	public function test_aggregator_folds_detections(): void {
		$aggregator = new ScoreAggregator();

		$score = $aggregator->aggregate(
			array(
				new Detection( DetectorKey::fromString( 'aaa' ), 40, Reason::TooFast ),
				new Detection( DetectorKey::fromString( 'bbb' ), 40, Reason::KeywordScore ),
				new Detection( DetectorKey::fromString( 'ccc' ), 40, Reason::TorExit ),
			)
		);

		self::assertSame( Score::MAX, $score->value() );
		self::assertSame( 40, $aggregator->add( Score::zero(), new Detection( DetectorKey::fromString( 'ddd' ), 40, Reason::Honeypot ) )->value() );
	}
}
