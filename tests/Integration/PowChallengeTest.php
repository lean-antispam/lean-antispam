<?php
/**
 * ADR-079 — the challenge on a real WordPress: real salt, real enqueue, real file on disk.
 *
 * The unit suite proves the maths and the guard branch; this proves the two things only WordPress can
 * answer: that the seed is signed with the site's own salt, and that the script the browser is asked
 * to load actually exists in the package.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Support\ProofOfWork;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Pro\PowChallenge;
use AntiSpam\Shared\SystemClock;

/**
 * Rendered fields, solved in PHP, verified by the same class that would verify a browser's answer.
 */
final class PowChallengeTest extends WordPressTestCase {

	/**
	 * Removes the posted fields.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_POST[ PowChallenge::SEED_FIELD ], $_POST[ PowChallenge::TARGET_FIELD ], $_POST[ PowChallenge::COUNTER_FIELD ] );

		parent::tear_down();
	}

	/**
	 * The script is enqueued from a path that exists in the package.
	 *
	 * @return void
	 */
	public function test_the_solver_is_enqueued_from_a_real_file(): void {
		// The solver ships with the add-on (ADR-088), so it lives under the add-on's directory, not the
		// free plugin's: `plugin_dir_url( ANTISPAM_PRO_FILE )` is what the enqueue builds the URL from.
		self::assertFileExists( ANTISPAM_PRO_DIR . '/' . PowChallenge::SCRIPT, 'the add-on must contain the solver' );

		$this->challenge()->enqueue();

		self::assertTrue( \wp_script_is( PowChallenge::HANDLE, 'enqueued' ), 'the solver was not enqueued' );
	}

	/**
	 * A seed rendered on this site is accepted once it is solved, and only then.
	 *
	 * @return void
	 */
	public function test_a_rendered_seed_is_signed_with_the_site_salt(): void {
		$challenge = $this->challenge();

		\ob_start();
		$challenge->render();
		$html = (string) \ob_get_clean();

		\preg_match( '/name="' . PowChallenge::SEED_FIELD . '" value="([^"]+)"/', $html, $seed );
		\preg_match( '/name="' . PowChallenge::TARGET_FIELD . '" value="([^"]+)"/', $html, $target );

		$seedValue  = $seed[1] ?? '';
		$difficulty = (int) ( $target[1] ?? 0 );
		$counter    = ProofOfWork::solve( $seedValue, $difficulty );

		self::assertNotSame( '', $seedValue );
		self::assertNotNull( $counter );

		$_POST[ PowChallenge::SEED_FIELD ]    = $seedValue;
		$_POST[ PowChallenge::TARGET_FIELD ]  = (string) $difficulty;
		$_POST[ PowChallenge::COUNTER_FIELD ] = $counter;

		self::assertTrue( $challenge->accepts() );
		self::assertFalse( $this->challenge( 'another-salt' )->accepts(), 'a seed from another site is not ours' );
	}

	/**
	 * Challenge over this site's salt.
	 *
	 * @param string|null $salt Salt override.
	 * @return PowChallenge
	 */
	private function challenge( ?string $salt = null ): PowChallenge {
		return new PowChallenge(
			new WpRequestReader(),
			$salt ?? \wp_salt( 'antispam' ),
			new SystemClock()
		);
	}
}
