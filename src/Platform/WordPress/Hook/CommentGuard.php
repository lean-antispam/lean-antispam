<?php
/**
 * Comment submission guard.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Contract\ChallengeVerifierInterface;
use AntiSpam\Core\Contract\EventDispatcherInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Engine\AutoApproval;
use AntiSpam\Core\Support\ContentFingerprint;
use AntiSpam\Platform\WordPress\Adapter\WpAuthorHistory;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;

/**
 * Hooks `pre_comment_approved`, the only filter that can turn a comment into spam/pending.
 */
final class CommentGuard extends SubmissionGuard {

	/**
	 * Comment meta flag written for an approval the rule made (ADR-244). The add-on's comments column
	 * reads it; nothing on the front end ever does.
	 */
	public const META = 'antispam_auto_approved';

	/**
	 * Set when this request approved a comment on the author's history, cleared by `comment_post`.
	 *
	 * @var bool
	 */
	private bool $autoApproved = false;

	/**
	 * Builds the guard.
	 *
	 * @param PipelineInterface               $pipeline Scoring pipeline.
	 * @param WpRequestFactory                $requests Request mapper.
	 * @param TranslatorInterface             $translator Translations.
	 * @param EventDispatcherInterface        $events Telemetry.
	 * @param SuppressionStoreInterface|null  $suppressions Allow/deny list, when wired.
	 * @param WpDecisionLog|null              $decisions Aggregate log, when wired.
	 * @param ChallengeVerifierInterface|null $pow Proof-of-work verifier, when an add-on supplies one.
	 * @param AutoApproval|null               $autoApproval Approval rule (ADR-244), null keeps the plain behaviour.
	 * @param WpAuthorHistory|null            $history Approved-comment history the rule counts.
	 */
	public function __construct(
		PipelineInterface $pipeline,
		WpRequestFactory $requests,
		TranslatorInterface $translator,
		EventDispatcherInterface $events,
		?SuppressionStoreInterface $suppressions = null,
		?WpDecisionLog $decisions = null,
		?ChallengeVerifierInterface $pow = null,
		private readonly ?AutoApproval $autoApproval = null,
		private readonly ?WpAuthorHistory $history = null
	) {
		parent::__construct( $pipeline, $requests, $translator, $events, $suppressions, $decisions, $pow );
	}

	/**
	 * Registers the filter and the meta writer that needs the comment id WordPress only assigns after
	 * the comment is inserted.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_filter( 'pre_comment_approved', array( $this, 'filter' ), 10, 2 );
		\add_action( 'comment_post', array( $this, 'remember' ), 10, 1 );
	}

	/**
	 * Filters a comment before it is stored.
	 *
	 * @param int|string|\WP_Error $approved Current approval state.
	 * @param array<string,mixed>  $commentData Comment data.
	 * @return int|string|\WP_Error
	 */
	public function filter( $approved, array $commentData ) {
		$fields = array(
			'comment' => \is_string( $commentData['comment_content'] ?? null ) ? $commentData['comment_content'] : '',
			'email'   => \is_string( $commentData['comment_author_email'] ?? null ) ? $commentData['comment_author_email'] : '',
		);

		foreach ( array( 'antispam_hp', 'website_url_confirm', 'antispam_ts' ) as $field ) {
			if ( isset( $commentData[ $field ] ) && \is_string( $commentData[ $field ] ) ) {
				$fields[ $field ] = $commentData[ $field ];
			}
		}

		$decision = $this->decide( SubmissionKind::Comment, $fields );

		if ( $this->isBlocked( $decision ) ) {
			return 'spam';
		}

		if ( $this->needsReview( $decision ) ) {
			return 0;
		}

		// Only a comment WordPress itself is holding for moderation is ours to approve: `'spam'` and
		// `'trash'` are decisions already taken (a duplicate, a blocked address) and stay untouched.
		if ( $this->held( $approved ) && $this->autoApprove( $decision, $fields['email'], $fields['comment'] ) ) {
			return '1';
		}

		return $approved;
	}

	/**
	 * Marks the comment the rule approved, once WordPress has given it an id.
	 *
	 * @param mixed $commentId Comment id WordPress just assigned.
	 * @return void
	 */
	public function remember( $commentId ): void {
		if ( ! $this->autoApproved ) {
			return;
		}

		$this->autoApproved = false;

		$id = \is_numeric( $commentId ) ? (int) $commentId : 0;

		if ( $id > 0 && \function_exists( 'add_comment_meta' ) ) {
			\add_comment_meta( $id, self::META, 1 );
		}
	}

	/**
	 * Whether the state WordPress passed in is "held for moderation".
	 *
	 * @param mixed $approved Approval state.
	 * @return bool
	 */
	private function held( mixed $approved ): bool {
		return 0 === $approved || '0' === $approved;
	}

	/**
	 * Applies the rule and, when it fires, writes the journal row that explains it.
	 *
	 * @param Decision $decision Decision from the pipeline.
	 * @param string   $rawEmail Author address as submitted.
	 * @param string   $content Comment body, hashed into the row.
	 * @return bool
	 */
	private function autoApprove( Decision $decision, string $rawEmail, string $content ): bool {
		if ( null === $this->autoApproval || ! $this->autoApproval->eligible( $decision ) ) {
			return false;
		}

		if ( ! EmailAddress::isValid( $rawEmail ) ) {
			return false;
		}

		$email = EmailAddress::fromString( $rawEmail );

		if ( ! $this->autoApproval->accepts( $decision, $this->history?->approved( $email ) ?? 0 ) ) {
			return false;
		}

		$this->autoApproved = true;

		if ( null !== $this->decisions ) {
			$noted = Decision::of( Action::Allow, $decision->score()->note( Reason::TrustedAuthor ) );

			$this->decisions->record(
				$noted,
				SubmissionKind::Comment->value,
				Subject::fromEmail( $email ),
				ContentFingerprint::of( $content )
			);
		}

		return true;
	}
}
