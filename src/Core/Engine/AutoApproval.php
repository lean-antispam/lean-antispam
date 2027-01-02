<?php
/**
 * "People the site already approved do not wait for moderation again" (ADR-244).
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Reason;

/**
 * The rule is narrow on purpose: every condition must hold, and one strong signal is enough to send
 * the submission back to the ordinary queue. Nothing here is configurable — a threshold a site owner
 * can raise is a threshold that approves spam after the first bad click.
 */
final class AutoApproval {

	/**
	 * Highest score still considered "nothing to look at", 0..100.
	 */
	public const MAX_SCORE = 15;

	/**
	 * Approved submissions this author must already have on this site.
	 */
	public const MIN_APPROVALS = 2;

	/**
	 * Signals that veto the rule whatever the score says: each one alone is enough proof that the
	 * submission is not a known-good author writing again.
	 *
	 * @var list<Reason>
	 */
	private const STRONG = array(
		Reason::Honeypot,
		Reason::TooFast,
		Reason::DisposableEmail,
		Reason::TorExit,
		Reason::EarlyListed,
	);

	/**
	 * Builds the rule.
	 *
	 * @param bool $dryRun Site is observing: nothing may be approved for real (ADR-098).
	 */
	public function __construct( private readonly bool $dryRun = false ) {
	}

	/**
	 * Whether the decision is even a candidate — the cheap half, answered without asking for history.
	 *
	 * @param Decision $decision Decision under test.
	 * @return bool
	 */
	public function eligible( Decision $decision ): bool {
		if ( $this->dryRun || Action::Allow !== $decision->action() || null !== $decision->would() ) {
			return false;
		}

		if ( $decision->score()->value() > self::MAX_SCORE ) {
			return false;
		}

		foreach ( $decision->reasons() as $reason ) {
			if ( \in_array( $reason, self::STRONG, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the submission may be approved without a moderator.
	 *
	 * @param Decision $decision Decision under test.
	 * @param int      $approvedBefore Approved submissions this author already has here.
	 * @return bool
	 */
	public function accepts( Decision $decision, int $approvedBefore ): bool {
		return $approvedBefore >= self::MIN_APPROVALS && $this->eligible( $decision );
	}
}
