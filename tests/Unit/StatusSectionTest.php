<?php
/**
 * Docs/WP-UI-PLAN.md U2 — the status panel: three blocks, and none of them lies.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\StatusSection;
use AntiSpam\Platform\WordPress\Cli\EarlyStatsInterface;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;
use AntiSpam\Tests\Support\FixedDecisionLogReader;
use AntiSpam\Tests\Support\FixedSiteFacts;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The rows are the whole logic of the screen, so they are asserted directly — no browser, no markup.
 */
final class StatusSectionTest extends WordPressTestCase {

	/**
	 * Block 1 answers "is it doing anything?" in three tiles: protection, plan, last decision.
	 *
	 * @return void
	 */
	public function test_the_first_block_has_three_tiles(): void {
		$now = $this->section()->now();

		self::assertSame( array( 'status.now.protect', 'status.plan', 'status.now.last' ), \array_keys( $now ) );
		self::assertSame( 'status.now.protect.waiting', $now['status.now.protect'], 'no decision yet: waiting, not broken' );
		self::assertSame( 'status.now.none', $now['status.now.last'] );
		self::assertSame( 'Free plan', $now['status.plan'] );
	}

	/**
	 * Once a submission is decided, the first tile says so, in words.
	 *
	 * @return void
	 */
	public function test_a_decided_submission_shows_as_protection_working(): void {
		$row = array(
			'created_at' => '2026-12-11 10:00:00',
			'action'     => 'block',
			'reasons'    => 'keyword_score,disposable_email',
		);

		$now = $this->section( array( $row ) )->now();

		self::assertSame( 'status.now.protect.on', $now['status.now.protect'] );
		self::assertSame( 'Blocked · 2026-12-11 10:00:00', $now['status.now.last'], 'the action in words, the time as stored' );
	}

	/**
	 * Observe mode is visible on the first screen — that is the whole point of the panel.
	 *
	 * @return void
	 */
	public function test_observe_mode_is_visible(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DryRun, SettingValue::fromBool( true ) );

		self::assertSame(
			'status.now.protect.observe',
			$this->section( array(), array(), array(), $settings )->now()['status.now.protect']
		);
		self::assertSame( 'status.observe', $this->section( array(), array(), array(), $settings )->rows()['status.mode'] );
	}

	/**
	 * Docs/WP-UI-PLAN.md U1: the plan is on the screen on every plan, and Free never says Pro.
	 *
	 * @return void
	 */
	public function test_the_plan_row_is_always_present(): void {
		self::assertSame( 'Free plan', $this->section()->now()['status.plan'] );

		EntitlementRegistry::declareProvider(
			new class() implements LicenseProviderInterface {
				/**
				 * A paid plan, whatever the licence says.
				 *
				 * @return Entitlement
				 */
				public function entitlement(): Entitlement {
					return Entitlement::of( Plan::Solo, LicenseStatus::Active, 3, new \DateTimeImmutable( '2027-01-31' ) );
				}
			}
		);

		self::assertSame( 'Pro · Solo until 2027-01-31', $this->section()->now()['status.plan'] );
	}

	/**
	 * Docs/WP-UI-PLAN.md U2 + U5: the plan tile links to the Plan screen when the add-on registers one,
	 * and prints no link at all in the free build.
	 *
	 * @return void
	 */
	public function test_the_plan_tile_links_to_the_plan_screen_only_when_one_exists(): void {
		self::assertStringNotContainsString( 'Manage plan', $this->renderHtml(), 'no plan screen, no link' );

		Functions\when( 'apply_filters' )->alias(
			static fn ( string $hook, mixed $value ): mixed => 'antispam_plan_url' === $hook
				? 'https://example.test/wp-admin/admin.php?page=antispam-plan'
				: $value
		);

		$html = $this->renderHtml();

		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=antispam-plan"', $html );
		self::assertStringContainsString( 'Manage plan', $html );
	}

	/**
	 * Block 2 separates the two sources: the early layer and the decision log never share a row.
	 *
	 * @return void
	 */
	public function test_the_counters_come_from_the_log_and_the_early_layer_separately(): void {
		$activity = $this->section(
			array(),
			array(
				'allow'  => 40,
				'block'  => 2,
				'review' => 5,
			),
			array( 'provider_degraded' => 3 ),
			null,
			$this->early()
		)->activity();

		self::assertSame( '7', $activity['status.w30.early_bots'], 'list + flood + tuning, and nothing else' );
		self::assertSame( '2', $activity['status.w30.blocked'] );
		self::assertSame( '5', $activity['status.w30.review'] );
		self::assertSame( '3', $activity['status.w30.fallback'], 'fail-open events are the thing an admin must see' );
	}

	/**
	 * A fresh site has zero in every decision-log counter, including the fallback row — never a missing key.
	 *
	 * @return void
	 */
	public function test_a_fresh_site_reports_zero_for_every_log_counter(): void {
		$activity = $this->section()->activity();

		self::assertSame( '0', $activity['status.w30.blocked'] );
		self::assertSame( '0', $activity['status.w30.review'] );
		self::assertSame( '0', $activity['status.w30.fallback'] );
		self::assertArrayNotHasKey( 'status.w30.early_bots', $activity );
	}

	/**
	 * One decision row splits into the action code, its label and the stored timestamp.
	 *
	 * @return void
	 */
	public function test_decision_parts_split_the_row_without_inventing_one(): void {
		$section = $this->section();

		self::assertSame(
			array(
				'action' => 'block',
				'label'  => 'Blocked',
				'when'   => '2026-12-31 14:31:50',
			),
			$section->decisionParts(
				array(
					'action'     => 'block',
					'created_at' => '2026-12-31 14:31:50',
				)
			)
		);
		self::assertSame(
			array(
				'action' => '',
				'label'  => '',
				'when'   => '',
			),
			$section->decisionParts( null )
		);
		self::assertSame(
			'weird_code · 2026-12-31 14:31:50',
			$section->decisionLine(
				array(
					'action'     => 'weird_code',
					'created_at' => '2026-12-31 14:31:50',
				)
			),
			'an unknown action keeps its code instead of a raw translation key'
		);
	}

	/**
	 * Without early-layer counters the early row is absent, never a zero claiming "nothing happened".
	 *
	 * @return void
	 */
	public function test_no_early_layer_means_no_early_row(): void {
		self::assertArrayNotHasKey( 'status.w30.early_bots', $this->section()->activity() );
	}

	/**
	 * The window is the effective retention, so a paid site keeping 365 days is told 365 (F-9).
	 *
	 * @return void
	 */
	public function test_the_window_is_the_paid_retention_not_the_constant_30(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::RetentionDays, SettingValue::fromInt( 365 ) );

		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value = null ): mixed {
				return 'antispam_retention_days' === $hook ? 365 : $value;
			}
		);

		$section = $this->section( array(), array(), array(), $settings );

		self::assertSame( 365, $section->window() );
		self::assertStringContainsString( '365', $section->rows()['status.retention_line'] );
	}

	/**
	 * A site that configured a shorter window counts that window, not 30.
	 *
	 * @return void
	 */
	public function test_a_short_configured_window_is_respected(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::RetentionDays, SettingValue::fromInt( 14 ) );

		self::assertSame( 14, $this->section( array(), array(), array(), $settings )->window() );
	}

	/**
	 * The fail mode is a sentence, never the raw enum: `fail_open` on a translated screen was the bug (F-2).
	 *
	 * @return void
	 */
	public function test_the_fail_mode_is_translated_and_never_raw(): void {
		$rows = $this->section()->rows();

		self::assertSame( 'status.fail_mode.open', $rows['status.fail_mode'] );

		$html = $this->renderHtml();

		self::assertStringNotContainsString( 'fail_open', $html );
		self::assertStringContainsString( 'Let submissions through (recommended)', $html );
	}

	/**
	 * An empty value prints a dash — never "Nothing yet" in a table cell (F-4, F-6).
	 *
	 * @return void
	 */
	public function test_an_empty_value_prints_a_dash(): void {
		$html = $this->renderHtml( new FixedSiteFacts( '', 5, array() ) );

		self::assertStringContainsString( '<td>—</td>', $html );
		self::assertStringNotContainsString( 'Nothing yet', $html );
	}

	/**
	 * The panel is plain markup: no script, no inline style, details-closed for the technical block.
	 *
	 * @return void
	 */
	public function test_the_panel_needs_no_javascript(): void {
		$html = $this->renderHtml();

		self::assertStringNotContainsString( '<script', $html );
		self::assertStringNotContainsString( ' style=', $html );
		self::assertStringContainsString( '<details><summary>Technical details</summary>', $html );
		self::assertStringContainsString( 'class="las-badge', $html, 'the plan badge rides next to the heading' );
	}

	/**
	 * A section over fixed facts, an optional log row and given aggregates.
	 *
	 * @param list<array<string,mixed>>       $rows Log rows, newest first.
	 * @param array<string,int>               $actions Action totals.
	 * @param array<string,int>               $reasons Reason totals.
	 * @param InMemorySettingsRepository|null $settings Settings, defaults to a fresh install.
	 * @param EarlyStatsInterface|null        $stats Early-layer counters, null by default.
	 * @return StatusSection
	 */
	private function section(
		array $rows = array(),
		array $actions = array(),
		array $reasons = array(),
		?InMemorySettingsRepository $settings = null,
		?EarlyStatsInterface $stats = null
	): StatusSection {
		return new StatusSection(
			new FixedDecisionLogReader(
				$rows,
				array(),
				array(
					'actions' => $actions,
					'reasons' => $reasons,
					'daily'   => array(),
				)
			),
			new FixedSiteFacts(),
			$settings ?? new InMemorySettingsRepository(),
			new WpTranslator( 'lean-antispam' ),
			$stats,
			new RetentionPolicy()
		);
	}

	/**
	 * Renders the panel with the facts a test wants to see.
	 *
	 * @param FixedSiteFacts|null $facts Site facts override.
	 * @return string
	 */
	private function renderHtml( ?FixedSiteFacts $facts = null ): string {
		$section = new StatusSection(
			new FixedDecisionLogReader(),
			$facts ?? new FixedSiteFacts(),
			new InMemorySettingsRepository(),
			new WpTranslator( 'lean-antispam' )
		);

		\ob_start();
		$section->render();
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}

	/**
	 * Early-layer counters with one refused bot per source.
	 *
	 * @return EarlyStatsInterface
	 */
	private function early(): EarlyStatsInterface {
		return new class() implements EarlyStatsInterface {
			/**
			 * Records nothing: this double is read-only.
			 *
			 * @param string      $bucket Bucket.
			 * @param string|null $marker Marker.
			 * @param int         $count Count.
			 * @return void
			 */
			public function record( string $bucket, ?string $marker = null, int $count = 1 ): void {
				unset( $bucket, $marker, $count );
			}

			/**
			 * Action totals.
			 *
			 * @param int $days Days.
			 * @return array{list:int,flood:int,tuning:int,would:int,bots:array<string,int>,bytes:int,sampled:bool}
			 */
			public function summary( int $days = 30 ): array {
				unset( $days );

				return array(
					'list'    => 1,
					'flood'   => 2,
					'tuning'  => 4,
					'would'   => 9,
					'bots'    => array( 'crawler' => 3 ),
					'bytes'   => 4096,
					'sampled' => false,
				);
			}
		};
	}
}
