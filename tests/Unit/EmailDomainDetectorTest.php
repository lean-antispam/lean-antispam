<?php
/**
 * Unit tests for the email domain signal (P7.4, docs/FEATURES-1.4.md).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Detector\DisposableEmailDetector;
use AntiSpam\Core\Detector\EmailDomainDetector;
use AntiSpam\Core\Domain\DnsAnswer;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use AntiSpam\Tests\Support\FixedDnsResolver;
use AntiSpam\Tests\Support\SubmissionBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Every branch: undeliverable domain (strong, never alone a block), role mailbox (weak), disposable
 * combination (medium), and the three ways a lookup can tell us nothing — which must all be silent.
 */
final class EmailDomainDetectorTest extends TestCase {

	/**
	 * A domain with no MX and no address record is the strongest signal this detector has.
	 *
	 * @return void
	 */
	public function test_missing_mail_domain_is_a_strong_signal(): void {
		$detector = new EmailDomainDetector( new FixedDnsResolver( DnsAnswer::missing() ) );

		$detection = $detector->inspect(
			SubmissionBuilder::registration()->withEmail( 'someone@ghost-mail.com' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( Reason::EmailDomainMissing, $detection->reason() );
		self::assertSame( EmailDomainDetector::WEIGHT_NO_MX, $detection->weight() );
		self::assertLessThan( 70, $detection->weight(), 'DNS alone must never block: 70 is the block threshold.' );
		self::assertSame( 'none', $detection->evidence()['mx'] );
	}

	/**
	 * The evidence identifies the domain without carrying it.
	 *
	 * @return void
	 */
	public function test_evidence_holds_no_personal_data(): void {
		$detector = new EmailDomainDetector( new FixedDnsResolver( DnsAnswer::missing() ) );

		$evidence = $detector->inspect(
			SubmissionBuilder::comment()->withEmail( 'jane.doe@ghost-mail.com' )->build(),
			SubmissionBuilder::context()
		)->evidence();

		$serialised = \implode( '|', \array_map( '\strval', $evidence ) );

		self::assertStringNotContainsString( 'jane.doe', $serialised );
		self::assertStringNotContainsString( 'nowhere-mail', $serialised );
		self::assertSame( \substr( \hash( 'sha256', 'ghost-mail.com' ), 0, 12 ), $evidence['domain_hash'] );
	}

	/**
	 * A shared mailbox on a working domain is weak, and must not escalate on its own.
	 *
	 * @return void
	 */
	public function test_role_mailbox_is_a_weak_signal(): void {
		$detector = new EmailDomainDetector( new FixedDnsResolver( DnsAnswer::deliverable() ) );

		$detection = $detector->inspect(
			SubmissionBuilder::comment()->withEmail( 'info@acme-plumbing.com' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( Reason::RoleMailbox, $detection->reason() );
		self::assertSame( EmailDomainDetector::WEIGHT_ROLE, $detection->weight() );
		self::assertSame( 'no', $detection->evidence()['disposable'] );
	}

	/**
	 * The same mailbox on a disposable domain is the "script filled a form" shape.
	 *
	 * @return void
	 */
	public function test_role_mailbox_on_a_disposable_domain_is_stronger(): void {
		$detector = new EmailDomainDetector(
			new FixedDnsResolver( DnsAnswer::deliverable() ),
			new ArrayDatasetProvider( array( DisposableEmailDetector::DATASET => array( 'domain' => array( 'mailinator.com' ) ) ) )
		);

		$detection = $detector->inspect(
			SubmissionBuilder::registration()->withEmail( 'noreply@mailinator.com' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( EmailDomainDetector::WEIGHT_ROLE_DISPOSABLE, $detection->weight() );
		self::assertSame( 'yes', $detection->evidence()['disposable'] );
	}

	/**
	 * An ordinary person at an ordinary domain produces nothing at all.
	 *
	 * @return void
	 */
	public function test_a_normal_address_is_clean(): void {
		$detector = new EmailDomainDetector( new FixedDnsResolver( DnsAnswer::deliverable() ) );

		$detection = $detector->inspect(
			SubmissionBuilder::comment()->withEmail( 'olena@acme-plumbing.com' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( 0, $detection->weight() );
		self::assertFalse( $detection->isSignal() );
	}

	/**
	 * "We did not find out" is never a reason to hold a submission (ADR-103).
	 *
	 * @return void
	 */
	public function test_an_unknown_answer_is_silent(): void {
		$detector = new EmailDomainDetector( new FixedDnsResolver( DnsAnswer::unknown() ) );

		self::assertSame(
			0,
			$detector->inspect(
				SubmissionBuilder::registration()->withEmail( 'olena@acme-plumbing.com' )->build(),
				SubmissionBuilder::context()
			)->weight()
		);
	}

	/**
	 * A resolver that throws — the chaos case — must not reach the visitor.
	 *
	 * @return void
	 */
	public function test_a_broken_resolver_fails_open(): void {
		$detector = new EmailDomainDetector( new FixedDnsResolver( null, true ) );

		$detection = $detector->inspect(
			SubmissionBuilder::registration()->withEmail( 'olena@acme-plumbing.com' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( 0, $detection->weight() );
	}

	/**
	 * Reserved names are answered locally: asking the network about `.test` is slow and pointless.
	 *
	 * @return void
	 */
	public function test_reserved_names_never_reach_the_resolver(): void {
		$resolver = new FixedDnsResolver( DnsAnswer::missing() );
		$detector = new EmailDomainDetector( $resolver );

		foreach ( array( 'a@example.test', 'b@example.invalid', 'c@example.localhost', 'd@example.local' ) as $address ) {
			$detection = $detector->inspect(
				SubmissionBuilder::registration()->withEmail( $address )->build(),
				SubmissionBuilder::context()
			);

			self::assertSame( 0, $detection->weight(), $address . ' must not be scored' );
		}

		self::assertSame( array(), $resolver->asked );
	}

	/**
	 * Submissions without an address, and entry points without a form, are out of scope.
	 *
	 * @return void
	 */
	public function test_only_submissions_with_an_address_are_inspected(): void {
		$resolver = new FixedDnsResolver( DnsAnswer::missing() );
		$detector = new EmailDomainDetector( $resolver );

		self::assertSame(
			0,
			$detector->inspect( SubmissionBuilder::registration()->withoutEmail()->build(), SubmissionBuilder::context() )->weight()
		);
		self::assertSame( array(), $resolver->asked );
		self::assertFalse( $detector->supports( SubmissionKind::Api ) );
		self::assertTrue( $detector->supports( SubmissionKind::Checkout ) );
		self::assertTrue( $detector->supports( SubmissionKind::ContactForm ) );
		self::assertTrue( $detector->supports( SubmissionKind::Comment ) );
		self::assertSame( 'email_domain', (string) $detector->key() );
	}
}
