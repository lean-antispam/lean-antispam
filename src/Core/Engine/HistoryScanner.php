<?php
/**
 * Scores history that predates the plugin, without touching it (P7.3).
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\ScanBatch;
use AntiSpam\Core\Domain\ScanCandidate;
use InvalidArgumentException;

/**
 * The whole "mass cleanup" feature is this class plus an applier: the scan is a normal pipeline run
 * over rows that already exist.
 *
 * Two things here are not obvious and both are load-bearing:
 *
 * 1. **`canModerate` is forced to false.** A history row written by the site owner is not a trusted
 *    *submission* — ADR-097 coerces block/review/challenge to allow for moderators, and inheriting
 *    that flag would make the scan silently "find nothing" on exactly the site that installed the
 *    plugin. The scanner therefore downgrades the context instead of trusting the caller.
 * 2. **Nothing is written.** No log row, no status change, no counter: the caller decides what to
 *    persist, and the platform applier is the only thing that mutates. That is what makes the free
 *    scan safe to run on a production site as often as the admin likes.
 */
final class HistoryScanner {

	/**
	 * Builds the scanner.
	 *
	 * @param PipelineInterface $pipeline The same engine that scores live submissions.
	 */
	public function __construct(
		private readonly PipelineInterface $pipeline
	) {
	}

	/**
	 * Reads and scores one page of history.
	 *
	 * @param HistorySourceInterface $source Where the rows come from.
	 * @param HistoryKind            $kind Which history to read.
	 * @param int|null               $after Last identifier seen, null to start over.
	 * @param int                    $limit Rows to read this step.
	 * @param Context                $context Ambient facts; `canModerate` is overridden here.
	 * @return ScanBatch
	 *
	 * @throws InvalidArgumentException When the limit is not positive.
	 */
	public function scan(
		HistorySourceInterface $source,
		HistoryKind $kind,
		?int $after,
		int $limit,
		Context $context
	): ScanBatch {
		if ( $limit < 1 ) {
			throw new InvalidArgumentException( 'Scan limit must be at least 1.' );
		}

		$slice      = $source->page( $kind, $after, $limit );
		$untrusted  = $context->withCanModerate( false );
		$candidates = array();

		foreach ( $slice->rows() as $row ) {
			$objectId = (int) $row->id()->value();

			// A row without a usable identifier cannot be acted upon later, so it is not a candidate.
			if ( $objectId < 1 ) {
				continue;
			}

			$candidates[] = new ScanCandidate( $objectId, $kind, $this->pipeline->process( $row, $untrusted ) );
		}

		return new ScanBatch( $kind, $candidates, $slice->nextAfter() );
	}
}
