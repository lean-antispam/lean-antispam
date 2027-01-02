<?php
/**
 * ADR-075 / ADR-086 — retention is a ceiling an add-on answers, and a filter cannot talk past it.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The paid row is "how long", never "whether": a lapsed licence keeps 30 days and loses nothing else.
 *
 * Since ADR-086 the paid number lives in the add-on, so what is pinned here is the free side: the
 * question it asks, the floor it enforces, and the clamp that keeps a hostile answer from meaning
 * "keep every visitor hash forever".
 */
final class RetentionPolicyTest extends WordPressTestCase {

	/**
	 * Answers the filter with a fixed number, the way the add-on does on a paying plan.
	 *
	 * @param mixed $answer What the filter returns.
	 * @return void
	 */
	private function answer( mixed $answer ): void {
		// The callback declares no parameters on purpose: WordPress passes the tag and the default, and
		// this stub answers with the same number either way.
		Functions\when( 'apply_filters' )->alias( static fn (): mixed => $answer );
	}

	/**
	 * Without an add-on the ceiling is the window the plugin always had.
	 *
	 * @return void
	 */
	public function test_the_free_window_is_thirty_days(): void {
		$policy = new RetentionPolicy();

		self::assertSame( RetentionPolicy::FREE_DAYS, $policy->ceiling() );
		self::assertSame( 30, $policy->days( 365 ), 'a free site cannot keep a year by typing it' );
		self::assertSame( 7, $policy->days( 7 ), 'keeping less than the ceiling is always allowed' );
		self::assertSame( 1, $policy->days( 0 ), 'the window is never zero days' );
	}

	/**
	 * A paid ceiling raises the window, and the site still chooses its own number under it.
	 *
	 * @return void
	 */
	public function test_an_add_on_may_raise_the_window(): void {
		$this->answer( 365 );

		$policy = new RetentionPolicy();

		self::assertSame( 365, $policy->ceiling() );
		self::assertSame( 90, $policy->days( 90 ) );
		self::assertSame( 365, $policy->days( 9999 ), 'what is configured above the ceiling is clamped, never kept' );
	}

	/**
	 * A hostile or broken answer is clamped in both directions: never below the free window, never
	 * above ten years, and never "NaN days".
	 *
	 * @return void
	 */
	public function test_a_hostile_answer_is_clamped(): void {
		// A list, not a map: `1` and `true` are the same array key.
		$cases = array(
			array( 1000000, RetentionPolicy::MAX_DAYS ),
			array( 3650, 3650 ),
			array( 0, RetentionPolicy::FREE_DAYS ),
			array( -100, RetentionPolicy::FREE_DAYS ),
			array( 1, RetentionPolicy::FREE_DAYS ),
			array( '90', 90 ),
			array( 'forever', RetentionPolicy::FREE_DAYS ),
			array( true, RetentionPolicy::FREE_DAYS ),
			array( null, RetentionPolicy::FREE_DAYS ),
		);

		foreach ( $cases as list( $answer, $expected ) ) {
			$this->answer( $answer );

			self::assertSame( $expected, ( new RetentionPolicy() )->ceiling(), \var_export( $answer, true ) );
		}
	}

	/**
	 * The settings form clamps to the ceiling it is shown, so the same number is used twice.
	 *
	 * @return void
	 */
	public function test_the_settings_form_cannot_talk_past_the_ceiling(): void {
		$this->answer( 60 );

		$page = new SettingsPage( new WpSettingsRepository(), new WpTranslator() );

		$clean = $page->sanitize(
			array(
				SettingsPage::FORM_MARKER        => '1',
				SettingKey::RetentionDays->value => '9999',
			)
		);

		self::assertSame( '60', $clean[ SettingKey::RetentionDays->value ] );
	}
}
