<?php
/**
 * ADR-086 — the paid retention ceiling and the download button, seen from the add-on.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;
use AntiSpam\Pro\Boot;
use AntiSpam\Pro\ExportHandler;
use AntiSpam\Pro\ExportSection;
use AntiSpam\Pro\RetentionCeiling;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The add-on is the answer to the free plugin's question, and the button is the visible half of it.
 */
final class ProRetentionTest extends WordPressTestCase {

	/**
	 * Decision log the export section asks nothing of while the plan sells the export.
	 *
	 * @return WpDecisionLog
	 */
	private function log(): WpDecisionLog {
		return new WpDecisionLog( new FrozenClock(), 'test-salt' );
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
	 * Plans that sell the row get a year; a trial counts, an expired or free licence does not.
	 *
	 * @return void
	 */
	public function test_the_ceiling_follows_the_plan(): void {
		$ceiling = new RetentionCeiling();

		foreach ( Plan::cases() as $plan ) {
			$this->entitlement( Entitlement::of( $plan, LicenseStatus::Active ) );

			$expected = Plan::Free === $plan ? RetentionPolicy::FREE_DAYS : RetentionCeiling::EXTENDED_DAYS;

			self::assertSame( $expected, $ceiling->days(), $plan->value );
		}

		$this->entitlement( Entitlement::of( Plan::Studio, LicenseStatus::Trial ) );
		self::assertSame( RetentionCeiling::EXTENDED_DAYS, $ceiling->days(), 'a trial sells the row too' );

		$this->entitlement( Entitlement::of( Plan::Agency, LicenseStatus::Expired ) );
		self::assertSame( RetentionPolicy::FREE_DAYS, $ceiling->days(), 'a lapsed licence keeps the free window' );
	}

	/**
	 * The filter callback is what the free plugin actually calls.
	 *
	 * @return void
	 */
	public function test_the_boot_callback_answers_for_the_filter(): void {
		$this->entitlement( Entitlement::of( Plan::Solo, LicenseStatus::Active ) );
		self::assertSame( RetentionCeiling::EXTENDED_DAYS, Boot::retentionCeiling() );

		$this->entitlement( Entitlement::free() );
		self::assertSame( RetentionPolicy::FREE_DAYS, Boot::retentionCeiling() );
	}

	/**
	 * The button appears only where the plan sells it, and it carries the action and the nonce.
	 *
	 * @return void
	 */
	public function test_the_export_button_follows_the_plan(): void {
		Functions\when( 'wp_nonce_url' )->alias( static fn ( string $url, string $action ): string => $url . '&_wpnonce=' . $action );
		Functions\when( 'admin_url' )->alias( static fn ( string $path ): string => 'https://example.test/wp-admin/' . $path );

		\ob_start();
		( new ExportSection( new WpTranslator(), Entitlement::free(), $this->log() ) )->render();
		$free = \ob_get_clean();

		self::assertSame( '', $free, 'a control that always refuses is worse than no control' );

		\ob_start();
		( new ExportSection( new WpTranslator(), Entitlement::of( Plan::Solo, LicenseStatus::Active ), $this->log() ) )->render();
		$paid = \ob_get_clean();

		self::assertIsString( $paid );
		self::assertStringContainsString( 'action=' . ExportHandler::ACTION, $paid );
		self::assertStringContainsString( ExportHandler::NONCE, $paid );
	}
}
