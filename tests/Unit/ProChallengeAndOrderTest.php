<?php
/**
 * ADR-088 — proof-of-work and order scoring, seen from the add-on.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\ChallengeVerifierInterface;
use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Pro\Boot;
use AntiSpam\Pro\LicenseSection;
use AntiSpam\Pro\PowChallenge;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The add-on answers two questions the free plugin asks: is this challenge solved, and is this a plan
 * that buys order scoring. Both answers must be `null`/absent when the plan does not pay.
 */
final class ProChallengeAndOrderTest extends WordPressTestCase {

	/**
	 * Prepares the WordPress functions the screen uses.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
	}

	/**
	 * Declares the entitlement this install has.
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
	 * A plan that sells the row gets a verifier the free guards can use.
	 *
	 * @return void
	 */
	public function test_a_paid_plan_gets_a_challenge_verifier(): void {
		$this->entitlement( Entitlement::of( Plan::Studio, LicenseStatus::Active ) );

		$verifier = Boot::challengeVerifier( null );

		self::assertInstanceOf( PowChallenge::class, $verifier );
		self::assertInstanceOf( ChallengeVerifierInterface::class, $verifier );
	}

	/**
	 * A free or lapsed plan gets `null` — the challenge tier stays as decorative as it was in 1.2.
	 *
	 * @return void
	 */
	public function test_a_plan_without_the_row_gets_no_verifier(): void {
		foreach ( array( Entitlement::free(), Entitlement::of( Plan::Solo, LicenseStatus::Active ) ) as $entitlement ) {
			$this->entitlement( $entitlement );

			self::assertNull( Boot::challengeVerifier( null ) );
		}
	}

	/**
	 * An earlier filter's verifier survives when this build does not sell the feature.
	 *
	 * @return void
	 */
	public function test_a_foreign_verifier_is_not_discarded(): void {
		$this->entitlement( Entitlement::free() );

		$foreign = new class() implements ChallengeVerifierInterface {
			/**
			 * Always solved.
			 *
			 * @return bool
			 */
			public function accepts(): bool {
				return true;
			}
		};

		self::assertSame( $foreign, Boot::challengeVerifier( $foreign ) );
	}

	/**
	 * The WooCommerce hold threshold is a setting of the plan that sells order scoring.
	 *
	 * @return void
	 */
	public function test_the_order_hold_row_follows_the_plan(): void {
		$this->entitlement( Entitlement::free() );
		self::assertStringNotContainsString( 'threshold_order_hold', $this->renderSection() );

		$this->entitlement( Entitlement::of( Plan::Agency, LicenseStatus::Active ) );
		self::assertStringContainsString( 'threshold_order_hold', $this->renderSection() );
	}

	/**
	 * Renders the licence block.
	 *
	 * @return string
	 */
	private function renderSection(): string {
		// The licence card renders its own submit button next to the key field (docs/WP-UI-PLAN.md U1).
		Functions\when( 'submit_button' )->justReturn( '' );

		\ob_start();
		( new LicenseSection( new WpTranslator() ) )->render();

		return (string) \ob_get_clean();
	}
}
