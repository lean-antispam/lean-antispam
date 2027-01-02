<?php
/**
 * Docs/WP-UI-PLAN.md U5 + U3.3/U3.4 — the Status screen, its Data tab and the two buttons behind it.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\BackupHandler;
use AntiSpam\Platform\WordPress\Admin\DataHandler;
use AntiSpam\Platform\WordPress\Admin\StatusPage;
use AntiSpam\Platform\WordPress\Admin\StatusSection;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Support\SiteBackup;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FixedDataFacts;
use AntiSpam\Tests\Support\FixedDecisionLogReader;
use AntiSpam\Tests\Support\FixedSiteFacts;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The page is markup over the same three blocks the settings screen shows, plus the Data tab and the
 * buttons that delete or roll back — both `admin-post.php` routes with a nonce of their own.
 */
final class StatusPageTest extends WordPressTestCase {

	/**
	 * The two tabs, the three blocks, the last twenty decisions and the tips.
	 *
	 * @return void
	 */
	public function test_the_page_prints_both_tabs_and_the_last_twenty_decisions(): void {
		$log  = new FixedDecisionLogReader(
			array(
				array(
					'created_at' => '2026-12-11 10:00:00',
					'action'     => 'block',
					'reasons'    => 'keyword_score',
				),
			)
		);
		$html = $this->render( $log );

		self::assertStringContainsString( 'href="#las-card-state"', $html );
		self::assertStringContainsString( 'href="#las-card-data"', $html );
		self::assertStringContainsString( 'Last 20 decisions', $html );
		self::assertStringContainsString( 'las-pill las-pill--block', $html );
		self::assertStringContainsString( '>Blocked</span>', $html );
		self::assertStringContainsString( '2026-12-11 10:00:00', $html );
		self::assertStringContainsString( 'las-feed__time', $html );
		self::assertStringContainsString( 'all decisions', \strtolower( $html ), 'the list links to the log screen' );
		self::assertContains( array( 30, StatusPage::RECENT ), $log->recentCalls, 'the list asks for the newest twenty rows' );
	}

	/**
	 * A fresh site still shows the "Now" block, the fallback tile and the decision feed — as zeros,
	 * not dashes or hidden blocks.
	 *
	 * @return void
	 */
	public function test_an_idle_site_shows_the_now_block_and_the_fallback_tile_at_zero(): void {
		$html = $this->render( new FixedDecisionLogReader() );

		self::assertStringContainsString( 'Now', $html );
		self::assertStringContainsString( 'Last 20 decisions', $html );
		self::assertMatchesRegularExpression(
			'#<span class="las-stat__value">0</span>\s*<span class="las-stat__label">Passed to the fallback plan</span>#',
			$html,
			'a zero fallback counter is still printed with its label'
		);
		self::assertStringContainsString( 'class="las-empty"', $html, 'an empty log says so instead of an empty list' );
	}

	/**
	 * The recent-decisions feed prints each verdict as its coloured pill and the stored time beside it.
	 *
	 * @return void
	 */
	public function test_the_recent_feed_prints_pills_and_timestamps_for_each_action(): void {
		$log  = new FixedDecisionLogReader(
			array(
				array(
					'created_at' => '2026-12-31 14:31:50',
					'action'     => 'block',
					'reasons'    => '',
				),
				array(
					'created_at' => '2026-12-31 14:30:45',
					'action'     => 'review',
					'reasons'    => '',
				),
				array(
					'created_at' => '2026-12-31 14:29:00',
					'action'     => 'unknown-action',
					'reasons'    => '',
				),
			)
		);
		$html = $this->render( $log );

		self::assertStringContainsString( '<ul class="las-feed">', $html );
		self::assertStringContainsString( 'las-pill las-pill--block', $html );
		self::assertStringContainsString( 'las-pill las-pill--review', $html );
		self::assertStringContainsString( 'las-pill">unknown-action</span>', $html, 'an unknown action stays neutral and keeps its code' );
		self::assertStringContainsString( '<span class="las-feed__time">2026-12-31 14:31:50</span>', $html );
		self::assertStringContainsString( '<span class="las-feed__time">2026-12-31 14:30:45</span>', $html );
		self::assertStringContainsString( 'class="button"', $html, 'the way to the full log is a button' );
	}

	/**
	 * Observe mode with something to refuse produces the one tip that matters.
	 *
	 * @return void
	 */
	public function test_observe_mode_with_refusals_produces_a_tip(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DryRun, SettingValue::fromBool( true ) );

		$log = new FixedDecisionLogReader(
			array(),
			array(),
			array(
				'actions' => array( 'block' => 11 ),
				'reasons' => array(),
				'daily'   => array(),
			)
		);

		$html = $this->render( $log, $settings );

		self::assertStringContainsString( 'Observe mode is on: 11 submissions would have been refused', $html );
	}

	/**
	 * An empty site says there is nothing to do instead of printing an empty list.
	 *
	 * @return void
	 */
	public function test_an_idle_site_says_nothing_needs_doing(): void {
		self::assertStringContainsString( 'Nothing needs doing right now.', $this->render( new FixedDecisionLogReader() ) );
	}

	/**
	 * The "What to do if…" block always names itself and links straight to the Protection card.
	 *
	 * @return void
	 */
	public function test_the_tips_block_always_links_to_the_protection_settings(): void {
		$html = $this->render( new FixedDecisionLogReader() );

		self::assertStringContainsString( 'What to do if', $html );
		self::assertStringContainsString( 'Open the Protection settings', $html );
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/admin.php?page=antispam#las-card-defense"',
			$html,
			'the tip points at the Protection card on the settings screen'
		);
	}

	/**
	 * Observe mode with nothing refused is idle, not a warning about a zero count.
	 *
	 * @return void
	 */
	public function test_observe_mode_without_refusals_says_nothing_needs_doing(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DryRun, SettingValue::fromBool( true ) );

		$html = $this->render(
			new FixedDecisionLogReader(
				array(),
				array(),
				array(
					'actions' => array(),
					'reasons' => array(),
					'daily'   => array(),
				)
			),
			$settings
		);

		self::assertStringContainsString( 'Nothing needs doing right now.', $html );
		self::assertStringNotContainsString( 'Observe mode is on', $html );
	}

	/**
	 * The observe tip counts refused submissions only: held-for-review rows are not a reason to shout.
	 *
	 * @return void
	 */
	public function test_observe_mode_ignores_review_rows_when_deciding_to_warn(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DryRun, SettingValue::fromBool( true ) );

		$html = $this->render(
			new FixedDecisionLogReader(
				array(),
				array(),
				array(
					'actions' => array( 'review' => 5 ),
					'reasons' => array(),
					'daily'   => array(),
				)
			),
			$settings
		);

		self::assertStringContainsString( 'Nothing needs doing right now.', $html );
		self::assertStringNotContainsString( 'Observe mode is on', $html );
	}

	/**
	 * Refusals alone do not produce the observe tip while enforcement is on.
	 *
	 * @return void
	 */
	public function test_enforce_mode_never_shows_the_observe_tip(): void {
		$html = $this->render(
			new FixedDecisionLogReader(
				array(),
				array(),
				array(
					'actions' => array( 'block' => 11 ),
					'reasons' => array(),
					'daily'   => array(),
				)
			)
		);

		self::assertStringContainsString( 'Nothing needs doing right now.', $html );
		self::assertStringNotContainsString( 'Observe mode is on', $html );
	}

	/**
	 * The Data tab lists what is stored, and the delete button carries a nonce and a confirm.
	 *
	 * @return void
	 */
	public function test_the_data_tab_lists_what_is_stored_with_the_delete_button(): void {
		$facts = new FixedDataFacts(
			array(
				'rows'         => 42,
				'suppressions' => 3,
				'candidates'   => 7,
				'lists'        => 5,
				'datasets'     => array( 'keywords.json' ),
				'rollbacks'    => array( 'keywords.json' ),
				'next_purge'   => 1767225600,
			)
		);

		$html = $this->render( new FixedDecisionLogReader(), null, $facts );

		self::assertStringContainsString( 'Decision log: 42 rows, kept for 30 days; next purge 2026-01-01', $html );
		self::assertStringContainsString( '<ul class="las-facts">', $html, 'the stored-data lines are printed as the themed facts list' );
		self::assertStringContainsString( 'Suppressions: 3.', $html );
		self::assertStringContainsString( 'History scan candidates: 7.', $html );
		self::assertStringContainsString( 'Custom list patterns: 5.', $html );
		self::assertStringContainsString( 'Dataset files: 1.', $html );
		self::assertStringContainsString( 'Usage counters: off.', $html );
		self::assertStringContainsString( 'name="action" value="' . DataHandler::ACTION_DELETE . '"', $html );
		self::assertStringContainsString( 'data-confirm=', $html, 'the delete button asks before it deletes' );
		self::assertStringContainsString( DataHandler::NONCE_DELETE_FIELD, $html );
	}

	/**
	 * A dataset with a `.previous` copy gets a rollback form; without one there is no button at all.
	 *
	 * @return void
	 */
	public function test_rollback_buttons_appear_only_for_files_that_have_a_previous_copy(): void {
		$with = new FixedDataFacts(
			array(
				'rows'         => 0,
				'suppressions' => 0,
				'candidates'   => 0,
				'lists'        => null,
				'datasets'     => array( 'keywords.json', 'emails.json' ),
				'rollbacks'    => array( 'keywords.json' ),
				'next_purge'   => 0,
			)
		);

		$html = $this->render( new FixedDecisionLogReader(), null, $with );

		self::assertStringContainsString( 'value="keywords.json"', $html );
		self::assertStringNotContainsString( 'value="emails.json"', $html, 'no dead button for a file with nothing to roll back to' );
		self::assertStringContainsString( DataHandler::NONCE_ROLLBACK_FIELD, $html );

		$without = new FixedDataFacts(
			array(
				'rows'         => 0,
				'suppressions' => 0,
				'candidates'   => 0,
				'lists'        => null,
				'datasets'     => array( 'keywords.json' ),
				'rollbacks'    => array(),
				'next_purge'   => 0,
			)
		);

		self::assertStringNotContainsString( DataHandler::ACTION_ROLLBACK, $this->render( new FixedDecisionLogReader(), null, $without ) );
	}

	/**
	 * The delete route runs the same uninstall the plugin's own uninstaller runs, and redirects back.
	 *
	 * @return void
	 */
	public function test_the_delete_route_wipes_the_site_and_redirects(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();

		$deleted  = array();
		$redirect = '';

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( DataHandler::NONCE_DELETE, DataHandler::NONCE_DELETE_FIELD );
		Functions\when( 'delete_option' )->alias(
			static function ( string $option ) use ( &$deleted ): bool {
				$deleted[] = $option;

				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/admin.php' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( array $args, string $url ): string {
				return $url . '?' . \http_build_query( $args );
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);

		( new DataHandler( new WpTranslator() ) )->handleDelete();

		self::assertSame( Installer::ownedOptions(), $deleted );
		self::assertStringContainsString( 'page=' . StatusPage::PAGE, $redirect );
		self::assertStringContainsString( 'antispam_data=deleted', $redirect );
	}

	/**
	 * The Data tab carries the two controls that make the delete button reversible: a nonce-signed
	 * download link, and a plain multipart form that posts a file to `admin-post.php`.
	 *
	 * @return void
	 */
	public function test_the_data_tab_offers_a_backup_download_and_a_restore_form(): void {
		$html = $this->render();

		self::assertStringContainsString( 'Backup and restore', $html );
		self::assertStringContainsString( 'action=' . BackupHandler::ACTION_EXPORT, $html );
		self::assertStringContainsString( 'Download the backup (JSON)', $html );
		self::assertStringContainsString( 'name="' . BackupHandler::NONCE_FIELD . '"', $html );
		self::assertStringContainsString( 'value="' . BackupHandler::ACTION_RESTORE . '"', $html );
		self::assertStringContainsString( 'enctype="multipart/form-data"', $html );
		self::assertStringContainsString( 'type="file"', $html );
		self::assertStringContainsString( 'name="' . BackupHandler::FILE_FIELD . '"', $html );
		self::assertStringNotContainsString( 'before the last restore', $html, 'no copy yet, so no link to it' );
	}

	/**
	 * With a pre-restore snapshot stored, the card offers it as well — and only then.
	 *
	 * @return void
	 */
	public function test_a_pre_restore_copy_is_offered_when_there_is_one(): void {
		\update_option( SiteBackup::SNAPSHOT_OPTION, '{"format":"lean-antispam-backup","version":1,"options":{},"tables":{}}', false );

		$html = $this->render();

		self::assertStringContainsString( 'before the last restore', $html );
		self::assertStringContainsString( BackupHandler::SOURCE_FIELD . '=pre', $html );
	}

	/**
	 * A finished restore says what came back; a refused one names the reason instead of a code.
	 *
	 * @return void
	 */
	public function test_the_restore_flags_become_notices(): void {
		$restored = $this->renderWithQuery(
			array(
				'antispam_data'    => 'restored',
				'antispam_rows'    => '42',
				'antispam_options' => '7',
			)
		);

		self::assertStringContainsString( 'Backup restored: 42 rows and 7 settings.', $restored );

		$refused = $this->renderWithQuery(
			array(
				'antispam_data'   => 'restore_failed',
				'antispam_reason' => 'version',
			)
		);

		self::assertStringContainsString( 'The backup was not restored: it was written by a newer version of the plugin.', $refused );
		self::assertStringContainsString( 'notice-error', $refused );

		$unknown = $this->renderWithQuery(
			array(
				'antispam_data'   => 'restore_failed',
				'antispam_reason' => '<script>',
			)
		);

		self::assertStringContainsString( 'it is not a Lean-AntiSpam backup file', $unknown, 'an unknown reason is never printed as it came' );
		self::assertStringNotContainsString( '<script>', $unknown );
	}

	/**
	 * A file whose tables were cut at export time says so in the notice: a partial restore the owner
	 * knows about is not the same as one they discover later.
	 *
	 * @return void
	 */
	public function test_a_cut_restore_says_that_rows_are_missing(): void {
		$whole = $this->renderWithQuery(
			array(
				'antispam_data'    => 'restored',
				'antispam_rows'    => '5',
				'antispam_options' => '2',
			)
		);

		self::assertStringNotContainsString( 'the oldest rows are not in the file', $whole );

		$cut = $this->renderWithQuery(
			array(
				'antispam_data'      => 'restored',
				'antispam_rows'      => '5',
				'antispam_options'   => '2',
				'antispam_truncated' => '1',
			)
		);

		self::assertStringContainsString( 'Backup restored: 5 rows and 2 settings.', $cut );
		self::assertStringContainsString( 'the oldest rows are not in the file', $cut );
	}

	/**
	 * A rollback of a file that has no `.previous` copy is refused, not attempted.
	 *
	 * @return void
	 */
	public function test_a_rollback_of_an_unknown_file_is_refused(): void {
		$redirect = '';
		$post     = array( DataHandler::DATASET_FIELD => '../wp-config.php' );

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( DataHandler::NONCE_ROLLBACK, DataHandler::NONCE_ROLLBACK_FIELD );
		Functions\when( 'wp_unslash' )->alias( static fn ( $value ) => $value );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $value ) => (string) $value );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/admin.php' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( array $args, string $url ): string {
				return $url . '?' . \http_build_query( $args );
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test posts the field itself.
		$_POST = $post;

		try {
			( new DataHandler( new WpTranslator(), new WpRequestReader() ) )->handleRollback();
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- cleaning up the test's own superglobal.
			$_POST = array();
		}

		self::assertStringContainsString( 'antispam_data=rollback_failed', $redirect );
	}

	/**
	 * Renders the page with query flags, the way `admin-post.php` comes back to it.
	 *
	 * @param array<string,string> $query Query arguments.
	 * @return string
	 */
	private function renderWithQuery( array $query ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the test sets the flags itself.
		$_GET = $query;

		try {
			return $this->render();
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- cleaning up the test's own superglobal.
			$_GET = array();
		}
	}

	/**
	 * Renders the page with the given log, settings and data facts.
	 *
	 * @param FixedDecisionLogReader|null     $log Log reader.
	 * @param InMemorySettingsRepository|null $settings Settings, when the test needs dry run on.
	 * @param FixedDataFacts|null             $facts Data facts.
	 * @return string
	 */
	private function render(
		?FixedDecisionLogReader $log = null,
		?InMemorySettingsRepository $settings = null,
		?FixedDataFacts $facts = null
	): string {
		$log      = $log ?? new FixedDecisionLogReader();
		$settings = $settings ?? new InMemorySettingsRepository();
		$facts    = $facts ?? new FixedDataFacts();
		$status   = new StatusSection( $log, new FixedSiteFacts(), $settings, new WpTranslator() );

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( $action = -1, $name = '_wpnonce' ): void {
				unset( $action );

				$field = '<input type="hidden" name="' . \htmlspecialchars( (string) $name, \ENT_QUOTES ) . '" value="nonce" />';

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double, nothing is printed to a browser.
				echo $field;
			}
		);
		Functions\when( 'submit_button' )->justReturn( '' );
		Functions\when( 'wp_nonce_url' )->alias(
			static function ( string $url, string $action = '', string $name = '_wpnonce' ): string {
				unset( $action );

				return $url . ( \str_contains( $url, '?' ) ? '&' : '?' ) . $name . '=nonce';
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( string $key, string $value = '', string $url = '' ): string {
				return $url . ( \str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value;
			}
		);
		Functions\when( 'wp_unslash' )->alias( static fn ( $value ) => $value );
		Functions\when( 'sanitize_key' )->alias( static fn ( $value ): string => \strtolower( \preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ?? '' ) );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );

		\ob_start();
		( new StatusPage(
			$status,
			$log,
			$settings,
			$facts,
			new WpTranslator(),
			new WpRequestReader(),
			new \AntiSpam\Platform\WordPress\Support\RetentionPolicy(),
			\AntiSpam\Core\Domain\Entitlement::of( \AntiSpam\Core\Domain\Plan::Studio, \AntiSpam\Core\Domain\LicenseStatus::Active, 10 )
		) )->render();
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}
}
