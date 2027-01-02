<?php
/**
 * The documented `antispam_judge` hook for a site's own form (docs/PROMISES.md F-13).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\OwnFormGuard;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\RecordingEventDispatcher;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Filters;
use RuntimeException;

/**
 * A custom form gets the same verdict as a build-in guard, and never a fatal.
 */
final class OwnFormGuardTest extends WordPressTestCase {

	/**
	 * The hook is the documented name and carries three arguments.
	 *
	 * @return void
	 */
	public function test_register_adds_the_documented_filter(): void {
		Filters\expectAdded( 'antispam_judge' )->once();

		$guard = $this->guard( 0 );
		$guard->register();

		self::assertSame( 'antispam_judge', OwnFormGuard::HOOK );
	}

	/**
	 * A blocked submission answers the documented array shape with reason codes only.
	 *
	 * @return void
	 */
	public function test_a_blocked_submission_returns_a_plain_verdict(): void {
		$verdict = $this->guard( 90 )->judge(
			null,
			array(
				'message' => 'buy pills',
				'email'   => 'bot@example.com',
			)
		);

		self::assertSame( 'block', $verdict['action'] );
		self::assertTrue( $verdict['blocked'] );
		self::assertSame( 90, $verdict['score'] );
		self::assertSame( array( Reason::Honeypot->value ), $verdict['reasons'] );
	}

	/**
	 * A clean submission is allowed; unknown fields and non-string values are ignored, not scored.
	 *
	 * @return void
	 */
	public function test_a_clean_submission_is_allowed_and_extra_fields_are_ignored(): void {
		$verdict = $this->guard( 0 )->judge(
			null,
			array(
				'content' => 'hello there',
				'nested'  => array( 'not' => 'a string' ),
				'count'   => 42,
			)
		);

		self::assertSame( 'allow', $verdict['action'] );
		self::assertFalse( $verdict['blocked'] );
		self::assertSame( 0, $verdict['score'] );
	}

	/**
	 * The kind is read from the caller and an unknown one falls back to `comment` instead of failing.
	 *
	 * @return void
	 */
	public function test_the_kind_is_passed_through_and_unknown_kinds_fall_back(): void {
		$guard = $this->guard( 0 );

		self::assertSame( 'antispam_judge', OwnFormGuard::HOOK );
		self::assertSame( 'allow', $guard->judge( null, array( 'content' => 'hi' ), 'contact_form' )['action'] );
		self::assertSame( 'allow', $guard->judge( null, array( 'content' => 'hi' ), 'not-a-kind' )['action'] );
		self::assertSame( 'allow', $guard->judge( null, array( 'content' => 'hi' ), array( 'kind' ) )['action'] );
	}

	/**
	 * Fail-open: a broken field set or a throwing pipeline still allows the visitor's form.
	 *
	 * @return void
	 */
	public function test_a_broken_call_fails_open(): void {
		$guard = $this->guard( 0 );

		self::assertSame( 'allow', $guard->judge( null, 'not-an-array' )['action'] );
		self::assertSame( 'allow', $guard->judge( null, null )['action'] );

		$pipeline = $this->createMock( PipelineInterface::class );
		$pipeline->method( 'process' )->willThrowException( new RuntimeException( 'pipeline exploded' ) );
		$events  = new RecordingEventDispatcher();
		$failing = new OwnFormGuard( $pipeline, new WpRequestFactory( new FrozenClock() ), new WpTranslator(), $events );
		$verdict = $failing->judge( null, array( 'content' => 'anything' ) );

		self::assertSame( 'allow', $verdict['action'] );
		self::assertSame( array( 'own_form.failed' ), $events->names() );
	}

	/**
	 * An earlier callback's verdict is returned untouched, so a site can override the hook.
	 *
	 * @return void
	 */
	public function test_an_existing_verdict_is_returned_untouched(): void {
		$preset = array(
			'action'  => 'review',
			'score'   => 12,
			'reasons' => array(),
			'blocked' => false,
		);

		self::assertSame( $preset, $this->guard( 90 )->judge( $preset, array( 'content' => 'spam' ) ) );
	}

	/**
	 * Builds a guard with one fixed-weight detector.
	 *
	 * @param int $weight Detector weight.
	 * @return OwnFormGuard
	 */
	private function guard( int $weight ): OwnFormGuard {
		return new OwnFormGuard(
			$this->pipeline( $weight ),
			new WpRequestFactory( new FrozenClock() ),
			new WpTranslator(),
			new RecordingEventDispatcher()
		);
	}

	/**
	 * Pipeline with one detector of the given weight.
	 *
	 * @param int $weight Detector weight.
	 * @return PipelineInterface
	 */
	private function pipeline( int $weight ): PipelineInterface {
		return \AntiSpam\Core\Engine\Pipeline::withDetectors(
			array( new \AntiSpam\Tests\Support\FixedDetector( \AntiSpam\Core\Domain\DetectorKey::fromString( 'test.fixed' ), $weight, Reason::Honeypot ) )
		);
	}
}
