<?php
/**
 * T14 — GDPR exporter and eraser (docs/TESTING.md).
 *
 * @package AntiSpam\Tests\Privacy
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Privacy;

use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Adapter\WpPrivacyEraser;
use AntiSpam\Platform\WordPress\Adapter\WpPrivacyExporter;
use AntiSpam\Platform\WordPress\PlatformBootstrap;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The privacy claim is only credible if export and erasure actually work.
 */
final class PrivacyTest extends WordPressTestCase {

	/**
	 * Installs a fake database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();
	}

	/**
	 * An unknown address exports nothing, and says so.
	 *
	 * @return void
	 */
	public function test_export_of_unknown_address_is_empty(): void {
		$export = ( new WpPrivacyExporter( 'test-salt' ) )->export( 'nobody@example.com' );

		self::assertSame( array(), $export['data'] );
		self::assertTrue( $export['done'] );
	}

	/**
	 * A known address exports the stored hash and row count — never the address itself.
	 *
	 * @return void
	 */
	public function test_export_returns_hash_and_count(): void {
		$email = 'user@example.com';
		$hash  = Subject::fromEmail( EmailAddress::fromString( $email ) )->hash( 'test-salt' );

		$this->setRowCount( 2 );

		$export = ( new WpPrivacyExporter( 'test-salt' ) )->export( $email );

		self::assertCount( 1, $export['data'] );
		self::assertSame( 'antispam-decisions', $export['data'][0]['group_id'] );

		$values = \array_column( $export['data'][0]['data'], 'value' );

		self::assertContains( $hash, $values );
		self::assertContains( '2', $values );
		self::assertStringNotContainsString( $email, (string) \json_encode( $export ) );
	}

	/**
	 * Invalid input is not looked up at all.
	 *
	 * @return void
	 */
	public function test_invalid_email_exports_nothing(): void {
		$export = ( new WpPrivacyExporter( 'test-salt' ) )->export( 'not-an-email' );

		self::assertSame( array(), $export['data'] );
	}

	/**
	 * Erasure deletes rows for the address hash in both tables.
	 *
	 * @return void
	 */
	public function test_eraser_deletes_rows(): void {
		$email  = 'user@example.com';
		$erased = ( new WpPrivacyEraser( 'test-salt' ) )->erase( $email );

		self::assertGreaterThanOrEqual( 0, $erased );

		$sql = \implode( "\n", $GLOBALS['wpdb']->queries );

		self::assertStringContainsString( 'DELETE FROM wp_antispam_decisions', $sql );
		self::assertStringContainsString( 'DELETE FROM wp_antispam_suppressions', $sql );
		self::assertStringContainsString( Subject::fromEmail( EmailAddress::fromString( $email ) )->hash( 'test-salt' ), $sql );
		self::assertStringNotContainsString( $email, $sql );
	}

	/**
	 * The eraser ignores invalid addresses.
	 *
	 * @return void
	 */
	public function test_eraser_ignores_invalid_email(): void {
		self::assertSame( 0, ( new WpPrivacyEraser( 'test-salt' ) )->erase( 'nope' ) );
		self::assertSame( array(), $GLOBALS['wpdb']->queries );
	}

	/**
	 * Both privacy hooks are registered with callables and friendly names.
	 *
	 * @return void
	 */
	public function test_privacy_hooks_are_registered(): void {
		$exporters = PlatformBootstrap::registerPrivacyExporter( array() );
		$erasers   = PlatformBootstrap::registerPrivacyEraser( array() );

		self::assertArrayHasKey( 'antispam', $exporters );
		self::assertArrayHasKey( 'antispam', $erasers );
		self::assertTrue( \is_callable( $exporters['antispam']['callback'] ) );
		self::assertTrue( \is_callable( $erasers['antispam']['callback'] ) );
		self::assertArrayHasKey( 'exporter_friendly_name', $exporters['antispam'] );
		self::assertArrayHasKey( 'eraser_friendly_name', $erasers['antispam'] );

		$result = $erasers['antispam']['callback']( 'user@example.com' );

		self::assertTrue( $result['done'] );
		self::assertArrayHasKey( 'items_removed', $result );
	}

	/**
	 * Makes the fake database report a row count for the export query.
	 *
	 * @param int $count Row count.
	 * @return void
	 */
	private function setRowCount( int $count ): void {
		$database = $GLOBALS['wpdb'];

		if ( $database instanceof FakeWpdb ) {
			$database->nextVar = (string) $count;
		}
	}
}
