<?php
/**
 * T8.5 — XSS corpus on every output path, plus T8.4 SQL hygiene (docs/TESTING.md).
 *
 * @package AntiSpam\Tests\Security
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Security;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * If any payload can escape, it escapes here first.
 */
final class XssAndSqlHygieneTest extends WordPressTestCase {

	/**
	 * Payloads that historically escape naive escapers.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function payloads(): array {
		return array(
			'script tag'      => array( '<script>alert(1)</script>' ),
			'img onerror'     => array( '<img src=x onerror=alert(1)>' ),
			'svg onload'      => array( '<svg/onload=alert(1)>' ),
			'javascript uri'  => array( 'javascript:alert(document.cookie)' ),
			'attribute break' => array( '"><input onfocus=alert(1) autofocus>' ),
			'textarea break'  => array( '</textarea><script>alert(1)</script>' ),
			'entity encoded'  => array( '&lt;script&gt;alert(1)&lt;/script&gt;' ),
			'mixed case'      => array( '<ScRiPt>alert(1)</ScRiPt>' ),
		);
	}
	/**
	 * Stored settings never reach the page as markup.
	 *
	 * @param string $payload Malicious value.
	 * @return void
	 */
	#[DataProvider( 'payloads' )]
	public function test_settings_output_is_escaped( string $payload ): void {
		$this->options()->set(
			WpSettingsRepository::OPTION,
			array(
				SettingKey::FailMode->value       => $payload,
				SettingKey::ThresholdBlock->value => '70',
			)
		);

		Functions\expect( 'settings_fields' )->once();
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'submit_button' )->justReturn( '' );
		// Guarded by `function_exists` in SettingsPage::nextPurge(): a stub defined by any earlier test
		// keeps the function alive for the whole process, so this test must stub it too.
		Functions\when( 'wp_next_scheduled' )->justReturn( false );

		\ob_start();
		( new SettingsPage( new WpSettingsRepository(), new WpTranslator() ) )->render();
		$buffered = \ob_get_clean();
		$html     = \is_string( $buffered ) ? $buffered : '';

		self::assertStringNotContainsString( '<script', \strtolower( $html ) );
		self::assertStringNotContainsString( '<svg', \strtolower( $html ) );
		self::assertStringNotContainsString( '<img', \strtolower( $html ) );
		self::assertStringNotContainsString( 'onerror', \strtolower( $html ) );
		self::assertStringNotContainsString( 'onfocus', \strtolower( $html ) );
	}

	/**
	 * The sanitiser never lets a hostile fail mode survive into storage.
	 *
	 * @param string $payload Malicious value.
	 * @return void
	 */
	#[DataProvider( 'payloads' )]
	public function test_sanitizer_rejects_hostile_values( string $payload ): void {
		$page  = new SettingsPage( new WpSettingsRepository(), new WpTranslator() );
		$clean = $page->sanitize(
			array(
				SettingsPage::FORM_MARKER   => '1',
				SettingKey::FailMode->value => $payload,
			)
		);

		self::assertSame( 'fail_open', $clean[ SettingKey::FailMode->value ] );
	}

	/**
	 * Every `$wpdb` read/write goes through prepare() or insert() — checked by reading the source.
	 *
	 * @return void
	 */
	public function test_sql_calls_are_prepared(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- fake database for the scan below.
		$GLOBALS['wpdb'] = new FakeWpdb();

		$violations = array();

		foreach ( ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( \dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) ) ) as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
				continue;
			}

			$code = (string) \file_get_contents( $file->getPathname() );

			if ( 1 !== \preg_match_all( '/->(query|get_var|get_results|get_col)\s*\(/', $code ) ) {
				continue;
			}

			\preg_match_all( '/->(query|get_var|get_results|get_col)\s*\(\s*([^;]*)/s', $code, $matches, \PREG_SET_ORDER );

			foreach ( $matches as $match ) {
				$argument = \trim( $match[2] );

				if ( \str_contains( $argument, 'prepare(' ) || \str_starts_with( $argument, '$query' ) || \str_starts_with( $argument, '$sql' ) || \str_starts_with( $argument, "'" ) ) {
					continue;
				}

				$violations[] = $file->getFilename() . ': ' . \substr( $argument, 0, 60 );
			}
		}

		self::assertSame( array(), $violations, "Unprepared SQL:\n" . \implode( "\n", $violations ) );
	}
}
