<?php
/**
 * The in-memory history source against the shared contract (P7.3).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Tests\Support\InMemoryHistorySource;
use DateTimeImmutable;

/**
 * Five comments: enough for a first page, a second one and a cursor in between.
 */
final class InMemoryHistorySourceContractTest extends HistorySourceContract {

	/**
	 * A fresh source with five rows.
	 *
	 * @return HistorySourceInterface
	 */
	protected function source(): HistorySourceInterface {
		$rows = array();

		for ( $id = 1; $id <= 5; $id++ ) {
			$rows[] = new Submission(
				SubmissionId::fromString( (string) $id ),
				SubmissionKind::Comment,
				null,
				null,
				UserAgent::fromString( null ),
				Content::fromString( 'comment ' . $id ),
				array( 'history' => HistoryKind::Comment->value ),
				new DateTimeImmutable( '2026-01-01 00:00:00' )
			);
		}

		return new InMemoryHistorySource( array( HistoryKind::Comment->value => $rows ) );
	}

	/**
	 * Comments.
	 *
	 * @return HistoryKind
	 */
	protected function kind(): HistoryKind {
		return HistoryKind::Comment;
	}
}
