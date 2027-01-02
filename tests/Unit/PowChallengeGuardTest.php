<?php
/**
 * ADR-079 — what the challenge tier actually does once proof-of-work is sold.
 *
 * Before this, `Action::Challenge` was a label: `isBlocking()` is true only for Block and `severity()`
 * of Challenge is 1, so a challenge-band submission was published like any other. The guard branch is
 * the whole feature, so it is asserted here: solved → published, unsolved → held, no feature → as 1.2.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Support\NullEventDispatcher;
use AntiSpam\Core\Support\ProofOfWork;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\CommentGuard;
use AntiSpam\Pro\PowChallenge;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * Weight 40 lands between the default challenge (35) and review (50) thresholds.
 */
final class PowChallengeGuardTest extends WordPressTestCase {

	/**
	 * Weight of the fixed detector.
	 */
	private const WEIGHT = 40;

	/**
	 * Stubs the sanitisers the request reader calls.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();

		$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
		$_POST['antispam_ts']       = (string) ( ( new FrozenClock() )->now()->getTimestamp() - 30 );
	}

	/**
	 * Clears the request.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset(
			$_POST[ PowChallenge::SEED_FIELD ],
			$_POST[ PowChallenge::TARGET_FIELD ],
			$_POST[ PowChallenge::COUNTER_FIELD ],
			$_POST['antispam_ts'],
			$_SERVER['REMOTE_ADDR'],
			$_SERVER['HTTP_USER_AGENT']
		);

		parent::tearDown();
	}

	/**
	 * Without the feature nothing changes: the challenge band passes, exactly as in 1.2.
	 *
	 * @return void
	 */
	public function test_without_the_feature_the_challenge_tier_still_passes(): void {
		self::assertSame( 1, $this->guard( null )->filter( 1, $this->comment() ) );
	}

	/**
	 * With the feature and no solution, the submission is held for review instead of published.
	 *
	 * @return void
	 */
	public function test_an_unsolved_challenge_is_held(): void {
		self::assertSame( 0, $this->guard( $this->challenge() )->filter( 1, $this->comment() ) );
	}

	/**
	 * A solved challenge publishes the submission and skips the review queue.
	 *
	 * @return void
	 */
	public function test_a_solved_challenge_is_published(): void {
		$challenge = $this->challenge();
		$guard     = $this->guard( $challenge );

		\ob_start();
		$challenge->render();
		$html = (string) \ob_get_clean();

		\preg_match( '/name="' . PowChallenge::SEED_FIELD . '" value="([^"]+)"/', $html, $seed );
		\preg_match( '/name="' . PowChallenge::TARGET_FIELD . '" value="([^"]+)"/', $html, $target );

		$seedValue  = $seed[1] ?? '';
		$difficulty = (int) ( $target[1] ?? 0 );
		$counter    = ProofOfWork::solve( $seedValue, $difficulty );

		self::assertNotNull( $counter );

		$_POST[ PowChallenge::SEED_FIELD ]    = $seedValue;
		$_POST[ PowChallenge::TARGET_FIELD ]  = (string) $difficulty;
		$_POST[ PowChallenge::COUNTER_FIELD ] = $counter;

		self::assertSame( 1, $guard->filter( 1, $this->comment() ) );
	}

	/**
	 * Guard over a pipeline that always scores in the challenge band.
	 *
	 * @param PowChallenge|null $pow Challenge, null when the plan does not sell it.
	 * @return CommentGuard
	 */
	private function guard( ?PowChallenge $pow ): CommentGuard {
		$clock = new FrozenClock();

		return new CommentGuard(
			Pipeline::withDetectors( array( new FixedDetector( DetectorKey::fromString( 'test.fixed' ), self::WEIGHT, Reason::Honeypot ) ) ),
			new WpRequestFactory( $clock ),
			new WpTranslator(),
			new NullEventDispatcher(),
			null,
			null,
			$pow
		);
	}

	/**
	 * The challenge under test.
	 *
	 * @return PowChallenge
	 */
	private function challenge(): PowChallenge {
		return new PowChallenge( new WpRequestReader(), 'guard-salt', new FrozenClock() );
	}

	/**
	 * A comment as WordPress hands it to the filter.
	 *
	 * @return array<string,mixed>
	 */
	private function comment(): array {
		return array(
			'comment_content'      => 'A perfectly ordinary comment.',
			'comment_author_email' => 'reader@example.org',
		);
	}
}
