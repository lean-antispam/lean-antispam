<?php
/**
 * The resumable state of one history scan (P7.3).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\ScanBatch;
use AntiSpam\Core\Engine\HistoryScanner;
use Psr\Clock\ClockInterface;

/**
 * Progress lives in an option, not in the browser: a closed tab, a second admin, or `wp antispam scan`
 * on the same site all continue from where the last batch stopped.
 *
 * The cursor is `after` (last identifier read), so nothing is ever re-scanned and nothing is skipped
 * when rows are deleted behind the cursor — that is the whole reason the scan is keyset-paged.
 */
final class WpScanSession {

	/**
	 * Where the cursor lives. Not autoloaded: it is read on one screen only.
	 */
	public const OPTION = 'antispam_scan_state';

	/**
	 * Rows per step. A hundred is what a shared host survives: one identifier query, one hydration
	 * query, one insert per row.
	 */
	public const BATCH = 100;

	/**
	 * Builds the session.
	 *
	 * @param HistorySourceInterface $source Where rows come from.
	 * @param HistoryScanner         $scanner Core scanner.
	 * @param WpScanCandidateStore   $candidates Candidate table.
	 * @param ClockInterface         $clock Time source.
	 */
	public function __construct(
		private readonly HistorySourceInterface $source,
		private readonly HistoryScanner $scanner,
		private readonly WpScanCandidateStore $candidates,
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Histories this site can scan.
	 *
	 * @return list<HistoryKind>
	 */
	public function kinds(): array {
		return $this->source->kinds();
	}

	/**
	 * Current cursor.
	 *
	 * @return array{scan_id:string,kind:string,after:int,scanned:int,finished:bool,started_at:string}
	 */
	public function state(): array {
		$raw = \function_exists( 'get_option' ) ? \get_option( self::OPTION, array() ) : array();
		$raw = \is_array( $raw ) ? $raw : array();

		$kind = HistoryKind::tryFrom( (string) ( $raw['kind'] ?? '' ) ) ?? HistoryKind::Comment;

		return array(
			'scan_id'    => (string) ( $raw['scan_id'] ?? '' ),
			'kind'       => $kind->value,
			'after'      => (int) ( $raw['after'] ?? 0 ),
			'scanned'    => (int) ( $raw['scanned'] ?? 0 ),
			'finished'   => (bool) ( $raw['finished'] ?? false ),
			'started_at' => (string) ( $raw['started_at'] ?? '' ),
		);
	}

	/**
	 * Which history the current scan walks.
	 *
	 * @return HistoryKind
	 */
	public function kind(): HistoryKind {
		return HistoryKind::tryFrom( $this->state()['kind'] ) ?? HistoryKind::Comment;
	}

	/**
	 * Ambient facts for a scan: no request data at all, so nothing hostile can be inherited.
	 *
	 * `canModerate` is true here and is cleared by the scanner — the adapter describes the caller,
	 * Core decides that history is never trusted (ADR-097 + P7.3).
	 *
	 * @return Context
	 */
	public function context(): Context {
		$locale = \function_exists( 'determine_locale' ) ? \determine_locale() : 'en_US';
		$locale = (string) \preg_replace( '/^([a-z]{2,3})(_[A-Z]{2})?$/', '$1$2', $locale );

		if ( 1 !== \preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?$/', $locale ) ) {
			$locale = 'en_US';
		}

		$site = \function_exists( 'home_url' ) ? \home_url( '/' ) : 'site';

		return new Context(
			\substr( \hash( 'sha256', $site ), 0, 32 ),
			true,
			$locale,
			'scan-' . \substr( \hash( 'sha256', \uniqid( 'scan', true ) ), 0, 12 ),
			$this->clock
		);
	}

	/**
	 * Starts a fresh scan. Old candidates stay until retention deletes them: the review list is the
	 * only record that the earlier pass ran at all.
	 *
	 * @param HistoryKind $kind Which history to walk.
	 * @param int         $after Cursor to start from, 0 for the beginning.
	 * @return array{scan_id:string,kind:string,after:int,scanned:int,finished:bool,started_at:string}
	 */
	public function start( HistoryKind $kind, int $after = 0 ): array {
		$state = array(
			'scan_id'    => $this->scanId(),
			'kind'       => $kind->value,
			'after'      => \max( 0, $after ),
			'scanned'    => 0,
			'finished'   => false,
			'started_at' => $this->clock->now()->format( 'Y-m-d H:i:s' ),
		);

		$this->save( $state );

		return $state;
	}

	/**
	 * Clears the review list of the current scan and starts a fresh one from the beginning.
	 *
	 * That is what "Start over" on the screen means: the rows the admin was looking at go (`forget()`
	 * deletes them, they are the review list, not evidence the pass ran), the cursor resets, and the
	 * first batch is one press of the scan button away. Scanning inside the same request would put the
	 * same rows straight back into the table — exactly what the button was pressed to clear.
	 *
	 * @param HistoryKind $kind Which history to walk.
	 * @return array{scan_id:string,kind:string,after:int,scanned:int,finished:bool,started_at:string}
	 */
	public function restart( HistoryKind $kind ): array {
		$this->candidates->forget( $this->state()['scan_id'] );

		return $this->start( $kind );
	}

	/**
	 * Scans and stores one step.
	 *
	 * @param Context $context Ambient facts, passed straight to the scanner (which clears `canModerate`).
	 * @param int     $limit Rows this step.
	 * @param bool    $persist Whether to keep the candidates (false for `--dry-run`).
	 * @return ScanBatch
	 */
	public function next( Context $context, int $limit = self::BATCH, bool $persist = true ): ScanBatch {
		$state = $this->state();
		$kind  = HistoryKind::tryFrom( $state['kind'] ) ?? HistoryKind::Comment;

		if ( '' === $state['scan_id'] ) {
			$state = $this->start( $kind );
		}

		$batch = $this->scanner->scan( $this->source, $kind, $state['after'] > 0 ? $state['after'] : null, $limit, $context );

		if ( $persist ) {
			$this->candidates->store( $state['scan_id'], $batch );
		}

		$state['after']    = $batch->nextAfter() ?? $state['after'];
		$state['scanned'] += $batch->scanned();
		$state['finished'] = $batch->isLast() || 0 === $batch->scanned();

		$this->save( $state );

		return $batch;
	}

	/**
	 * Persists the cursor.
	 *
	 * @param array<string,mixed> $state New state.
	 * @return void
	 */
	private function save( array $state ): void {
		if ( \function_exists( 'update_option' ) ) {
			// Autoload off: a cursor is read on one screen, and options are loaded on every request.
			\update_option( self::OPTION, $state, false );
		}
	}

	/**
	 * Opaque identifier for one scan, so two passes never mix their candidates.
	 *
	 * @return string
	 */
	private function scanId(): string {
		return $this->clock->now()->format( 'YmdHis' ) . '-' . \substr( \hash( 'sha256', \uniqid( 'antispam-scan', true ) ), 0, 8 );
	}
}
