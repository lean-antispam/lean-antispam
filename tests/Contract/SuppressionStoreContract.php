<?php
/**
 * Contract every SuppressionStore implementation must satisfy (docs/TESTING.md T5, T14).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * An allow-list that forgets entries, or that leaks them between subjects, is worse than none.
 */
abstract class SuppressionStoreContract extends WordPressTestCase {

	/**
	 * Clock shared by the store and the test.
	 *
	 * @var FrozenClock|null
	 */
	private ?FrozenClock $frozenClock = null;

	/**
	 * Resets the clock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->frozenClock = new FrozenClock();
	}

	/**
	 * Builds the store under test.
	 *
	 * @param int $ttlDays Lifetime in days, 0 for permanent.
	 * @return SuppressionStoreInterface
	 */
	abstract protected function store( int $ttlDays = 0 ): SuppressionStoreInterface;

	/**
	 * Clock shared with the store.
	 *
	 * @return FrozenClock
	 */
	protected function clock(): FrozenClock {
		return $this->frozenClock ??= new FrozenClock();
	}

	/**
	 * A suppressed subject stays suppressed.
	 *
	 * @return void
	 */
	public function test_suppressed_subject_is_reported(): void {
		$store   = $this->store();
		$subject = Subject::fromEmail( EmailAddress::fromString( 'vip@example.com' ) );

		self::assertFalse( $store->isSuppressed( $subject, $this->context() ) );

		$store->suppress( $subject, $this->context(), Reason::Suppressed );

		self::assertTrue( $store->isSuppressed( $subject, $this->context() ) );
	}

	/**
	 * Sub-documents are independent: another subject is unaffected.
	 *
	 * @return void
	 */
	public function test_other_subjects_are_not_affected(): void {
		$store = $this->store();

		$store->suppress( Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) ), $this->context(), Reason::Suppressed );

		self::assertTrue( $store->isSuppressed( Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) ), $this->context() ) );
		self::assertFalse( $store->isSuppressed( Subject::fromIp( IpAddress::fromString( '203.0.113.8' ) ), $this->context() ) );
		self::assertFalse( $store->isSuppressed( Subject::fromDomain( 'example.com' ), $this->context() ) );
	}

	/**
	 * Suppressing twice is idempotent.
	 *
	 * @return void
	 */
	public function test_suppression_is_idempotent(): void {
		$store   = $this->store();
		$subject = Subject::fromDomain( 'example.com' );

		$store->suppress( $subject, $this->context(), Reason::Suppressed );
		$store->suppress( $subject, $this->context(), Reason::Suppressed );

		self::assertTrue( $store->isSuppressed( $subject, $this->context() ) );
	}

	/**
	 * A temporary suppression expires.
	 *
	 * @return void
	 */
	public function test_temporary_suppression_expires(): void {
		$store   = $this->store( 1 );
		$subject = Subject::fromDomain( 'temporary.example' );

		$store->suppress( $subject, $this->context(), Reason::Suppressed );

		self::assertTrue( $store->isSuppressed( $subject, $this->context() ) );

		$this->clock()->advance( 2 * \DAY_IN_SECONDS );

		self::assertFalse( $store->isSuppressed( $subject, $this->context() ) );
	}

	/**
	 * Context used by the contract.
	 *
	 * @return Context
	 */
	protected function context(): Context {
		return new Context( 'site-hash', false, 'uk', 'req-1', $this->clock() );
	}
}
