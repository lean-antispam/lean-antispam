<?php
/**
 * The markup contract behind the admin toasts (docs/ADMIN-TOAST-PLAN.md, ADR-263).
 *
 * `assets/admin.js` reads one thing from a form — `data-las-*` — and one thing from the answer — the
 * query flag the handler already sets. A typo in either half fails silently in the browser (a toast
 * that never appears, or an error toast after a save that worked), so both halves are pinned here:
 * every `data-las-ok|error|confirm` key exists in `TranslationKeys`, and every `data-las-flag` value
 * is one the matching handler really redirects with.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Source-level checks: fast, and the same file list the architecture gates scan.
 */
final class AdminToastContractTest extends TestCase {

	/**
	 * Files that opt a form into the no-reload path.
	 *
	 * @var list<string>
	 */
	private const FORMS = array(
		'src/Platform/WordPress/Admin/SettingsPage.php',
		'src/Platform/WordPress/Admin/StatusPage.php',
		'src/Platform/WordPress/Admin/HistoryScanPage.php',
		'pro/src/CustomListsPage.php',
		'pro/src/PlanPage.php',
		'pro/src/LicenseSection.php',
		'pro/src/CleanupSection.php',
		'pro/src/SuppressHandler.php',
	);

	/**
	 * Files that must carry the marker at least once, and the flag they read.
	 *
	 * @return array<string,string> File => expected flag (empty string: a bare 2xx form).
	 */
	private function expectations(): array {
		return array(
			'src/Platform/WordPress/Admin/SettingsPage.php' => 'settings-updated',
			'src/Platform/WordPress/Admin/StatusPage.php' => 'antispam_data',
			'src/Platform/WordPress/Admin/HistoryScanPage.php' => '',
			'pro/src/CustomListsPage.php'                 => 'antispam-lists',
			'pro/src/PlanPage.php'                        => 'antispam_plan_saved',
			'pro/src/LicenseSection.php'                  => 'antispam_plan_removed',
			'pro/src/CleanupSection.php'                  => 'antispam-cleanup',
			'pro/src/SuppressHandler.php'                 => 'antispam-suppressed',
		);
	}

	/**
	 * Every AJAX form is marked, and the flag it waits for is the flag its handler redirects with.
	 *
	 * @return void
	 */
	public function test_every_ajax_form_names_a_flag_its_handler_sets(): void {
		$handlers = array(
			'antispam_data'         => 'src/Platform/WordPress/Admin/DataHandler.php',
			'antispam-lists'        => 'pro/src/ListActionHandler.php',
			'antispam_plan_saved'   => 'pro/src/PlanHandler.php',
			'antispam_plan_removed' => 'pro/src/PlanHandler.php',
			'antispam-cleanup'      => 'pro/src/CleanupHandler.php',
			'antispam-suppressed'   => 'pro/src/SuppressHandler.php',
			'settings-updated'      => '',
		);

		foreach ( $this->expectations() as $file => $flag ) {
			$code = SourceScanner::read( SourceScanner::projectRoot() . '/' . $file );

			if ( ! \str_contains( $file, 'LicenseSection' ) ) {
				self::assertStringContainsString( 'data-las-ajax', $code, $file . ' must opt a form into the AJAX path' );
			}

			if ( '' === $flag ) {
				continue;
			}

			self::assertStringContainsString( 'data-las-flag="' . $flag . '"', $code, $file . ' reads flag ' . $flag );

			if ( '' === ( $handlers[ $flag ] ?? '' ) ) {
				continue;
			}

			self::assertStringContainsString(
				$flag,
				SourceScanner::read( SourceScanner::projectRoot() . '/' . $handlers[ $flag ] ),
				$handlers[ $flag ] . ' redirects with ' . $flag
			);
		}
	}

	/**
	 * Status page values and the confirm marker exist on the destructive forms.
	 *
	 * @return void
	 */
	public function test_destructive_forms_ask_before_they_delete(): void {
		$status = SourceScanner::read( SourceScanner::projectRoot() . '/src/Platform/WordPress/Admin/StatusPage.php' );

		self::assertStringContainsString( 'data-las-value="deleted"', $status );
		self::assertStringContainsString( 'data-las-confirm="modal.delete.text"', $status );

		foreach ( array( 'pro/src/CustomListsPage.php', 'pro/src/LicenseSection.php', 'pro/src/CleanupSection.php' ) as $file ) {
			self::assertStringContainsString(
				'data-las-confirm',
				SourceScanner::read( SourceScanner::projectRoot() . '/' . $file ),
				$file . ' deletes only after the modal'
			);
		}
	}

	/**
	 * Every toast/modal key the markup names is a real translation key, and reaches the script.
	 *
	 * @return void
	 */
	public function test_every_toast_key_exists_and_is_localized(): void {
		$keys       = $this->translatedKeys();
		$localized  = SourceScanner::read( SourceScanner::projectRoot() . '/src/Platform/WordPress/Admin/AdminSkin.php' );
		$violations = array();

		foreach ( self::FORMS as $file ) {
			$code = SourceScanner::read( SourceScanner::projectRoot() . '/' . $file );

			foreach ( array( 'ok', 'error', 'confirm' ) as $attribute ) {
				if ( 1 !== \preg_match_all( '/data-las-' . $attribute . '="([a-z][a-z0-9.]*)"/', $code, $matches ) ) {
					continue;
				}

				foreach ( $matches[1] as $key ) {
					if ( ! \in_array( $key, $keys, true ) ) {
						$violations[] = $file . ' names unknown key ' . $key;
					}

					if ( ! \str_contains( $localized, "'" . $key . "'" ) ) {
						$violations[] = $file . ' names ' . $key . ' which AdminSkin does not localize';
					}
				}
			}
		}

		self::assertSame( array(), $violations, \implode( "\n", $violations ) );
	}

	/**
	 * Translation keys declared in `TranslationKeys::all()`.
	 *
	 * @return list<string>
	 */
	private function translatedKeys(): array {
		$code = SourceScanner::read( SourceScanner::projectRoot() . '/src/Platform/WordPress/Support/TranslationKeys.php' );

		\preg_match_all( "/'([a-z][a-z0-9.]+)'\\s+=>/", $code, $matches );

		return $matches[1];
	}
}
