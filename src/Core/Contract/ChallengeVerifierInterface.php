<?php
/**
 * Proof-of-work port: does this submission carry a solved challenge? (ADR-079, ADR-088)
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

/**
 * The engine decides *whether* a challenge tier may become an allow; how a solution is verified is
 * the platform's business, and the feature is the add-on's. Core asks one question and never touches
 * a superglobal, a cookie or a hash format.
 *
 * A build without an implementation passes `null` to the guards, which is why 1.2 behaved as it did:
 * the challenge tier existed and changed nothing.
 */
interface ChallengeVerifierInterface {

	/**
	 * Whether the current request carries a valid solution for the challenge that was handed out.
	 *
	 * Must never throw: a malformed or missing solution is `false`, not an error.
	 *
	 * @return bool
	 */
	public function accepts(): bool;
}
