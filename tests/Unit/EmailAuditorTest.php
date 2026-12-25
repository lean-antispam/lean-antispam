<?php
/**
 * Unit tests for the email audit over existing history (P7.4, ADR-104).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\DnsAnswer;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\EmailAuditor;
use AntiSpam\Tests\Support\FixedDnsResolver;
use AntiSpam\Tests\Support\InMemoryHistorySource;
use AntiSpam\Tests\Support\MapDnsResolver;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The audit is a report: counts, a cursor and a list of dead domains. Every assertion here is about
 * numbers, because a number that drifts is how a "3 000 dead addresses" claim becomes a lie.
 */
final class EmailAuditorTest extends TestCase {

	/**
	 * Each bucket is counted once, and dead domains are grouped instead of listed per address.
	 *
	 * @return void
	 */
	public function test_it_counts_each_bucket(): void {
		$auditor = $this->auditor(
			array(
				$this->user( 1, 'olena@acme-plumbing.com' ),
				$this->user( 2, 'petro@acme-plumbing.com' ),
				$this->user( 3, 'info@acme-plumbing.com' ),
				$this->user( 4, 'spam@ghost-mail.com' ),
				$this->user( 5, 'second@ghost-mail.com' ),
				$this->user( 6, 'olena@different-mail.com' ),
				$this->user( 7, null ),
			),
			new MapDnsResolver(
				array(
					'acme-plumbing.com'  => DnsAnswer::deliverable(),
					'ghost-mail.com'     => DnsAnswer::missing(),
					'different-mail.com' => DnsAnswer::unknown(),
				)
			)
		);

		$report = $auditor->audit( HistoryKind::User, null, 100 );

		self::assertSame( 6, $report->checked() );
		self::assertSame( 3, $report->deliverable() );
		self::assertSame( 2, $report->missing() );
		self::assertSame( 1, $report->unknown() );
		self::assertSame( 1, $report->withoutEmail() );
		self::assertSame( array( 'ghost-mail.com' => 2 ), $report->domains() );
		self::assertTrue( $report->isComplete() );
		self::assertNull( $report->nextAfter() );
	}

	/**
	 * One lookup per unique domain, because a base of 5 000 users shares a handful of providers.
	 *
	 * @return void
	 */
	public function test_each_domain_is_resolved_once_per_run(): void {
		$resolver = new MapDnsResolver( array(), DnsAnswer::deliverable() );
		$rows     = array();

		for ( $id = 1; $id <= 20; $id++ ) {
			$rows[] = $this->user( $id, 'user' . $id . '@acme-plumbing.com' );
		}

		$report = $this->auditor( $rows, $resolver )->audit( HistoryKind::User, null, 100 );

		self::assertSame( 20, $report->deliverable() );
		self::assertSame( array( 'acme-plumbing.com' ), $resolver->asked );
	}

	/**
	 * A run stops at the ceiling and hands back the cursor it stopped on, so the next run continues.
	 *
	 * @return void
	 */
	public function test_a_limited_run_resumes_from_its_cursor(): void {
		$rows = array();

		for ( $id = 1; $id <= 5; $id++ ) {
			$rows[] = $this->user( $id, 'user' . $id . '@acme-plumbing.com' );
		}

		$auditor = $this->auditor( $rows, new MapDnsResolver( array(), DnsAnswer::deliverable() ) );
		$first   = $auditor->audit( HistoryKind::User, null, 2 );

		self::assertSame( 2, $first->checked() );
		self::assertFalse( $first->isComplete() );
		self::assertSame( 2, $first->nextAfter() );

		$second = $auditor->audit( HistoryKind::User, $first->nextAfter(), 100 );

		self::assertSame( 3, $second->checked() );
		self::assertTrue( $second->isComplete() );
	}

	/**
	 * Reserved zones are answered locally: an audit of a staging site must not need DNS at all.
	 *
	 * @return void
	 */
	public function test_reserved_domains_are_counted_as_unknown_without_a_lookup(): void {
		$resolver = new MapDnsResolver( array(), DnsAnswer::missing() );

		$report = $this->auditor(
			array(
				$this->user( 1, 'a@example.test' ),
				$this->user( 2, 'b@shop.local' ),
			),
			$resolver
		)->audit( HistoryKind::User, null, 100 );

		self::assertSame( 2, $report->unknown() );
		self::assertSame( 0, $report->missing() );
		self::assertSame( array(), $resolver->asked );
	}

	/**
	 * A resolver that throws is a degraded audit, not a failed one.
	 *
	 * @return void
	 */
	public function test_a_broken_resolver_degrades_to_unknown(): void {
		$report = $this->auditor(
			array( $this->user( 1, 'olena@acme-plumbing.com' ) ),
			new FixedDnsResolver( null, true )
		)->audit( HistoryKind::User, null, 100 );

		self::assertSame( 1, $report->unknown() );
		self::assertSame( 0, $report->missing() );
	}

	/**
	 * An empty history is a valid, complete, zero report.
	 *
	 * @return void
	 */
	public function test_an_empty_history_reports_zero(): void {
		$report = $this->auditor( array(), new FixedDnsResolver( DnsAnswer::deliverable() ) )
			->audit( HistoryKind::User, null, 100 );

		self::assertSame( 0, $report->checked() );
		self::assertTrue( $report->isComplete() );
		self::assertSame( array(), $report->domains() );
	}

	/**
	 * The ceiling and the batch size are arguments, and both are validated.
	 *
	 * @return void
	 */
	public function test_it_validates_its_own_limits(): void {
		$this->expectException( InvalidArgumentException::class );

		new EmailAuditor( new InMemoryHistorySource( array() ), new FixedDnsResolver( DnsAnswer::unknown() ), 0 );
	}

	/**
	 * A ceiling below one row is refused rather than silently ignored.
	 *
	 * @return void
	 */
	public function test_it_refuses_a_non_positive_ceiling(): void {
		$auditor = $this->auditor( array(), new FixedDnsResolver( DnsAnswer::unknown() ) );

		$this->expectException( InvalidArgumentException::class );

		$auditor->audit( HistoryKind::User, null, 0 );
	}

	/**
	 * Builds an auditor over a user history.
	 *
	 * @param list<Submission>                             $rows Rows.
	 * @param \AntiSpam\Core\Contract\DnsResolverInterface $resolver Resolver.
	 * @param int                                          $batch Batch size.
	 * @return EmailAuditor
	 */
	private function auditor( array $rows, \AntiSpam\Core\Contract\DnsResolverInterface $resolver, int $batch = EmailAuditor::BATCH ): EmailAuditor {
		return new EmailAuditor(
			new InMemoryHistorySource( array( HistoryKind::User->value => $rows ) ),
			$resolver,
			$batch
		);
	}

	/**
	 * One existing user row.
	 *
	 * @param int         $id Row id.
	 * @param string|null $email Address, or null for a row without one.
	 * @return Submission
	 */
	private function user( int $id, ?string $email ): Submission {
		return new Submission(
			SubmissionId::fromString( (string) $id ),
			SubmissionKind::Registration,
			null,
			null === $email ? null : EmailAddress::fromString( $email ),
			UserAgent::fromString( null ),
			Content::fromString( 'existing user ' . $id ),
			array( 'history' => HistoryKind::User->value ),
			new DateTimeImmutable( '2025-01-01 00:00:00' )
		);
	}
}
