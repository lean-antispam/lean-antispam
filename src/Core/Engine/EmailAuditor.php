<?php
/**
 * Reads the site's own history and counts addresses whose domain cannot receive mail (P7.4, ADR-104).
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Domain\DnsLookupStatus;
use AntiSpam\Core\Domain\EmailAuditReport;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\HistorySlice;
use AntiSpam\Core\Support\PublicDomain;
use InvalidArgumentException;
use Throwable;

/**
 * A report, not an operation: nothing is written, nothing is deleted, no row is marked. The paid part
 * is the walk over a base the site already has (`HistorySourceInterface`, P7.3) — the signal itself is
 * free, so a free site still gets the per-submission check (ADR-103).
 *
 * Two costs are handled here rather than in the caller:
 *
 * - one lookup per unique domain per run, because a thousand users share a handful of providers;
 * - keyset paging with an explicit cursor, so a run of 50 000 users can be resumed instead of timing
 *   out, and a growing table cannot make the same run skip rows.
 */
final class EmailAuditor {

	/**
	 * Rows read per page.
	 */
	public const BATCH = 100;

	/**
	 * Dead domains named in the report.
	 */
	public const DOMAIN_SAMPLE = 10;

	/**
	 * Builds the auditor.
	 *
	 * @param HistorySourceInterface $history The site's own rows.
	 * @param DnsResolverInterface   $dns Mail-domain port.
	 * @param int                    $batch Rows per page, 1..500.
	 *
	 * @throws InvalidArgumentException When the batch size is out of range.
	 */
	public function __construct(
		private readonly HistorySourceInterface $history,
		private readonly DnsResolverInterface $dns,
		private readonly int $batch = self::BATCH
	) {
		if ( $batch < 1 || $batch > 500 ) {
			throw new InvalidArgumentException( 'Audit batch size must be within 1..500.' );
		}
	}

	/**
	 * Walks one history kind and counts what the addresses look like.
	 *
	 * @param HistoryKind $kind History to read.
	 * @param int|null    $after Cursor from a previous report.
	 * @param int         $maxRows Ceiling for this run, so a CLI call cannot walk a million rows.
	 * @return EmailAuditReport
	 *
	 * @throws InvalidArgumentException When the ceiling is not positive.
	 */
	public function audit( HistoryKind $kind, ?int $after = null, int $maxRows = 500 ): EmailAuditReport {
		if ( $maxRows < 1 ) {
			throw new InvalidArgumentException( 'Audit row ceiling must be at least 1.' );
		}

		$cursor      = $after;
		$read        = 0;
		$checked     = 0;
		$deliverable = 0;
		$missing     = 0;
		$unknown     = 0;
		$without     = 0;
		$domains     = array();
		$answers     = array();

		while ( $read < $maxRows ) {
			$slice = $this->history->page( $kind, $cursor, \min( $this->batch, $maxRows - $read ) );

			if ( $slice->isEmpty() ) {
				$cursor = null;

				break;
			}

			foreach ( $slice->rows() as $row ) {
				++$read;

				$email = $row->email();

				if ( null === $email ) {
					++$without;

					continue;
				}

				++$checked;

				$domain = $email->domain();
				$status = $this->status( $domain, $answers );

				if ( DnsLookupStatus::Deliverable === $status ) {
					++$deliverable;

					continue;
				}

				if ( DnsLookupStatus::Missing === $status ) {
					++$missing;
					$domains[ $domain ] = ( $domains[ $domain ] ?? 0 ) + 1;

					continue;
				}

				++$unknown;
			}

			$cursor = $this->advance( $slice );

			if ( null === $cursor ) {
				break;
			}
		}

		\arsort( $domains );

		return new EmailAuditReport(
			$kind,
			$checked,
			$deliverable,
			$missing,
			$unknown,
			$without,
			\array_slice( $domains, 0, self::DOMAIN_SAMPLE, true ),
			$cursor
		);
	}

	/**
	 * Next cursor, or null when this page was the last one.
	 *
	 * @param HistorySlice $slice Page that was just read.
	 * @return int|null
	 */
	private function advance( HistorySlice $slice ): ?int {
		$next = $slice->nextAfter();

		return null !== $next && $next > 0 ? $next : null;
	}

	/**
	 * Resolves a domain once per run; reserved names never reach the network.
	 *
	 * @param string                        $domain Domain.
	 * @param array<string,DnsLookupStatus> $answers Memo for this run.
	 * @return DnsLookupStatus
	 */
	private function status( string $domain, array &$answers ): DnsLookupStatus {
		if ( isset( $answers[ $domain ] ) ) {
			return $answers[ $domain ];
		}

		$status = DnsLookupStatus::Unknown;

		if ( PublicDomain::isPublic( $domain ) ) {
			try {
				$status = $this->dns->mx( $domain )->status();
			} catch ( Throwable ) {
				// A broken resolver is our problem, not the operator's: the row is counted as unknown.
				$status = DnsLookupStatus::Unknown;
			}
		}

		$answers[ $domain ] = $status;

		return $status;
	}
}
