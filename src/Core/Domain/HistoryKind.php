<?php
/**
 * Kinds of history a platform can offer for a scan (P7.3).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * History is not a submission kind: the same comment is scored as `comment` on the way in and as
 * history on the way back. Keeping the two enums apart means a new history source (a form plugin's
 * table, a CRM export) never widens `SubmissionKind` and therefore never touches the detectors.
 */
enum HistoryKind: string {

	case Comment = 'comment';
	case User    = 'user';
	case Order   = 'order';

	/**
	 * How a row of this history is scored.
	 *
	 * `SubmissionKind` has no `order` case on purpose: an existing order is scored exactly like a
	 * checkout submission, so reusing `Checkout` keeps the corpus, the detectors and the thresholds
	 * in one place instead of adding a branch to every detector.
	 *
	 * @return SubmissionKind
	 */
	public function submissionKind(): SubmissionKind {
		return match ( $this ) {
			self::Comment => SubmissionKind::Comment,
			self::User    => SubmissionKind::Registration,
			self::Order   => SubmissionKind::Checkout,
		};
	}
}
