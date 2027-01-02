<?php
/**
 * Shared plumbing for every WordPress entry point.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Contract\ChallengeVerifierInterface;
use AntiSpam\Core\Contract\EventDispatcherInterface;
use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Support\ContentFingerprint;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;

/**
 * Controllers stay thin: validate → Core call → escape → respond. No business logic here.
 */
abstract class SubmissionGuard {

	/**
	 * Decision already made in this request, keyed by the submission.
	 *
	 * WordPress applies `pre_comment_approved` twice on the comment path — `wp_allow_comment()` and
	 * the retry after a failed insert — and each application used to repeat the suppression lookup,
	 * the rate-limit statements and the decision write (ADR-057). One entry is enough: the second
	 * application is the same submission, and the comment path handles one submission per request.
	 *
	 * @var array{key:string,decision:Decision}|null
	 */
	private ?array $memo = null;

	/**
	 * Builds a guard.
	 *
	 * @param PipelineInterface               $pipeline Scoring pipeline.
	 * @param WpRequestFactory                $requests Request mapper.
	 * @param TranslatorInterface             $translator Translations.
	 * @param EventDispatcherInterface        $events Telemetry.
	 * @param SuppressionStoreInterface|null  $suppressions Allow/deny list, when wired.
	 * @param WpDecisionLog|null              $decisions Aggregate log, when wired.
	 * @param ChallengeVerifierInterface|null $pow Proof-of-work verifier, when an add-on supplies one.
	 */
	public function __construct(
		protected readonly PipelineInterface $pipeline,
		protected readonly WpRequestFactory $requests,
		protected readonly TranslatorInterface $translator,
		protected readonly EventDispatcherInterface $events,
		protected readonly ?SuppressionStoreInterface $suppressions = null,
		protected readonly ?WpDecisionLog $decisions = null,
		protected readonly ?ChallengeVerifierInterface $pow = null
	) {
	}

	/**
	 * Attaches the WordPress hook(s) for this entry point.
	 *
	 * @return void
	 */
	abstract public function register(): void;

	/**
	 * Scores one submission and reports the decision as a PII-free event.
	 *
	 * @param SubmissionKind      $kind Entry point kind.
	 * @param array<string,mixed> $fields Raw fields.
	 * @param string              $contentField Field holding free text.
	 * @param string              $emailField Field holding the email address.
	 * @return Decision
	 */
	protected function decide( SubmissionKind $kind, array $fields, string $contentField = 'comment', string $emailField = 'email' ): Decision {
		$key = $this->memoKey( $kind, $fields, $contentField, $emailField );

		// Same submission, same request: WordPress asks twice (see $memo), and the second answer is
		// already known — no lookup, no limiter statement, no second decision row.
		if ( null !== $this->memo && $this->memo['key'] === $key ) {
			return $this->memo['decision'];
		}

		$submission = $this->requests->fromFields( $kind, $fields, $contentField, $emailField );
		$context    = $this->requests->context();
		$subject    = $this->subject( $submission );

		if ( null !== $this->suppressions && null !== $subject && $this->suppressions->isSuppressed( $subject, $context ) ) {
			return $this->remember( $key, Decision::of( Action::Allow, Score::zero() ) );
		}

		$decision = $this->pipeline->process( $submission, $context );

		// A challenge tier that changes nothing is a label, not a gate: with proof-of-work sold, a
		// solved puzzle makes the submission an allow and an unsolved one is held for review (ADR-079).
		// Without the feature (Free, or a form without the fields) this branch does not exist, which is
		// why 1.2 keeps behaving exactly as before.
		if ( null !== $this->pow && Action::Challenge === $decision->action() ) {
			$decision = Decision::of(
				$this->pow->accepts() ? Action::Allow : Action::Review,
				$decision->score()
			);
		}

		if ( null !== $this->decisions && $this->shouldRecord( $decision ) ) {
			// The fingerprint travels with the row so a repeated wave is recognisable later without the
			// text ever being stored (ADR-094); an empty body hashes to nothing and stays empty.
			$this->decisions->record( $decision, $kind->value, $subject, ContentFingerprint::of( $submission->content()->text() ) );
		}

		$this->events->dispatch(
			'decision.made',
			array(
				'kind'    => $kind->value,
				'action'  => $decision->action()->value,
				'score'   => $decision->score()->value(),
				'reasons' => \implode(
					',',
					\array_map(
						static fn ( Reason $reason ): string => $reason->value,
						$decision->reasons()
					)
				),
			)
		);

		return $this->remember( $key, $decision );
	}

	/**
	 * Key for the per-request memo: which fields, from which entry point.
	 *
	 * @param SubmissionKind      $kind         Entry point kind.
	 * @param array<string,mixed> $fields       Raw fields.
	 * @param string              $contentField Free-text field name.
	 * @param string              $emailField   Email field name.
	 * @return string
	 */
	private function memoKey( SubmissionKind $kind, array $fields, string $contentField, string $emailField ): string {
		\ksort( $fields );

		$parts = array();

		foreach ( $fields as $name => $value ) {
			$flat    = \is_scalar( $value ) || null === $value ? (string) $value : \wp_json_encode( $value );
			$parts[] = $name . '=' . ( \is_string( $flat ) ? $flat : '' );
		}

		return $kind->value . ':' . \md5( $contentField . '|' . $emailField . '|' . \implode( "\x1f", $parts ) );
	}

	/**
	 * Stores the decision for the rest of the request and hands it back.
	 *
	 * @param string   $key      Memo key.
	 * @param Decision $decision Decision.
	 * @return Decision
	 */
	private function remember( string $key, Decision $decision ): Decision {
		$this->memo = array(
			'key'      => $key,
			'decision' => $decision,
		);

		return $decision;
	}

	/**
	 * Hashed lookup subject for the submission: email first, then address.
	 *
	 * @param \AntiSpam\Core\Domain\Submission $submission Submission.
	 * @return Subject|null
	 */
	private function subject( \AntiSpam\Core\Domain\Submission $submission ): ?Subject {
		$email = $submission->email();

		if ( null !== $email ) {
			return Subject::fromEmail( $email );
		}

		$ip = $submission->ip();

		return null === $ip ? null : Subject::fromIp( $ip );
	}

	/**
	 * Whether the submission must be rejected outright.
	 *
	 * @param Decision $decision Decision.
	 * @return bool
	 */
	protected function isBlocked( Decision $decision ): bool {
		return $decision->isBlocking();
	}

	/**
	 * Whether this decision earns a row in the log.
	 *
	 * Every non-allow decision does — the log is the history the strike ledger and the admin screen
	 * read. An `allow` has nothing to report, with one exception: a degradation verdict, where the
	 * row is the only place "we let it through because the upstream was down" is visible (ADR-270).
	 *
	 * @param Decision $decision Decision.
	 * @return bool
	 */
	private function shouldRecord( Decision $decision ): bool {
		if ( Action::Allow !== $decision->action() ) {
			return true;
		}

		return \in_array( Reason::ProviderDegraded, $decision->reasons(), true );
	}

	/**
	 * Whether the submission should be held for moderation rather than published.
	 *
	 * @param Decision $decision Decision.
	 * @return bool
	 */
	protected function needsReview( Decision $decision ): bool {
		return ! $decision->isBlocking() && $decision->action()->severity() >= 2;
	}

	/**
	 * Escaped, translated message for the visitor.
	 *
	 * @param string $key Translation key.
	 * @return string
	 */
	protected function message( string $key = 'guard.blocked' ): string {
		return \esc_html( $this->translator->t( $key ) );
	}
}
