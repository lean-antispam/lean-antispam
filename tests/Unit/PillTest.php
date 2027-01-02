<?php
/**
 * The verdict pill shared by the log, scan and status screens.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Support\Pill;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * One colour per known action; anything else stays neutral, and the label is escaped.
 */
final class PillTest extends WordPressTestCase {

	/**
	 * Every engine action gets its own modifier class.
	 *
	 * @return void
	 */
	public function test_each_known_action_gets_its_colour(): void {
		foreach ( array( 'allow', 'review', 'block', 'challenge' ) as $action ) {
			self::assertSame(
				'<span class="las-pill las-pill--' . $action . '">Label</span>',
				Pill::html( $action, 'Label' )
			);
		}
	}

	/**
	 * An action this build does not know (or an empty one) falls back to the neutral pill.
	 *
	 * @return void
	 */
	public function test_an_unknown_action_stays_neutral(): void {
		self::assertSame( '<span class="las-pill">Label</span>', Pill::html( 'weird', 'Label' ) );
		self::assertSame( '<span class="las-pill">Label</span>', Pill::html( '', 'Label' ) );
	}

	/**
	 * Both halves are escaped, not trusted.
	 *
	 * @return void
	 */
	public function test_the_label_and_action_are_escaped(): void {
		self::assertSame(
			'<span class="las-pill">&lt;b&gt;Hi&lt;/b&gt;</span>',
			Pill::html( '<b>', '<b>Hi</b>' )
		);
	}
}
