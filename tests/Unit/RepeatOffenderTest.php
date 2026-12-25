<?php
/**
 * ADR-094 — history as a signal: the fingerprint, the two detectors and the plan gate.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Contract\StrikeLedgerInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Support\ContentFingerprint;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Core\Support\NullStrikeLedger;
use AntiSpam\Pro\Boot;
use AntiSpam\Pro\CampaignHashDetector;
use AntiSpam\Pro\RepeatOffenderDetector;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\SubmissionBuilder;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * Three promises: a fingerprint recognises the same text and nothing else, the two detectors only ever
 * raise a verdict from history that exists, and a plan that does not sell them adds no query at all.
 */
final class RepeatOffenderTest extends WordPressTestCase {

	/**
	 * Ledger stub answering with fixed counts.
	 *
	 * @param int $strikes Stopped decisions for the subject.
	 * @param int $repeats Stopped decisions for the body.
	 * @return StrikeLedgerInterface
	 */
	private function ledger( int $strikes = 0, int $repeats = 0 ): StrikeLedgerInterface {
		return new class( $strikes, $repeats ) implements StrikeLedgerInterface {
			/**
			 * Builds the stub.
			 *
			 * @param int $strikes Strikes to answer with.
			 * @param int $repeats Repeats to answer with.
			 */
			public function __construct(
				private readonly int $strikes,
				private readonly int $repeats
			) {
			}

			/**
			 * Fixed count.
			 *
			 * @param Subject $subject Subject.
			 * @param int     $window_seconds Window.
			 * @return int
			 */
			public function strikes( Subject $subject, int $window_seconds ): int {
				unset( $subject, $window_seconds );

				return $this->strikes;
			}

			/**
			 * Fixed count.
			 *
			 * @param string $fingerprint Fingerprint.
			 * @param int    $window_seconds Window.
			 * @return int
			 */
			public function repeats( string $fingerprint, int $window_seconds ): int {
				unset( $fingerprint, $window_seconds );

				return $this->repeats;
			}
		};
	}

	/**
	 * Declares the licence provider an install with a valid key has.
	 *
	 * @param Entitlement $entitlement Entitlement to answer with.
	 * @return void
	 */
	private function entitlement( Entitlement $entitlement ): void {
		EntitlementRegistry::declareProvider(
			new class( $entitlement ) implements LicenseProviderInterface {
				/**
				 * Builds the stub.
				 *
				 * @param Entitlement $entitlement Entitlement to answer with.
				 */
				public function __construct( private readonly Entitlement $entitlement ) {
				}

				/**
				 * Fixed entitlement.
				 *
				 * @return Entitlement
				 */
				public function entitlement(): Entitlement {
					return $this->entitlement;
				}
			}
		);
	}

	/**
	 * A campaign rotates links, names and punctuation on purpose: the fingerprint must not.
	 *
	 * @return void
	 */
	public function test_the_fingerprint_ignores_rotation(): void {
		$first  = ContentFingerprint::of( 'Buy CHEAP watches at https://a.example/x — contact me@a.example' );
		$second = ContentFingerprint::of( 'buy cheap WATCHES at http://b.example/y, contact you@b.example' );

		self::assertNotSame( '', $first );
		self::assertSame( $first, $second );
		self::assertTrue( ContentFingerprint::isValid( $first ) );
	}

	/**
	 * Different text must stay different, or the feature becomes a block-everything machine.
	 *
	 * @return void
	 */
	public function test_the_fingerprint_tells_texts_apart(): void {
		self::assertNotSame(
			ContentFingerprint::of( 'buy cheap watches' ),
			ContentFingerprint::of( 'buy cheap watches today' )
		);
	}

	/**
	 * Nothing to fingerprint means nothing to compare — not a hash of the empty string.
	 *
	 * @return void
	 */
	public function test_a_blank_body_has_no_fingerprint(): void {
		self::assertSame( '', ContentFingerprint::of( '   ' ) );
		self::assertSame( '', ContentFingerprint::of( '!!! ---' ) );
		self::assertFalse( ContentFingerprint::isValid( '' ) );
	}

	/**
	 * The build without the add-on has no history and says so.
	 *
	 * @return void
	 */
	public function test_the_null_ledger_never_answers_history(): void {
		$ledger = new NullStrikeLedger();

		self::assertSame( 0, $ledger->strikes( Subject::fromHash( 'x' ), 10 ) );
		self::assertSame( 0, $ledger->repeats( 'abcdef0123456789', 10 ) );
	}

	/**
	 * Two strikes are history; the third attempt gets weight, the fifth gets the verdict.
	 *
	 * @return void
	 */
	public function test_the_ladder_escalates_once_there_is_history(): void {
		$submission = SubmissionBuilder::comment()->build();
		$context    = new Context( 'site', false, 'en_US', 'req', new FrozenClock() );

		$first = ( new RepeatOffenderDetector( $this->ledger( 1 ) ) )->inspect( $submission, $context );

		self::assertFalse( $first->isSignal(), 'one strike is not a pattern' );

		$escalated = ( new RepeatOffenderDetector( $this->ledger( RepeatOffenderDetector::STRIKES_REVIEW ) ) )->inspect( $submission, $context );

		self::assertTrue( $escalated->isSignal() );
		self::assertSame( Reason::RepeatOffender, $escalated->reason() );
		self::assertLessThan( RepeatOffenderDetector::WEIGHT_BLOCK, $escalated->weight(), 'the third strike is a hold, not a block' );

		$blocked = ( new RepeatOffenderDetector( $this->ledger( RepeatOffenderDetector::STRIKES_BLOCK ) ) )->inspect( $submission, $context );

		self::assertSame( RepeatOffenderDetector::WEIGHT_BLOCK, $blocked->weight() );
	}

	/**
	 * A submission with no email and no address cannot have a history, so it is never escalated.
	 *
	 * @return void
	 */
	public function test_a_subject_less_submission_is_left_alone(): void {
		$submission = SubmissionBuilder::comment()->withoutIp()->withoutEmail()->build();

		self::assertFalse( ( new RepeatOffenderDetector( $this->ledger( 9 ) ) )->inspect( $submission, new Context( 'site', false, 'en_US', 'req', new FrozenClock() ) )->isSignal() );
	}

	/**
	 * The same body, stopped before, is blocked outright — that is the whole feature.
	 *
	 * @return void
	 */
	public function test_a_known_campaign_text_is_blocked(): void {
		$submission = SubmissionBuilder::comment( 'Buy cheap watches at https://a.example' )->build();
		$context    = new Context( 'site', false, 'en_US', 'req', new FrozenClock() );

		self::assertFalse( ( new CampaignHashDetector( $this->ledger( 0, 0 ) ) )->inspect( $submission, $context )->isSignal() );

		$detection = ( new CampaignHashDetector( $this->ledger( 0, 1 ) ) )->inspect( $submission, $context );

		self::assertSame( Reason::CampaignHash, $detection->reason() );
		self::assertSame( CampaignHashDetector::WEIGHT, $detection->weight() );
	}

	/**
	 * A registration has no body, so asking a fingerprint question about it is meaningless.
	 *
	 * @return void
	 */
	public function test_the_campaign_detector_declines_bodiless_kinds(): void {
		$detector = new CampaignHashDetector( $this->ledger( 0, 5 ) );

		self::assertFalse( $detector->supports( \AntiSpam\Core\Domain\SubmissionKind::Registration ) );
		self::assertTrue( $detector->supports( \AntiSpam\Core\Domain\SubmissionKind::Comment ) );
	}

	/**
	 * Sold on Studio, so a paying site gets both detectors — and the report names them.
	 *
	 * @return void
	 */
	public function test_studio_gets_both_detectors(): void {
		$this->entitlement( Entitlement::of( Plan::Studio, LicenseStatus::Active ) );

		$keys = \array_map(
			static fn ( $detector ): string => $detector->key()->value(),
			Boot::detectors( array() )
		);

		self::assertContains( 'repeat_offender', $keys );
		self::assertContains( 'campaign_hash', $keys );
	}

	/**
	 * Not sold on Solo, and a lapsed licence sells nothing: no detector, hence no query per submission.
	 *
	 * @return void
	 */
	public function test_plans_without_the_features_get_no_detectors(): void {
		foreach ( array( Entitlement::of( Plan::Solo, LicenseStatus::Active ), Entitlement::of( Plan::Studio, LicenseStatus::Expired ) ) as $entitlement ) {
			$this->entitlement( $entitlement );

			$keys = \array_map(
				static fn ( $detector ): string => $detector->key()->value(),
				Boot::detectors( array() )
			);

			self::assertNotContains( 'repeat_offender', $keys );
			self::assertNotContains( 'campaign_hash', $keys );
		}
	}

	/**
	 * The ledger fails open: without a database object it answers zero instead of throwing.
	 *
	 * @return void
	 */
	public function test_the_ledger_answers_zero_without_a_database(): void {
		$ledger = new \AntiSpam\Pro\StrikeLedger( new FrozenClock(), 'salt' );

		self::assertSame( 0, $ledger->strikes( Subject::fromHash( 'abc' ), 60 ) );
		self::assertSame( 0, $ledger->repeats( 'not-a-fingerprint', 60 ) );
	}

	/**
	 * A malformed fingerprint must never be queried: an empty one would match every legacy row.
	 *
	 * @return void
	 */
	public function test_an_empty_fingerprint_is_not_queried(): void {
		$spy = new class() {
			/**
			 * Every query this fake was asked to prepare.
			 *
			 * @var list<string>
			 */
			public array $prepared = array();

			/**
			 * Prepares a query and remembers it.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 * @return string
			 */
			public function prepare( $query, ...$args ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,Generic.CodeAnalysis.UnusedFunctionParameter
				$this->prepared[] = $query;

				return $query;
			}

			/**
			 * No rows.
			 *
			 * @param string|null $query Query.
			 * @param int         $x Column offset.
			 * @param int         $y Row offset.
			 * @return string|null
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
				return '0';
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the ledger reads the global WordPress database object; a fake is how a unit test observes it.
		$GLOBALS['wpdb'] = $spy;

		$ledger = new \AntiSpam\Pro\StrikeLedger( new FrozenClock(), 'salt' );

		self::assertSame( 0, $ledger->repeats( '', 60 ) );
		self::assertSame( array(), $spy->prepared, 'an empty fingerprint must not reach the database' );

		unset( $GLOBALS['wpdb'] );
	}
}
