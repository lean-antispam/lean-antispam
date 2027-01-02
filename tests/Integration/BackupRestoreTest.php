<?php
/**
 * The backup round trip against a real WordPress: snapshot, delete everything, restore, and the rows
 * and settings are back — while the licence key never left the site.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Platform\WordPress\Support\SiteBackup;
use AntiSpam\Shared\SystemClock;

/**
 * What the Data card promises: a file that brings back what "delete everything" removed.
 */
final class BackupRestoreTest extends WordPressTestCase {

	/**
	 * Snapshot, wipe, restore: the decision row, the suppressions and the settings come back, and the
	 * licence key was never in the file.
	 *
	 * @return void
	 */
	public function test_a_snapshot_restores_what_the_delete_removed(): void {
		global $wpdb;

		Installer::activate();

		$settings = new WpSettingsRepository();
		$settings->set( SettingKey::RetentionDays, SettingValue::fromInt( 17 ) );
		$settings->set( SettingKey::LoginGuard, SettingValue::fromBool( true ) );

		$log   = new WpDecisionLog( new SystemClock(), \wp_salt( 'antispam' ) );
		$table = MigrationRunner::table( 'decisions' );

		$log->record(
			Decision::of(
				Action::Block,
				Score::zero()->add( new Detection( DetectorKey::fromString( 'test.backup' ), 90, Reason::RateLimited, array() ) )
			),
			'comment',
			Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) )
		);

		\update_option( LicenseOptions::KEY, 'licence-key-value', false );

		self::assertSame( 1, $this->row_count( $table ) );

		$backup   = new SiteBackup();
		$snapshot = $backup->snapshot();
		$file     = (string) \json_encode( $snapshot );

		self::assertStringNotContainsString( 'licence-key-value', $file, 'the licence key never leaves the site' );
		self::assertSame( 1, \count( $snapshot['tables']['decisions']['rows'] ) );

		// The button on the card, exactly: the plugin's own uninstall, then the tables migrate back on
		// the next activation (which is what happens when the site activates the plugin again).
		Installer::uninstallSite();
		Installer::activate();

		self::assertSame( 0, $this->row_count( $table ), 'the delete really removed the rows' );
		self::assertNotSame( 17, $settings->get( SettingKey::RetentionDays )->asInt(), 'the delete removed the settings' );

		$result = $backup->restore( (array) \json_decode( $file, true ) );

		self::assertTrue( $result['ok'] );
		self::assertSame( 1, $result['rows'] );
		self::assertSame( 1, $this->row_count( $table ), 'the decision row is back' );
		self::assertSame( 17, $settings->get( SettingKey::RetentionDays )->asInt() );
		self::assertTrue( $settings->get( SettingKey::LoginGuard )->asBool() );
		self::assertFalse( \get_option( LicenseOptions::KEY ), 'the key is never in the file, so a restore leaves it to the operator to paste again' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned table name from MigrationRunner::table().
		$hash = (string) $wpdb->get_var( 'SELECT subject_hash FROM ' . $table . ' LIMIT 1' );

		self::assertNotSame( '', $hash, 'the restored row carries its subject hash' );
		self::assertStringNotContainsString( '203.0.113.7', $hash, 'and never the address itself' );
	}

	/**
	 * On a network the file is per site: a snapshot taken on one site carries that site's tables, and
	 * a restore writes only into the site it is run on.
	 *
	 * @return void
	 */
	public function test_a_snapshot_and_a_restore_stay_on_the_current_site(): void {
		if ( ! \is_multisite() ) {
			self::markTestSkipped( 'the multisite harness (composer test:int:ms) is the only place this can be seen' );
		}

		Installer::activate();

		// A marker of this site's own, written after activation (which stamps the real version).
		\update_option( 'antispam_version', 'site-one' );
		\update_option( LicenseOptions::KEY, 'site-one-key', false );

		$snapshot = ( new SiteBackup() )->snapshot();

		self::assertSame( SiteBackup::FORMAT, $snapshot['format'] );
		self::assertArrayNotHasKey( LicenseOptions::KEY, $snapshot['options'] );

		$other = self::factory()->blog->create();

		\switch_to_blog( $other );

		try {
			// A fresh site of the network has no plugin tables until the plugin is activated there.
			Installer::activate();

			self::assertSame( 0, $this->row_count( MigrationRunner::table( 'decisions' ) ), 'another site starts empty' );

			( new SiteBackup() )->restore( $snapshot );

			self::assertSame( 'site-one', \get_option( 'antispam_version' ), 'the restore wrote into the site it ran on' );
			self::assertFalse( \get_option( LicenseOptions::KEY ), 'and still never carries the licence key' );
		} finally {
			\restore_current_blog();
		}

		self::assertSame( 'site-one', \get_option( 'antispam_version' ) );
	}
}
