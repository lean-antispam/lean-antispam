<?php
/**
 * P7.6 — the panel answers "is it doing anything?" with the same numbers the CLI prints (ADR-102).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Platform\WordPress\Admin\StatusSection;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Tests\Support\FixedDecisionLogReader;
use AntiSpam\Tests\Support\FixedSiteFacts;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The rows are the whole logic of the screen, so they are asserted directly — no browser, no markup.
 */
final class StatusSectionTest extends WordPressTestCase {

	/**
	 * The panel reports version, schema, datasets, mode and the window.
	 *
	 * @return void
	 */
	public function test_the_panel_reports_what_the_command_reports(): void {
		$rows = $this->section()->rows();

		self::assertSame( '1.2.0', $rows['status.plugin_version'] );
		self::assertSame( '5', $rows['status.schema_version'] );
		self::assertSame( '1', $rows['status.datasets'] );
		self::assertSame( 'status.enforce', $rows['status.mode'] );
		self::assertSame( 'fail_open', $rows['status.fail_mode'] );
		self::assertSame( '30', $rows['status.retention'] );
	}

	/**
	 * Observe mode is visible without opening the log — that is the whole point of the panel.
	 *
	 * @return void
	 */
	public function test_observe_mode_is_visible(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DryRun, SettingValue::fromBool( true ) );

		self::assertSame( 'status.observe', $this->section( array(), array(), array(), $settings )->rows()['status.mode'] );
	}

	/**
	 * The two counters come from the log's own aggregates, not from a second query of ours.
	 *
	 * @return void
	 */
	public function test_the_counters_come_from_the_log(): void {
		$rows = $this->section(
			array(),
			array(
				'allow' => 40,
				'block' => 2,
			),
			array( 'provider_degraded' => 3 )
		)->rows();

		self::assertSame( '42', $rows['status.decisions_30d'] );
		self::assertSame( '3', $rows['status.fail_open_30d'], 'fail-open events are the thing an admin must see' );
	}

	/**
	 * An empty log says so instead of printing an empty string.
	 *
	 * @return void
	 */
	public function test_an_empty_log_says_so(): void {
		self::assertSame( 'status.none', $this->section()->rows()['status.last_decision'] );
	}

	/**
	 * The newest row is shown as when · action · reasons.
	 *
	 * @return void
	 */
	public function test_the_last_decision_lists_time_action_and_reasons(): void {
		$row = array(
			'created_at' => '2026-12-11 10:00:00',
			'action'     => 'block',
			'reasons'    => 'keyword_score,disposable_email',
		);

		self::assertSame(
			'2026-12-11 10:00:00 · block · keyword_score,disposable_email',
			$this->section( array( $row ) )->rows()['status.last_decision']
		);
	}

	/**
	 * A section over fixed facts, an optional log row and given aggregates.
	 *
	 * @param list<array<string,mixed>>       $rows Log rows, newest first.
	 * @param array<string,int>               $actions Action totals.
	 * @param array<string,int>               $reasons Reason totals.
	 * @param InMemorySettingsRepository|null $settings Settings, defaults to a fresh install.
	 * @return StatusSection
	 */
	private function section(
		array $rows = array(),
		array $actions = array(),
		array $reasons = array(),
		?InMemorySettingsRepository $settings = null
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
			new WpTranslator( 'lean-antispam' )
		);
	}
}
