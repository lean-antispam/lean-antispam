<?php
/**
 * DNS is the one network call in the free plugin, so its failure must be invisible (P7.4, ADR-103).
 *
 * @package AntiSpam\Tests\Chaos
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Chaos;

use AntiSpam\Core\Detector\EmailDomainDetector;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\DnsAnswer;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Tests\Support\FixedDnsResolver;
use AntiSpam\Tests\Support\SubmissionBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Timeout, broken resolver and garbage answer all mean "we did not find out", and the form keeps
 * working. A failed lookup that produced a `block` would be the worst possible trade: the site owner
 * would see their own customers rejected because a resolver was slow.
 */
final class DnsTimeoutTest extends TestCase {

	/**
	 * A resolver that throws must not change the decision.
	 *
	 * @return void
	 */
	public function test_a_throwing_resolver_leaves_the_submission_allowed(): void {
		$pipeline = Pipeline::withDetectors( array( new EmailDomainDetector( new FixedDnsResolver( null, true ) ) ) );

		$decision = $pipeline->process(
			SubmissionBuilder::registration()->withEmail( 'olena@acme-plumbing.com' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( Action::Allow, $decision->action() );
		self::assertSame( 0, $decision->score()->value() );
	}

	/**
	 * The adapter's "budget blown" answer is the operator's case, and it behaves like the chaotic one.
	 *
	 * @return void
	 */
	public function test_a_timed_out_lookup_is_silent(): void {
		$pipeline = Pipeline::withDetectors( array( new EmailDomainDetector( new FixedDnsResolver( DnsAnswer::unknown() ) ) ) );

		$decision = $pipeline->process(
			SubmissionBuilder::comment()->withEmail( 'olena@acme-plumbing.com' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( Action::Allow, $decision->action() );
	}

	/**
	 * A confirmed undeliverable domain is worth a human look, and still not a block.
	 *
	 * @return void
	 */
	public function test_an_undeliverable_domain_is_reviewed_not_blocked(): void {
		$pipeline = Pipeline::withDetectors( array( new EmailDomainDetector( new FixedDnsResolver( DnsAnswer::missing() ) ) ) );

		$decision = $pipeline->process(
			SubmissionBuilder::registration()->withEmail( 'olena@ghost-mail.com' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( Action::Review, $decision->action() );
		self::assertContains( Reason::EmailDomainMissing, $decision->score()->reasons() );
	}
}
