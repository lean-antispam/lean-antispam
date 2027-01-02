<?php
/**
 * Contract every LicenseProvider implementation must satisfy (docs/TESTING.md T5, ADR-009/062).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Tests\Support\LicenseKeyFactory;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The rules a billing adapter may not break: a forgery is refused, an expiry degrades to Free
 * instead of switching anything off, and "no key" is a normal state rather than an error.
 */
abstract class LicenseProviderContract extends WordPressTestCase {

	/**
	 * Verifier keypair shared by the tests of one run.
	 *
	 * @var LicenseKeyFactory|null
	 */
	private static ?LicenseKeyFactory $factory = null;

	/**
	 * Provider configured with the given key (or with none), trusting `factory()->publicKey()`.
	 *
	 * @param string|null $key Key to present, null for "no licence configured".
	 * @return LicenseProviderInterface
	 */
	abstract protected function provider( ?string $key ): LicenseProviderInterface;

	/**
	 * Keypair whose public half the provider under test trusts.
	 *
	 * @return LicenseKeyFactory
	 */
	protected function factory(): LicenseKeyFactory {
		return self::$factory ??= LicenseKeyFactory::create();
	}

	/**
	 * An unlicensed install is Free, not broken.
	 *
	 * @return void
	 */
	public function test_a_site_without_a_key_is_on_free(): void {
		$entitlement = $this->provider( null )->entitlement();

		self::assertSame( Plan::Free, $entitlement->plan() );
		self::assertSame( LicenseStatus::Missing, $entitlement->status() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * A correctly signed, unexpired key activates exactly the plan it names.
	 *
	 * @return void
	 */
	public function test_a_valid_key_activates_the_purchased_plan(): void {
		$key         = $this->factory()->key(
			array(
				'plan' => 'studio',
			)
		);
		$entitlement = $this->provider( $key )->entitlement();

		self::assertTrue( $entitlement->isEntitled() );
		self::assertSame( Plan::Studio, $entitlement->plan() );
		self::assertSame( LicenseStatus::Active, $entitlement->status() );
		self::assertSame( Plan::Studio, $entitlement->effectivePlan() );
	}

	/**
	 * The signed site budget reaches the entitlement, so the screen can show it (ADR-066).
	 *
	 * @return void
	 */
	public function test_the_site_budget_from_the_key_reaches_the_entitlement(): void {
		$key         = $this->factory()->key(
			array(
				'plan'  => 'agency',
				'sites' => 7,
			)
		);
		$entitlement = $this->provider( $key )->entitlement();

		self::assertSame( Plan::Agency, $entitlement->plan() );
		self::assertSame( 7, $entitlement->sites() );
	}

	/**
	 * Expiry keeps the plan visible and takes the features away (ADR-062).
	 *
	 * @return void
	 */
	public function test_an_expired_key_keeps_the_plan_but_gates_fall_back_to_free(): void {
		$key         = $this->factory()->key(
			array(
				'plan'    => 'agency',
				'expires' => \gmdate( 'c', \time() - ( 2 * \DAY_IN_SECONDS ) ),
			)
		);
		$entitlement = $this->provider( $key )->entitlement();

		self::assertSame( Plan::Agency, $entitlement->plan() );
		self::assertSame( LicenseStatus::Expired, $entitlement->status() );
		self::assertFalse( $entitlement->isEntitled() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * Editing one character of the payload invalidates the signature.
	 *
	 * @return void
	 */
	public function test_a_tampered_key_is_rejected(): void {
		$key = $this->factory()->key( array( 'plan' => 'solo' ) );
		// Flip one character of the payload, keeping the signature.
		$parts    = \explode( '.', $key );
		$parts[1] = ( 'A' === $parts[1][0] ? 'B' : 'A' ) . \substr( $parts[1], 1 );

		$entitlement = $this->provider( \implode( '.', $parts ) )->entitlement();

		self::assertSame( LicenseStatus::Invalid, $entitlement->status() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * A key minted with someone else's private key is a forgery, not a licence.
	 *
	 * @return void
	 */
	public function test_a_key_signed_by_a_foreign_key_is_rejected(): void {
		$foreign = LicenseKeyFactory::create();

		$entitlement = $this->provider(
			$foreign->key(
				array(
					'plan' => 'agency',
				)
			)
		)->entitlement();

		self::assertSame( LicenseStatus::Invalid, $entitlement->status() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * Free text in the key field must not raise, throw or activate anything.
	 *
	 * @param string $garbage Pasted value.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'garbage' )]
	public function test_garbage_is_rejected( string $garbage ): void {
		$entitlement = $this->provider( $garbage )->entitlement();

		self::assertSame( LicenseStatus::Invalid, $entitlement->status() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * Values a user could paste by accident.
	 *
	 * @return array<string,array{string}>
	 */
	public static function garbage(): array {
		return array(
			'plain sentence'  => array( 'my licence key' ),
			'wrong prefix'    => array( 'XX1.e30.' ),
			'too few parts'   => array( 'LA1.e30' ),
			'empty signature' => array( 'LA1.e30.' ),
		);
	}

	/**
	 * An unknown plan slug is refused instead of silently granting the highest tier.
	 *
	 * @return void
	 */
	public function test_an_unknown_plan_claim_is_rejected(): void {
		$entitlement = $this->provider(
			$this->factory()->key(
				array(
					'plan' => 'unlimited',
				)
			)
		)->entitlement();

		self::assertSame( LicenseStatus::Invalid, $entitlement->status() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * A key without an expiry cannot be checked, so it is not a licence.
	 *
	 * @return void
	 */
	public function test_a_key_without_an_expiry_claim_is_rejected(): void {
		$entitlement = $this->provider(
			$this->factory()->key(
				array(
					'expires' => 'not-a-date',
				)
			)
		)->entitlement();

		self::assertSame( LicenseStatus::Invalid, $entitlement->status() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}
}
