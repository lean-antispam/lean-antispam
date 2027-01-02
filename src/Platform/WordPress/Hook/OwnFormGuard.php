<?php
/**
 * Public entry point for a site's own form: the documented `antispam_judge` filter.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Scores a form the plugin does not know about with the same pipeline its built-in guards use.
 *
 * A site's handler calls the filter and acts on the returned verdict:
 *
 *     $verdict = apply_filters( 'antispam_judge', array(), $_POST, 'contact_form' );
 *     if ( 'block' === $verdict['action'] ) { return; }
 *
 * The verdict is an array so the caller never has to touch a Core value object:
 * `action` (`allow`/`challenge`/`review`/`block`), `score` (0..100) and `reasons` (reason codes
 * only — the same PII-free codes the decision log stores).
 */
final class OwnFormGuard extends SubmissionGuard {

	/**
	 * Hook a site's form handler calls. Documented in README.md and readme.txt.
	 */
	public const HOOK = 'antispam_judge';

	/**
	 * Field names accepted from the caller, mapped to the names the guards use.
	 *
	 * Only text fields: anything else in the request is ignored, so a handler can pass `$_POST`
	 * as-is without leaking array values into the scorer.
	 */
	private const FIELD_MAP = array(
		'comment'             => 'comment',
		'content'             => 'comment',
		'message'             => 'comment',
		'email'               => 'email',
		'antispam_hp'         => 'antispam_hp',
		'website_url_confirm' => 'website_url_confirm',
		'antispam_ts'         => 'antispam_ts',
		'user_agent'          => 'user_agent',
	);

	/**
	 * Registers the filter.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_filter( self::HOOK, array( $this, 'judge' ), 10, 3 );
	}

	/**
	 * Scores one submission and returns a plain verdict array.
	 *
	 * Fail-open is structural: a non-array field set, an unknown kind or a pipeline exception all
	 * answer `allow`, because a broken anti-spam plugin must never break the site's own form.
	 *
	 * @param mixed $verdict A verdict another callback already produced; returned untouched.
	 * @param mixed $fields  Raw form fields (text values only are read).
	 * @param mixed $kind    SubmissionKind value; unknown values fall back to `comment`.
	 * @return array{action:string,score:int,reasons:list<string>,blocked:bool}
	 */
	public function judge( $verdict = null, $fields = array(), $kind = null ): array {
		if ( \is_array( $verdict ) && array() !== $verdict ) {
			return self::normalise( $verdict );
		}

		if ( ! \is_array( $fields ) ) {
			return self::verdict( Decision::of( Action::Allow, Score::zero() ) );
		}

		$mapped = array();

		foreach ( $fields as $key => $value ) {
			if ( ! \is_string( $key ) || ! \is_string( $value ) ) {
				continue;
			}

			$target = self::FIELD_MAP[ $key ] ?? null;

			if ( null !== $target ) {
				$mapped[ $target ] = $value;
			}
		}

		$submissionKind = \is_string( $kind ) ? ( SubmissionKind::tryFrom( $kind ) ?? SubmissionKind::Comment ) : SubmissionKind::Comment;

		try {
			return self::verdict( $this->decide( $submissionKind, $mapped ) );
		} catch ( \Throwable $error ) {
			$this->events->dispatch(
				'own_form.failed',
				array(
					'kind'  => $submissionKind->value,
					'error' => $error::class,
				)
			);

			return self::verdict( Decision::of( Action::Allow, Score::zero() ) );
		}
	}

	/**
	 * Turns a decision into the documented array shape.
	 *
	 * @param Decision $decision Core decision.
	 * @return array{action:string,score:int,reasons:list<string>,blocked:bool}
	 */
	private static function verdict( Decision $decision ): array {
		return array(
			'action'  => $decision->action()->value,
			'score'   => $decision->score()->value(),
			'reasons' => \array_values(
				\array_map(
					static fn ( Reason $reason ): string => $reason->value,
					$decision->reasons()
				)
			),
			'blocked' => $decision->isBlocking(),
		);
	}

	/**
	 * Keeps an earlier callback's verdict in the documented shape instead of trusting its types.
	 *
	 * @param array<mixed> $verdict Verdict returned by another callback.
	 * @return array{action:string,score:int,reasons:list<string>,blocked:bool}
	 */
	private static function normalise( array $verdict ): array {
		$action = $verdict['action'] ?? 'allow';
		$score  = $verdict['score'] ?? 0;
		$listed = $verdict['reasons'] ?? array();
		$reason = array();

		foreach ( \is_array( $listed ) ? $listed : array() as $value ) {
			if ( \is_string( $value ) ) {
				$reason[] = $value;
			}
		}

		return array(
			'action'  => \is_string( $action ) ? $action : 'allow',
			'score'   => \is_int( $score ) ? $score : 0,
			'reasons' => $reason,
			'blocked' => true === ( $verdict['blocked'] ?? false ),
		);
	}
}
