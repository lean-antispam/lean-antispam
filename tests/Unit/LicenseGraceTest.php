<?php
/**
 * Docs/WP-UI-PLAN.md U3.1 — losing a plan must not lose the history: the 30-day grace window.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Support\LicenseLapse;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;
use AntiSpam\Pro\Boot;
use AntiSpam\Pro\ExportGate;
use AntiSpam\Pro\ExportHandler;
use AntiSpam\Pro\ExportSection;
use AntiSpam\Pro\LapseNotice;
use AntiSpam\Pro\RetentionCeiling;
use AntiSpam\Tests\Support\EntitledLicenseProvider;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;

/**
 * The three promises of the grace window, each tested against the real objects:
 *
 * 1. the retention ceiling stays where it was for 30 days after a plan lapses;
 * 2. the CSV export stays open while there is something the next purge would delete;
 * 3. the owner is told once, with the date and the download link.
 */
final class LicenseGraceTest extends WordPressTestCase {

	/**
	 * Frozen "now" for the whole test.
	 */
	private const NOW = '2026-12-30T00:00:00+00:00';

	/**
	 * A site that lost its plan yesterday keeps its year for 30 days, then falls back to 30 (F-16).
	 *
	 * @return void
	 */
	public function test_the_ceiling_survives_a_lapse_for_thirty_days(): void {
		$clock = new FrozenClock( self::NOW );

		$this->assertEqualsWithinGrace( $clock, 1, 365 );
		$this->assertEqualsWithinGrace( $clock, 31, RetentionPolicy::FREE_DAYS );
	}

	/**
	 * The purge reads `RetentionPolicy::days()`, so the same grace reaches the job that deletes.
	 *
	 * @return void
	 */
	public function test_the_purge_window_follows_the_grace(): void {
		$clock = new FrozenClock( self::NOW );

		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value = null ): mixed {
				return 'antispam_retention_days' === $hook ? Boot::retentionCeiling() : $value;
			}
		);

		$this->entitlement( Entitlement::of( Plan::Solo, LicenseStatus::Expired ) );
		$this->options()->set( LicenseLapse::OPTION, (string) ( ( new DateTimeImmutable( self::NOW ) )->getTimestamp() - ( 5 * \DAY_IN_SECONDS ) ) );

		self::assertSame( 365, ( new RetentionPolicy() )->days( 365 ), 'the purge must keep the year it paid for' );

		$this->options()->set( LicenseLapse::OPTION, (string) ( ( new DateTimeImmutable( self::NOW ) )->getTimestamp() - ( 31 * \DAY_IN_SECONDS ) ) );

		self::assertSame( RetentionPolicy::FREE_DAYS, ( new RetentionPolicy() )->days( 365 ), 'after the window the free ceiling is the rule' );
	}

	/**
	 * A site that never had a plan never lapses: the grace is for what was paid for, not for everyone.
	 *
	 * @return void
	 */
	public function test_a_free_site_never_enters_grace(): void {
		$this->entitlement( Entitlement::free() );

		$lapse = new LicenseLapse( new EntitledLicenseProvider( Entitlement::free() ), new FrozenClock( self::NOW ) );
		$lapse->sync();

		self::assertNull( $lapse->lapsedAt() );
		self::assertFalse( $lapse->inGrace() );
		self::assertSame( RetentionPolicy::FREE_DAYS, ( new RetentionCeiling() )->days() );
	}

	/**
	 * The lapse is written once, cleared when a plan comes back, and rewritten on a second loss.
	 *
	 * @return void
	 */
	public function test_a_lapse_is_recorded_once_and_cleared_when_the_plan_returns(): void {
		$clock = new FrozenClock( self::NOW );

		$paid = new LicenseLapse( new EntitledLicenseProvider( Entitlement::of( Plan::Solo, LicenseStatus::Active ) ), $clock );
		$paid->sync();
		self::assertNull( $paid->lapsedAt(), 'a working plan has no lapse' );

		$lost = new LicenseLapse( new EntitledLicenseProvider( Entitlement::of( Plan::Solo, LicenseStatus::Expired ) ), $clock );
		$lost->sync();

		self::assertSame(
			( new DateTimeImmutable( self::NOW ) )->getTimestamp(),
			$lost->lapsedAt(),
			'the lapse is stamped with the moment it was noticed'
		);
		self::assertTrue( $lost->inGrace() );

		// A second sync at the same moment writes nothing new: the option is already there.
		$lost->sync();
		self::assertSame( ( new DateTimeImmutable( self::NOW ) )->getTimestamp(), $lost->lapsedAt() );

		$paid->sync();
		self::assertNull( $paid->lapsedAt(), 'a plan that came back clears the record' );
		self::assertFalse( $paid->inGrace() );
	}

	/**
	 * The export stays open during the grace window while there is something to hand over (F-17).
	 *
	 * @return void
	 */
	public function test_the_export_is_available_in_the_grace_window(): void {
		$clock   = new FrozenClock( self::NOW );
		$expired = Entitlement::of( Plan::Solo, LicenseStatus::Expired );

		$this->stubRows( '3' );
		$this->options()->set( LicenseLapse::OPTION, (string) ( new DateTimeImmutable( self::NOW ) )->getTimestamp() - \DAY_IN_SECONDS );

		self::assertTrue( ExportGate::allows( $expired, $this->log( $clock ), $clock ), 'rows the next purge would delete can be downloaded' );

		// Nothing older than the free window: there is nothing to save, so the export closes again.
		$this->stubRows( '0' );
		self::assertFalse( ExportGate::allows( $expired, $this->log( $clock ), $clock ) );

		// After the window the export is the plan's again.
		$this->stubRows( '3' );
		$this->options()->set( LicenseLapse::OPTION, (string) ( ( new DateTimeImmutable( self::NOW ) )->getTimestamp() - ( 31 * \DAY_IN_SECONDS ) ) );
		self::assertFalse( ExportGate::allows( $expired, $this->log( $clock ), $clock ) );
	}

	/**
	 * The same gate drives the button: no control the handler would refuse.
	 *
	 * @return void
	 */
	public function test_the_export_button_follows_the_same_gate(): void {
		$clock = new FrozenClock( self::NOW );

		Functions\when( 'wp_nonce_url' )->alias( static fn ( string $url, string $action ): string => $url . '&_wpnonce=' . $action );
		Functions\when( 'admin_url' )->alias( static fn ( string $path ): string => 'https://example.test/wp-admin/' . $path );

		$this->stubRows( '3' );
		$this->options()->set( LicenseLapse::OPTION, (string) ( new DateTimeImmutable( self::NOW ) )->getTimestamp() );

		\ob_start();
		( new ExportSection( new \AntiSpam\Platform\WordPress\Adapter\WpTranslator(), Entitlement::of( Plan::Solo, LicenseStatus::Expired ), $this->log( $clock ) ) )->render();
		$html = \ob_get_clean();

		self::assertIsString( $html );
		self::assertStringContainsString( 'action=' . ExportHandler::ACTION, $html );
	}

	/**
	 * The banner says when the plan ended, when the purge runs, and prints once per lapse.
	 *
	 * @return void
	 */
	public function test_the_banner_is_shown_once_per_lapse(): void {
		$clock = new FrozenClock( self::NOW );

		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'dashboard' ) );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_nonce_url' )->alias( static fn ( string $url, string $action ): string => $url . '&_wpnonce=' . $action );

		$this->stubRows( '3' );
		$this->options()->set( LicenseLapse::OPTION, (string) ( new DateTimeImmutable( self::NOW ) )->getTimestamp() );

		$notice = new LapseNotice(
			new \AntiSpam\Platform\WordPress\Adapter\WpTranslator(),
			$this->log( $clock ),
			Entitlement::of( Plan::Solo, LicenseStatus::Expired ),
			$clock
		);

		$first = $this->html( $notice );

		self::assertStringContainsString( 'notice-warning', $first );
		self::assertStringContainsString( '2026-12-30', $first, 'the day the plan ended' );
		self::assertStringContainsString( '2027-01-29', $first, 'the day the older rows are deleted' );
		self::assertStringContainsString( 'Download the CSV now', $first );
		self::assertNotSame( '', (string) $this->options()->get( LapseNotice::OPTION, '' ), 'the banner was not stamped' );

		self::assertSame( '', $this->html( $notice ), 'the same lapse must not be announced twice' );
	}

	/**
	 * No lapse, no banner.
	 *
	 * @return void
	 */
	public function test_a_working_plan_gets_no_banner(): void {
		$clock = new FrozenClock( self::NOW );

		$notice = new LapseNotice(
			new \AntiSpam\Platform\WordPress\Adapter\WpTranslator(),
			$this->log( $clock ),
			Entitlement::of( Plan::Solo, LicenseStatus::Active ),
			$clock
		);

		self::assertNull( $notice->message() );
	}

	/**
	 * Asserts the ceiling a given number of days after the lapse.
	 *
	 * @param FrozenClock $clock Frozen now.
	 * @param int         $daysAgo Days since the lapse.
	 * @param int         $expected Expected ceiling.
	 * @return void
	 */
	private function assertEqualsWithinGrace( FrozenClock $clock, int $daysAgo, int $expected ): void {
		$this->entitlement( Entitlement::of( Plan::Studio, LicenseStatus::Expired ) );

		$this->options()->set(
			LicenseLapse::OPTION,
			(string) ( ( new DateTimeImmutable( self::NOW ) )->getTimestamp() - ( $daysAgo * \DAY_IN_SECONDS ) )
		);

		self::assertSame( $expected, ( new RetentionCeiling() )->days(), $daysAgo . ' day(s) after the lapse' );
	}

	/**
	 * Declares the entitlement this install has.
	 *
	 * @param Entitlement $entitlement Entitlement to answer with.
	 * @return void
	 */
	private function entitlement( Entitlement $entitlement ): void {
		\AntiSpam\Core\Support\EntitlementRegistry::declareProvider( new EntitledLicenseProvider( $entitlement ) );
	}

	/**
	 * Canned answer for the "are there rows older than X?" query.
	 *
	 * @param string $count Row count the query returns.
	 * @return void
	 */
	private function stubRows( string $count ): void {
		$wpdb          = new FakeWpdb();
		$wpdb->nextVar = $count;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * Decision log over the canned database.
	 *
	 * @param FrozenClock $clock Frozen now.
	 * @return WpDecisionLog
	 */
	private function log( FrozenClock $clock ): WpDecisionLog {
		return new WpDecisionLog( $clock, 'test-salt' );
	}

	/**
	 * Renders a notice and returns what it printed.
	 *
	 * @param LapseNotice $notice Notice under test.
	 * @return string
	 */
	private function html( LapseNotice $notice ): string {
		\ob_start();
		$notice->render();
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}
}
