<?php
/**
 * What one email audit found. Counts only — never an address (P7.4, ADR-104).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * The report is phrased as "how many", not "which ones": the operator decides what to do with a dead
 * address, and the plugin never carries a mailbox out of a site by itself. Dead *domains* are named,
 * because a domain is not personal data and is the only part that is actionable in bulk.
 */
final class EmailAuditReport {

	/**
	 * Builds a report.
	 *
	 * @param HistoryKind       $kind Which history was read.
	 * @param int               $checked Rows that carried an address.
	 * @param int               $deliverable Addresses on a domain that accepts mail.
	 * @param int               $missing Addresses on a domain that does not.
	 * @param int               $unknown Addresses we could not decide about.
	 * @param int               $withoutEmail Rows with no address at all.
	 * @param array<string,int> $domains Dead domains, count-descending, capped by the auditor.
	 * @param int|null          $nextAfter Cursor to resume from, null when the history was exhausted.
	 */
	public function __construct(
		private readonly HistoryKind $kind,
		private readonly int $checked,
		private readonly int $deliverable,
		private readonly int $missing,
		private readonly int $unknown,
		private readonly int $withoutEmail,
		private readonly array $domains,
		private readonly ?int $nextAfter
	) {
	}

	/**
	 * History that was read.
	 *
	 * @return HistoryKind
	 */
	public function kind(): HistoryKind {
		return $this->kind;
	}

	/**
	 * Rows that carried an address.
	 *
	 * @return int
	 */
	public function checked(): int {
		return $this->checked;
	}

	/**
	 * Addresses on a working domain.
	 *
	 * @return int
	 */
	public function deliverable(): int {
		return $this->deliverable;
	}

	/**
	 * Addresses on a domain that cannot receive mail.
	 *
	 * @return int
	 */
	public function missing(): int {
		return $this->missing;
	}

	/**
	 * Addresses whose domain could not be resolved either way.
	 *
	 * @return int
	 */
	public function unknown(): int {
		return $this->unknown;
	}

	/**
	 * Rows without an address.
	 *
	 * @return int
	 */
	public function withoutEmail(): int {
		return $this->withoutEmail;
	}

	/**
	 * Dead domains, most frequent first.
	 *
	 * @return array<string,int>
	 */
	public function domains(): array {
		return $this->domains;
	}

	/**
	 * Cursor for the next run, null when there is nothing left to read.
	 *
	 * @return int|null
	 */
	public function nextAfter(): ?int {
		return $this->nextAfter;
	}

	/**
	 * Whether the whole history was read.
	 *
	 * @return bool
	 */
	public function isComplete(): bool {
		return null === $this->nextAfter;
	}
}
