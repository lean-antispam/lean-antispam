<?php
/**
 * Unit tests for the detector registry (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Engine\DetectorRegistry;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\RecordingEventDispatcher;
use AntiSpam\Tests\Support\SubmissionBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Switching a detector off must be visible in events, not silently ignored.
 */
final class DetectorRegistryTest extends TestCase {

	/**
	 * Enabled detectors run; disabled ones are reported once as an event.
	 *
	 * @return void
	 */
	public function test_enabled_and_disabled_detectors(): void {
		$events   = new RecordingEventDispatcher();
		$registry = new DetectorRegistry(
			array(
				new FixedDetector( DetectorKey::fromString( 'aaa.on' ), 80, Reason::Honeypot ),
				new FixedDetector( DetectorKey::fromString( 'zzz.off' ), 80, Reason::TorExit ),
			),
			array( 'zzz.off' => false ),
			$events
		);

		$active = $registry->active();

		self::assertCount( 1, $active );
		self::assertSame( 'aaa.on', (string) $active[0]->key() );

		$disabled = $registry->disabled();

		self::assertCount( 1, $disabled );
		self::assertSame( 'zzz.off', (string) $disabled[0] );
		self::assertSame( array( 'detector.disabled' ), $events->names() );
		self::assertSame( array( 'detector' => 'zzz.off' ), $events->events[0][1] );

		self::assertTrue( $registry->isEnabled( DetectorKey::fromString( 'aaa.on' ) ) );
		self::assertFalse( $registry->isEnabled( DetectorKey::fromString( 'zzz.off' ) ) );
		self::assertTrue( $registry->isEnabled( DetectorKey::fromString( 'unknown.key' ) ), 'Unknown keys default to enabled.' );
	}

	/**
	 * The pipeline built by the registry only runs enabled detectors.
	 *
	 * @return void
	 */
	public function test_pipeline_uses_only_enabled_detectors(): void {
		$registry = new DetectorRegistry(
			array(
				new FixedDetector( DetectorKey::fromString( 'aaa.on' ), 30, Reason::KeywordScore ),
				new FixedDetector( DetectorKey::fromString( 'zzz.off' ), 80, Reason::Honeypot ),
			),
			array( 'zzz.off' => false )
		);

		$pipeline = $registry->pipeline();
		$decision = $pipeline->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( 30, $decision->score()->value() );
		self::assertCount( 1, $pipeline->detectorKeys() );
	}

	/**
	 * An empty registry still produces a decision.
	 *
	 * @return void
	 */
	public function test_registry_with_empty_detector_list(): void {
		$registry = new DetectorRegistry( array() );

		self::assertCount( 0, $registry->active() );
		self::assertCount( 0, $registry->disabled() );
		self::assertSame( 0, $registry->pipeline()->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() )->score()->value() );
	}
}
