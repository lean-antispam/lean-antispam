<?php
/**
 * The backup file: what it carries, what it never carries, and what a restore refuses.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Platform\WordPress\Support\SiteBackup;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * A file an operator uploads is hostile input until proven otherwise: names from it never become
 * option names or table names, secrets never leave the site, and a restore keeps a copy of what it
 * replaced.
 */
final class SiteBackupTest extends WordPressTestCase {

	/**
	 * A fake database with one row per plugin table and the add-on's list table present.
	 *
	 * @return FakeWpdb
	 */
	private function wpdb(): FakeWpdb {
		$wpdb = new FakeWpdb();

		$wpdb->queryResults = array(
			'antispam_decisions'       => array(
				array(
					'id'     => '7',
					'action' => 'block',
				),
			),
			'antispam_suppressions'    => array(
				array(
					'subject_hash' => 'abc',
					'kind'         => 'email',
				),
			),
			'antispam_scan_candidates' => array(),
			'antispam_lists'           => array(
				array(
					'id'      => '1',
					'pattern' => '*@example.test',
				),
			),
		);
		$wpdb->nextVar      = 'wp_antispam_lists';
		$wpdb->nextRow      = array(
			'id'     => '0',
			'action' => 'block',
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	/**
	 * Boots the JSON encoder the snapshot uses.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_json_encode' )->alias( static fn ( $value ): string => (string) \json_encode( $value ) );
	}

	/**
	 * The file names its format and version, carries the owned options and tables, and never carries
	 * a secret: neither the licence key nor the reputation API key nor the snapshot option itself.
	 *
	 * @return void
	 */
	public function test_the_snapshot_holds_the_data_and_never_a_secret(): void {
		$this->wpdb();

		\update_option( LicenseOptions::KEY, 'licence-key-value', false );
		\update_option(
			WpSettingsRepository::OPTION,
			array(
				'dry_run'            => '1',
				'reputation_api_key' => 'secret-api-key',
			),
			false
		);
		\update_option( SiteBackup::SNAPSHOT_OPTION, '{"old":"snapshot"}', false );

		$snapshot = ( new SiteBackup() )->snapshot();
		$json     = (string) \json_encode( $snapshot );

		self::assertSame( SiteBackup::FORMAT, $snapshot['format'] );
		self::assertSame( SiteBackup::VERSION, $snapshot['version'] );
		self::assertArrayHasKey( 'decisions', $snapshot['tables'] );
		self::assertArrayHasKey( 'lists', $snapshot['tables'], 'the add-on table is carried when it exists' );
		self::assertSame(
			array(
				array(
					'id'     => '7',
					'action' => 'block',
				),
			),
			$snapshot['tables']['decisions']['rows']
		);

		self::assertArrayNotHasKey( LicenseOptions::KEY, $snapshot['options'] );
		self::assertArrayNotHasKey( SiteBackup::SNAPSHOT_OPTION, $snapshot['options'], 'a snapshot never nests the last one' );
		self::assertSame( '1', $snapshot['options'][ WpSettingsRepository::OPTION ]['dry_run'] );
		self::assertArrayNotHasKey( 'reputation_api_key', $snapshot['options'][ WpSettingsRepository::OPTION ] );

		self::assertStringNotContainsString( 'licence-key-value', $json );
		self::assertStringNotContainsString( 'secret-api-key', $json );
	}

	/**
	 * A file that is not ours, or that a newer plugin wrote, is refused before anything is written.
	 *
	 * @return void
	 */
	public function test_a_foreign_or_newer_file_is_refused(): void {
		$backup = new SiteBackup();

		$foreign = $backup->restore(
			array(
				'format'  => 'something-else',
				'version' => 1,
				'options' => array(),
				'tables'  => array(),
			)
		);

		self::assertFalse( $foreign['ok'] );
		self::assertSame( 'invalid', $backup->failure() );

		$newer = $backup->restore(
			array(
				'format'  => SiteBackup::FORMAT,
				'version' => SiteBackup::VERSION + 1,
				'options' => array(),
				'tables'  => array(),
			)
		);

		self::assertFalse( $newer['ok'] );
		self::assertSame( 'version', $backup->failure() );

		$empty = $backup->restore( array() );

		self::assertFalse( $empty['ok'] );
		self::assertSame( 'invalid', $backup->failure() );
		self::assertNull( \get_option( WpSettingsRepository::OPTION, null ), 'nothing was written' );
	}

	/**
	 * A restore writes the owned options, ignores names it does not own, and puts the settings secret
	 * back from the site even though the file never carried it.
	 *
	 * @return void
	 */
	public function test_a_restore_writes_owned_options_and_keeps_the_settings_secret(): void {
		$this->wpdb();

		\update_option(
			WpSettingsRepository::OPTION,
			array(
				'dry_run'            => '0',
				'reputation_api_key' => 'current-secret',
			),
			false
		);

		$result = ( new SiteBackup() )->restore(
			array(
				'format'  => SiteBackup::FORMAT,
				'version' => 1,
				'options' => array(
					WpSettingsRepository::OPTION => array( 'dry_run' => '1' ),
					LicenseOptions::KEY          => 'injected-key',
					'wp_user_roles'              => array( 'administrator' ),
				),
				'tables'  => array(),
			)
		);

		self::assertTrue( $result['ok'] );
		self::assertSame( 1, $result['options'], 'only the owned option was written' );

		$stored = \get_option( WpSettingsRepository::OPTION );

		self::assertSame( '1', $stored['dry_run'] );
		self::assertSame( 'current-secret', $stored['reputation_api_key'], 'the secret the site has now survives' );
		self::assertNull( \get_option( 'wp_user_roles', null ), 'an option we do not own is refused' );

		$licence = new SiteBackup();

		self::assertTrue(
			$licence->restore(
				array(
					'format'  => SiteBackup::FORMAT,
					'version' => 1,
					'options' => array( LicenseOptions::KEY => 'x' ),
					'tables'  => array(),
				)
			)['ok']
		);
		self::assertNull( \get_option( LicenseOptions::KEY, null ), 'a licence key in a file is never written' );
	}

	/**
	 * Tables are replaced through the site's own names, and rows are cut to the table's own columns:
	 * a key that is not a column of the table is dropped, not turned into one.
	 *
	 * @return void
	 */
	public function test_a_restore_replaces_rows_and_drops_unknown_columns(): void {
		$wpdb = $this->wpdb();

		$result = ( new SiteBackup() )->restore(
			array(
				'format'  => SiteBackup::FORMAT,
				'version' => 1,
				'options' => array(),
				'tables'  => array(
					'decisions'  => array(
						'rows' => array(
							array(
								'id'     => '9',
								'action' => 'block',
								'sneaky' => 'dropped',
							),
						),
					),
					'wp_options' => array( 'rows' => array( array( 'option_value' => 'pwned' ) ) ),
				),
			)
		);

		self::assertTrue( $result['ok'] );
		self::assertSame( 1, $result['rows'] );
		self::assertSame(
			array(
				array(
					'id'     => '9',
					'action' => 'block',
				),
			),
			$wpdb->inserted['wp_antispam_decisions'] ?? array()
		);
		self::assertStringContainsString( 'DELETE FROM wp_antispam_decisions', \implode( "\n", $wpdb->queries ) );
		self::assertArrayNotHasKey( 'wp_options', $wpdb->inserted, 'a table name from the file is never used' );
	}

	/**
	 * Before anything is replaced, the state that is about to be lost is kept — and it can be read back.
	 *
	 * @return void
	 */
	public function test_a_restore_keeps_the_state_it_replaces(): void {
		$this->wpdb();

		\update_option( WpSettingsRepository::OPTION, array( 'dry_run' => '1' ), false );

		$backup = new SiteBackup();

		self::assertNull( $backup->preRestore(), 'nothing stored yet' );

		$backup->restore(
			array(
				'format'  => SiteBackup::FORMAT,
				'version' => 1,
				'options' => array( WpSettingsRepository::OPTION => array( 'dry_run' => '0' ) ),
				'tables'  => array(),
			)
		);

		$kept = $backup->preRestore();

		self::assertIsArray( $kept );
		self::assertSame( SiteBackup::FORMAT, $kept['format'] );
		self::assertSame( '1', $kept['options'][ WpSettingsRepository::OPTION ]['dry_run'], 'the copy holds the state from before the restore' );
	}

	/**
	 * A table bigger than the row cap is cut, and the file says so instead of pretending to be whole.
	 *
	 * @return void
	 */
	public function test_a_big_table_is_cut_and_marked(): void {
		$wpdb = $this->wpdb();
		$rows = array();

		for ( $i = 0; $i <= SiteBackup::MAX_ROWS; $i++ ) {
			$rows[] = array( 'id' => (string) $i );
		}

		$wpdb->queryResults['antispam_decisions'] = $rows;

		$snapshot = ( new SiteBackup() )->snapshot();

		self::assertCount( SiteBackup::MAX_ROWS, $snapshot['tables']['decisions']['rows'] );
		self::assertTrue( $snapshot['tables']['decisions']['truncated'] );
		self::assertSame( SiteBackup::MAX_ROWS + 1, $snapshot['tables']['decisions']['total'] );
	}

	/**
	 * The table lookup escapes the LIKE wildcards: `_` matches any character, so an unescaped pattern
	 * would find a stranger's table on a host with unusual names.
	 *
	 * @return void
	 */
	public function test_the_table_lookup_escapes_the_like_wildcard(): void {
		$wpdb = $this->wpdb();

		( new SiteBackup() )->snapshot();

		$shows = \array_values(
			\array_filter(
				$wpdb->queries,
				static fn ( string $query ): bool => \str_starts_with( $query, 'SHOW TABLES LIKE' )
			)
		);

		self::assertNotEmpty( $shows, 'the add-on table is looked up before it is read' );
		self::assertSame( 1, \preg_match( '/wp\\\\+_antispam\\\\+_lists/', $shows[0] ), 'both underscores are escaped: ' . $shows[0] );
	}

	/**
	 * A column name in the file is a plain identifier or it is dropped: `wpdb::insert()` backticks the
	 * field names without escaping them, so the file must never be able to name a column.
	 *
	 * @return void
	 */
	public function test_a_column_named_by_the_file_is_refused(): void {
		$wpdb = $this->wpdb();

		// An empty table means the columns would otherwise come from the file's own row.
		$wpdb->nextRow = null;

		$result = ( new SiteBackup() )->restore(
			array(
				'format'  => SiteBackup::FORMAT,
				'version' => 1,
				'options' => array(),
				'tables'  => array(
					'decisions' => array(
						'rows' => array(
							array(
								'action'        => 'block',
								'id` = 1; DROP' => 'x',
								'not a column'  => 'y',
							),
						),
					),
				),
			)
		);

		self::assertTrue( $result['ok'] );
		self::assertSame( array( array( 'action' => 'block' ) ), $wpdb->inserted['wp_antispam_decisions'] ?? array() );
	}

	/**
	 * The settings revision is what the plugin's caches are keyed by, so a restore moves it past both
	 * the current and the restored number instead of handing a screen an old cache entry.
	 *
	 * @return void
	 */
	public function test_a_restore_moves_the_settings_revision_forward(): void {
		$this->wpdb();

		\update_option(
			WpSettingsRepository::OPTION,
			array(
				'dry_run'   => '0',
				'_revision' => 9,
			),
			false
		);

		( new SiteBackup() )->restore(
			array(
				'format'  => SiteBackup::FORMAT,
				'version' => 1,
				'options' => array(
					WpSettingsRepository::OPTION => array(
						'dry_run'   => '1',
						'_revision' => 2,
					),
				),
				'tables'  => array(),
			)
		);

		self::assertSame( 10, (int) \get_option( WpSettingsRepository::OPTION )['_revision'] );
	}

	/**
	 * A file whose tables were cut at export time says so, and the restore reports it back.
	 *
	 * @return void
	 */
	public function test_a_cut_file_is_reported_as_truncated(): void {
		$this->wpdb();

		$result = ( new SiteBackup() )->restore(
			array(
				'format'  => SiteBackup::FORMAT,
				'version' => 1,
				'options' => array(),
				'tables'  => array(
					'decisions' => array(
						'rows'      => array( array( 'id' => '1' ) ),
						'truncated' => true,
					),
				),
			)
		);

		self::assertTrue( $result['ok'] );
		self::assertSame( array( 'decisions' ), $result['truncated'] );
	}

	/**
	 * A snapshot option that does not parse is no copy at all, not a fatal.
	 *
	 * @return void
	 */
	public function test_a_broken_snapshot_option_reads_as_no_copy(): void {
		\update_option( SiteBackup::SNAPSHOT_OPTION, 'not json', false );

		self::assertNull( ( new SiteBackup() )->preRestore() );
	}
}
