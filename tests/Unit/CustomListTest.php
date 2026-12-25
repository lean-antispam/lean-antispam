<?php
/**
 * ADR-078 — the engine side of the site's lists: the cap, the detector and the allow short-circuit.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Detector\CustomListDetector;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Engine\AllowListPipeline;
use AntiSpam\Core\Support\NullCustomList;
use AntiSpam\Pro\ListPolicy;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\SubmissionBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The lists themselves are storage; what matters here is what the engine does with a match.
 */
final class CustomListTest extends TestCase {

	/**
	 * Skips this suite when the add-on is not in the tree (ADR-116).
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		\AntiSpam\Tests\Support\AddonPresence::skipIfMissing( $this );
	}

	/**
	 * Policy with the add-on's own rows.
	 *
	 * `EntitlementRegistry` is process-wide static state that another test class may have reset; a
	 * policy built here must not depend on which file PHPUnit discovered last (that is exactly how the
	 * cap silently became 0 in CI while passing locally).
	 *
	 * @return ListPolicy
	 */
	private function policy(): ListPolicy {
		return new ListPolicy( new PlanMatrix( PlanTable::rows() ) );
	}

	/**
	 * Solo keeps 500 patterns, Studio and Agency keep as many as they like.
	 *
	 * @return void
	 */
	public function test_the_cap_follows_the_plan(): void {
		$policy = $this->policy();

		self::assertSame( 0, $policy->limit( Entitlement::free() ), 'Free does not sell the lists' );
		self::assertSame( 0, $policy->limit( Entitlement::of( Plan::Studio, LicenseStatus::Expired ) ) );
		self::assertSame( ListPolicy::SOLO_LIMIT, $policy->limit( Entitlement::of( Plan::Solo, LicenseStatus::Active ) ) );
		self::assertNull( $policy->limit( Entitlement::of( Plan::Studio, LicenseStatus::Active ) ) );
		self::assertNull( $policy->limit( Entitlement::of( Plan::Agency, LicenseStatus::Trial ) ) );
	}

	/**
	 * The remaining capacity is what an import is allowed to add.
	 *
	 * @return void
	 */
	public function test_remaining_capacity(): void {
		$policy = $this->policy();
		$solo   = Entitlement::of( Plan::Solo, LicenseStatus::Active );

		self::assertSame( ListPolicy::SOLO_LIMIT, $policy->remaining( $solo, 0 ) );
		self::assertSame( 3, $policy->remaining( $solo, 497 ) );
		self::assertSame( 0, $policy->remaining( $solo, 900 ), 'over the cap means no room, not a negative number' );
		self::assertSame( \PHP_INT_MAX, $policy->remaining( Entitlement::of( Plan::Agency, LicenseStatus::Active ), 100000 ) );
	}

	/**
	 * A deny match blocks on its own, and only the patterns are reported.
	 *
	 * @return void
	 */
	public function test_a_deny_match_blocks_with_the_pattern_as_the_reason(): void {
		$detector = new CustomListDetector( $this->lists( array(), array( '*@spam.example' ) ) );
		$result   = $detector->inspect( $this->submission(), $this->context() );

		self::assertSame( CustomListDetector::WEIGHT, $result->weight() );
		self::assertSame( Reason::CustomList, $result->reason() );
		self::assertSame( '*@spam.example', $result->evidence()['patterns'] ?? null );
	}

	/**
	 * No match adds nothing at all, so the heuristics stay in charge.
	 *
	 * @return void
	 */
	public function test_no_match_contributes_nothing(): void {
		$detector = new CustomListDetector( new NullCustomList() );
		$result   = $detector->inspect( $this->submission(), $this->context() );

		self::assertSame( 0, $result->weight() );
	}

	/**
	 * An allow match never reaches the pipeline: no rate budget, no detectors, no decision row.
	 *
	 * @return void
	 */
	public function test_an_allow_match_short_circuits_the_pipeline(): void {
		$inner = new class() implements PipelineInterface {
			/**
			 * Calls, for the assertion below.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Records the call.
			 *
			 * @param Submission $submission Submission.
			 * @param Context    $context Context.
			 * @return Decision
			 */
			public function process( Submission $submission, Context $context ): Decision {
				unset( $submission, $context );
				++$this->calls;

				return Decision::of( Action::Block, Score::zero() );
			}

			/**
			 * No detectors.
			 *
			 * @return list<\AntiSpam\Core\Domain\DetectorKey>
			 */
			public function detectorKeys(): array {
				return array();
			}
		};

		$pipeline = new AllowListPipeline( $this->lists( array( 'vip.example' ), array() ), $inner );
		$decision = $pipeline->process( $this->submission(), $this->context() );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertSame( 0, $inner->calls, 'the inner pipeline must not run for an allowed client' );
	}

	/**
	 * Without a list (Free, or a lapsed licence) the pipeline runs exactly as before.
	 *
	 * @return void
	 */
	public function test_without_lists_the_pipeline_is_untouched(): void {
		$inner = new class() implements PipelineInterface {
			/**
			 * Calls.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Records the call.
			 *
			 * @param Submission $submission Submission.
			 * @param Context    $context Context.
			 * @return Decision
			 */
			public function process( Submission $submission, Context $context ): Decision {
				unset( $submission, $context );
				++$this->calls;

				return Decision::of( Action::Block, Score::zero() );
			}

			/**
			 * No detectors.
			 *
			 * @return list<\AntiSpam\Core\Domain\DetectorKey>
			 */
			public function detectorKeys(): array {
				return array();
			}
		};

		$decision = ( new AllowListPipeline( null, $inner ) )->process( $this->submission(), $this->context() );

		self::assertSame( Action::Block, $decision->action() );
		self::assertSame( 1, $inner->calls );
	}

	/**
	 * Lists that answer fixed patterns.
	 *
	 * @param list<string> $allow Allow patterns (any match = allowed).
	 * @param list<string> $deny Deny patterns returned as-is.
	 * @return CustomListInterface
	 */
	private function lists( array $allow, array $deny ): CustomListInterface {
		return new class( $allow, $deny ) implements CustomListInterface {
			/**
			 * Builds the double.
			 *
			 * @param list<string> $allow Allow patterns.
			 * @param list<string> $deny Deny patterns.
			 */
			public function __construct(
				private readonly array $allow,
				private readonly array $deny
			) {
			}

			/**
			 * Whether anything is allow-listed.
			 *
			 * @param Submission $submission Submission.
			 * @return bool
			 */
			public function allows( Submission $submission ): bool {
				unset( $submission );

				return array() !== $this->allow;
			}

			/**
			 * The configured deny patterns.
			 *
			 * @param Submission $submission Submission.
			 * @return list<string>
			 */
			public function denies( Submission $submission ): array {
				unset( $submission );

				return $this->deny;
			}
		};
	}

	/**
	 * A benign submission.
	 *
	 * @return Submission
	 */
	private function submission(): Submission {
		return SubmissionBuilder::comment()->build();
	}

	/**
	 * Ambient context.
	 *
	 * @return Context
	 */
	private function context(): Context {
		return new Context( 'test', true, 'en', 'req', new FrozenClock() );
	}
}
