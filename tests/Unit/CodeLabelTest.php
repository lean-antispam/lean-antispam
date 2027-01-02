<?php
/**
 * Every stored code the log shows — reason, action, entry point — has a human label in the catalogue,
 * so a new `Reason`, `Action` or kind cannot ship as a raw slug.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Support\CodeLabel;
use AntiSpam\Platform\WordPress\Support\TranslationKeys;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The log stores codes and the screen prints words; this is the check that the two stay in step.
 */
final class CodeLabelTest extends WordPressTestCase {

	/**
	 * A label that differs from the slug is what a site owner reads.
	 *
	 * @return void
	 */
	public function test_every_reason_has_a_label_of_its_own(): void {
		$keys = TranslationKeys::all();

		foreach ( Reason::cases() as $reason ) {
			$key = CodeLabel::reasonKey( $reason->value );

			self::assertArrayHasKey( $key, $keys, 'reason ' . $reason->value . ' has no label in TranslationKeys' );
			self::assertNotSame( $reason->value, CodeLabel::reason( $reason->value, new WpTranslator() ) );
		}
	}

	/**
	 * Entry points are shown as words, never as `contact_form`.
	 *
	 * @return void
	 */
	public function test_every_kind_has_a_label_of_its_own(): void {
		$keys  = TranslationKeys::all();
		$kinds = \array_merge( SubmissionKind::cases(), HistoryKind::cases() );

		foreach ( $kinds as $kind ) {
			$key = CodeLabel::kindKey( $kind->value );

			self::assertArrayHasKey( $key, $keys, 'kind ' . $kind->value . ' has no label in TranslationKeys' );
			self::assertNotSame( $kind->value, CodeLabel::kind( $kind->value, new WpTranslator() ) );
		}
	}

	/**
	 * The action wording is the Status screen's own (`status.action.*`), not a second translation.
	 *
	 * @return void
	 */
	public function test_every_action_uses_the_status_screen_label(): void {
		$translator = new WpTranslator();

		foreach ( Action::cases() as $action ) {
			self::assertNotSame( $action->value, CodeLabel::action( $action->value, $translator ) );
		}
	}

	/**
	 * Stored rows can carry a code this version does not know, and the cell keeps it readable.
	 *
	 * @return void
	 */
	public function test_an_unknown_code_falls_back_to_itself(): void {
		$translator = new WpTranslator();

		self::assertSame( 'keywords', CodeLabel::reason( 'keywords', $translator ) );
		self::assertSame( 'Hidden honeypot field was filled in, keywords', CodeLabel::reasons( 'honeypot,keywords', $translator ) );
		self::assertSame( '', CodeLabel::reasons( ' , ', $translator ) );
		self::assertSame( 'quarantine', CodeLabel::action( 'quarantine', $translator ) );
		self::assertSame( 'webhook', CodeLabel::kind( 'webhook', $translator ) );
	}
}
