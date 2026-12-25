<?php
/**
 * ADR-079 — the fields, the signed seed and the window around it.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Support\ProofOfWork;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Pro\PowChallenge;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * A seed this site did not sign is worthless, and a signed one stops working after ten minutes.
 */
final class PowChallengeTest extends WordPressTestCase {

	/**
	 * Site salt used by the challenge under test.
	 *
	 * @var string
	 */
	private const SALT = 'test-salt';

	/**
	 * Stubs the sanitisers the request reader calls.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
	}

	/**
	 * Removes the posted fields.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $_POST[ PowChallenge::SEED_FIELD ], $_POST[ PowChallenge::TARGET_FIELD ], $_POST[ PowChallenge::COUNTER_FIELD ] );

		parent::tearDown();
	}

	/**
	 * The form gets three hidden fields: seed, difficulty and an empty counter.
	 *
	 * @return void
	 */
	public function test_the_form_carries_the_fields(): void {
		$html = $this->render( $this->challenge() );

		self::assertStringContainsString( 'name="' . PowChallenge::SEED_FIELD . '"', $html );
		self::assertStringContainsString( 'name="' . PowChallenge::TARGET_FIELD . '"', $html );
		self::assertStringContainsString( 'name="' . PowChallenge::COUNTER_FIELD . '"', $html );
		self::assertStringContainsString( 'hidden', $html );
	}

	/**
	 * Nothing submitted means nothing accepted — never an exception on a public form.
	 *
	 * @return void
	 */
	public function test_an_empty_submission_is_not_accepted(): void {
		self::assertFalse( $this->challenge()->accepts() );
	}

	/**
	 * A solution the browser would find is accepted.
	 *
	 * @return void
	 */
	public function test_a_solved_challenge_is_accepted(): void {
		$challenge = $this->challenge();

		$this->post( $this->solve( $this->render( $challenge ) ) );

		self::assertTrue( $challenge->accepts() );
	}

	/**
	 * A wrong counter is not a solution.
	 *
	 * @return void
	 */
	public function test_a_wrong_counter_is_refused(): void {
		$challenge = $this->challenge();

		$this->post( array( 'counter' => '1' ) );
		// The seed is genuine, so only the counter can be at fault, and one is very unlikely to solve it.
		$this->post( array_merge( $this->solve( $this->render( $challenge ) ), array( 'counter' => '0' ) ) );

		self::assertFalse( $challenge->accepts() );
	}

	/**
	 * A seed with a broken signature is refused: a bot cannot mint its own challenge.
	 *
	 * @return void
	 */
	public function test_a_forged_seed_is_refused(): void {
		$challenge = $this->challenge();
		$fields    = $this->solve( $this->render( $challenge ) );

		$this->post( array_merge( $fields, array( 'seed' => $fields['seed'] . 'x' ) ) );

		self::assertFalse( $challenge->accepts() );
	}

	/**
	 * A seed signed with another site's salt is not ours.
	 *
	 * @return void
	 */
	public function test_a_seed_from_another_site_is_refused(): void {
		$fields = $this->solve( $this->render( $this->challenge( 'other-salt' ) ) );

		$this->post( $fields );

		self::assertFalse( $this->challenge()->accepts(), 'the signature is bound to this site' );
	}

	/**
	 * Ten minutes is the window; after it, a solved puzzle is worthless.
	 *
	 * @return void
	 */
	public function test_a_seed_expires(): void {
		$clock = new FrozenClock( '2026-12-11T10:00:00+00:00' );
		$issue = $this->challenge( self::SALT, $clock );
		$check = $this->challenge( self::SALT, new FrozenClock( '2026-12-11T10:09:00+00:00' ) );

		$this->post( $this->solve( $this->render( $issue ) ) );

		self::assertTrue( $check->accepts(), 'nine minutes later the seed is still good' );

		$late = $this->challenge( self::SALT, new FrozenClock( '2026-12-11T10:30:00+00:00' ) );

		self::assertFalse( $late->accepts(), 'half an hour later it is not' );
	}

	/**
	 * The challenge under test.
	 *
	 * @param string           $salt Salt to sign with.
	 * @param FrozenClock|null $clock Clock.
	 * @return PowChallenge
	 */
	private function challenge( string $salt = self::SALT, ?FrozenClock $clock = null ): PowChallenge {
		return new PowChallenge( new WpRequestReader(), $salt, $clock ?? new FrozenClock( '2026-12-11T10:00:00+00:00' ) );
	}

	/**
	 * Renders the fields.
	 *
	 * @param PowChallenge $challenge Challenge.
	 * @return string
	 */
	private function render( PowChallenge $challenge ): string {
		\ob_start();
		$challenge->render();

		return (string) \ob_get_clean();
	}

	/**
	 * Turns rendered fields into a solved submission.
	 *
	 * @param string $html Rendered fields.
	 * @return array{seed:string,target:string,counter:string}
	 */
	private function solve( string $html ): array {
		\preg_match( '/name="' . PowChallenge::SEED_FIELD . '" value="([^"]+)"/', $html, $seed );
		\preg_match( '/name="' . PowChallenge::TARGET_FIELD . '" value="([^"]+)"/', $html, $target );

		$seedValue  = $seed[1] ?? '';
		$difficulty = (int) ( $target[1] ?? '0' );
		$counter    = ProofOfWork::solve( $seedValue, $difficulty );

		self::assertNotNull( $counter, 'the test itself must find a counter' );

		return array(
			'seed'    => $seedValue,
			'target'  => (string) $difficulty,
			'counter' => $counter,
		);
	}

	/**
	 * Puts the fields into the request.
	 *
	 * @param array<string,string> $fields Seed, target and counter (partial).
	 * @return void
	 */
	private function post( array $fields ): void {
		$_POST[ PowChallenge::SEED_FIELD ]    = $fields['seed'] ?? '';
		$_POST[ PowChallenge::TARGET_FIELD ]  = $fields['target'] ?? '';
		$_POST[ PowChallenge::COUNTER_FIELD ] = $fields['counter'] ?? '';
	}
}
