<?php
/**
 * The report's seam: what the early layer refused, as counts (P7.5 C2, ADR-109).
 *
 * @package AntiSpam\Platform\WordPress\Cli
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

/**
 * Two methods, both shaped like the decision log's own reader: `record()` is called from the hot path
 * and must not do I/O, `summary()` is called from a screen or a command and may.
 *
 * `summary()` returns plain keys — `list`, `flood`, `tuning`, `would`, `bytes`, `bots`, `sampled` — for
 * the same reason `analytics()` does: the shape is documented here, and the CLI and the status panel
 * read one implementation so they cannot disagree (ADR-102).
 */
interface EarlyStatsInterface {

	/**
	 * Counts one refusal.
	 *
	 * @param string      $bucket Which rule refused it: `list`, `flood` or `tuning`.
	 * @param string|null $marker Crawler marker the client claimed, when it claimed one.
	 * @param int         $count How many refusals this call stands for.
	 * @return void
	 */
	public function record( string $bucket, ?string $marker = null, int $count = 1 ): void;

	/**
	 * Counts for the last N days.
	 *
	 * @param int $days Window, clamped by the implementation.
	 * @return array{list:int,flood:int,tuning:int,would:int,bots:array<string,int>,bytes:int,sampled:bool}
	 */
	public function summary( int $days ): array;
}
