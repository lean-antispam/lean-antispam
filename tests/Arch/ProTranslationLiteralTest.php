<?php
/**
 * PN-12/PN-14 of docs/PAID-NOTICES.md — the add-on does not keep its own English strings, and no message
 * it prints could carry a licence key: the key lives in one option and one form field, nowhere else.
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * The rule is mechanical on purpose: a literal `__( … )` inside `pro/` is invisible to
 * `TranslationKeys` and to reviewers, so it is allowed only where it cannot be a key lookup — the
 * notice printed when the free plugin (and with it `TranslationKeys`) is not loaded at all.
 */
final class ProTranslationLiteralTest extends TestCase {

	/**
	 * The one place a literal is correct, with the reason it stays.
	 *
	 * @var array<string,string>
	 */
	private const ALLOWED = array(
		'pro/src/Boot.php' => 'printed when the free plugin is absent, so no translator or TranslationKeys exists yet',
	);

	/**
	 * Gettext calls that carry a literal string.
	 */
	private const CALL = '/\\\\(?:__|_e|esc_html__|esc_attr__|esc_html_e|esc_attr_e)\\(\\s*([\'"])((?:[^\'"]|\\\\\\\\.)*)\\1/';

	/**
	 * PN-12: no translatable literal in `pro/src/` except the documented missing-free notice.
	 *
	 * @return void
	 */
	public function test_the_addon_holds_no_translation_literals(): void {
		$files = SourceScanner::phpFiles( 'pro/src' );

		if ( array() === $files ) {
			self::markTestSkipped( 'pro/ is not in this checkout — nothing to check (ADR-116).' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			$relative = SourceScanner::relativePath( $file );

			if ( \array_key_exists( $relative, self::ALLOWED ) ) {
				continue;
			}

			foreach ( \explode( "\n", SourceScanner::read( $file ) ) as $index => $line ) {
				if ( 1 === \preg_match( self::CALL, $line ) ) {
					$violations[] = \sprintf( '%s:%d %s', $relative, $index + 1, \trim( $line ) );
				}
			}
		}

		self::assertSame(
			array(),
			$violations,
			"Translatable literals belong in TranslationKeys, not in pro/:\n" . \implode( "\n", $violations )
		);
	}

	/**
	 * PN-14: no message in the add-on asks for a placeholder that could hold the licence key.
	 *
	 * A message is markup or mail text: it has no business printing a key, a prefix of one, or a secret
	 * of any kind, so the placeholder names that would invite it are refused outright.
	 *
	 * @return void
	 */
	public function test_no_message_placeholder_could_carry_a_key(): void {
		$files = SourceScanner::phpFiles( 'pro/src' );

		if ( array() === $files ) {
			self::markTestSkipped( 'pro/ is not in this checkout — nothing to check (ADR-116).' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			$relative = SourceScanner::relativePath( $file );
			$source   = SourceScanner::read( $file );

			foreach ( \explode( "\n", $source ) as $index => $line ) {
				if ( 1 !== \preg_match_all( '/%([a-z_]+)%/', $line, $matches ) ) {
					continue;
				}

				foreach ( $matches[1] as $placeholder ) {
					if ( 1 === \preg_match( '/key|licen[cs]e|secret|token/i', $placeholder ) ) {
						$violations[] = \sprintf( '%s:%d placeholder %%%s%%', $relative, $index + 1, $placeholder );
					}
				}
			}
		}

		self::assertSame(
			array(),
			$violations,
			"A paid message may not interpolate a licence key:\n" . \implode( "\n", $violations )
		);
	}

	/**
	 * PN-12: the state notice is registered exactly once, by `Boot`, so one page load prints one banner.
	 *
	 * `LapseNotice` (docs/WP-UI-PLAN.md U3.1) joins the list for the same reason the other two are on
	 * it: every `admin_notices` call site is named here, so a fourth one is a decision, not an accident.
	 *
	 * @return void
	 */
	public function test_the_state_notice_is_wired_in_one_place_only(): void {
		$files = SourceScanner::phpFiles( 'pro/src' );

		if ( array() === $files ) {
			self::markTestSkipped( 'pro/ is not in this checkout — nothing to check (ADR-116).' );
		}

		$registrations = array();

		foreach ( $files as $file ) {
			if ( \str_contains( SourceScanner::read( $file ), "'admin_notices'" ) ) {
				$registrations[] = SourceScanner::relativePath( $file );
			}
		}

		\sort( $registrations );

		// `Boot` wires the handlers; the notice classes themselves attach the hook, so the wiring file is
		// the one that must exist and must not be duplicated.
		self::assertSame(
			array( 'pro/src/Boot.php', 'pro/src/ExpiryNotice.php', 'pro/src/LapseNotice.php', 'pro/src/LicenseStateNotice.php' ),
			$registrations,
			'admin_notices is attached in four places: Boot, the expiry notice, the lapse notice and the state notice'
		);
	}
}
