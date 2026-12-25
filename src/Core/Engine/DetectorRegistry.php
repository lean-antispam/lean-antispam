<?php
/**
 * Declarative detector set: which signals are switched on for this site.
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Contract\EventDispatcherInterface;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Support\NullEventDispatcher;

/**
 * Disabling a detector must be visible, not silent: every skipped key is reported once (T1.5 spirit).
 */
final class DetectorRegistry {

	/**
	 * Registered detectors keyed by detector key.
	 *
	 * @var array<string, DetectorInterface>
	 */
	private readonly array $detectors;

	/**
	 * Builds the registry.
	 *
	 * @param iterable<DetectorInterface> $detectors Registered detectors.
	 * @param array<string,bool>          $enabled Per-key switch; missing keys default to enabled.
	 * @param EventDispatcherInterface    $events Telemetry sink.
	 */
	public function __construct(
		iterable $detectors,
		private readonly array $enabled = array(),
		private readonly EventDispatcherInterface $events = new NullEventDispatcher()
	) {
		$indexed = array();

		foreach ( $detectors as $detector ) {
			$indexed[ (string) $detector->key() ] = $detector;
		}

		\ksort( $indexed );

		$this->detectors = $indexed;
	}

	/**
	 * Detectors that are switched on, in key order.
	 *
	 * @return list<DetectorInterface>
	 */
	public function active(): array {
		return \array_values( \array_filter( $this->detectors, fn ( DetectorInterface $detector ): bool => $this->isEnabled( $detector->key() ) ) );
	}

	/**
	 * Keys that were switched off; emitted as events for observability.
	 *
	 * @return list<DetectorKey>
	 */
	public function disabled(): array {
		$disabled = array();

		foreach ( $this->detectors as $key => $detector ) {
			if ( $this->isEnabled( $detector->key() ) ) {
				continue;
			}

			$disabled[] = $detector->key();
			$this->events->dispatch( 'detector.disabled', array( 'detector' => $key ) );
		}

		return $disabled;
	}

	/**
	 * Whether a detector may run.
	 *
	 * @param DetectorKey $key Detector key.
	 * @return bool
	 */
	public function isEnabled( DetectorKey $key ): bool {
		return $this->enabled[ (string) $key ] ?? true;
	}

	/**
	 * Builds a pipeline over the enabled detectors.
	 *
	 * @param DecisionPolicy|null  $policy Decision policy.
	 * @param ScoreAggregator|null $aggregator Score aggregator.
	 * @return Pipeline
	 */
	public function pipeline( ?DecisionPolicy $policy = null, ?ScoreAggregator $aggregator = null ): Pipeline {
		return Pipeline::withDetectors( $this->active(), $policy, $aggregator );
	}
}
