<?php
/**
 * The request reader: the one place superglobals are read, so the shapes the backup feature needs are
 * pinned here — a query counter and the uploaded file a restore form posts.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * Names in, safe scalars out — including a file upload, whose temporary path is used only to read it.
 */
final class WpRequestReaderTest extends WordPressTestCase {

	/**
	 * The name sanitiser the reader applies to an uploaded file name.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_file_name' )->alias(
			static fn ( string $name ): string => (string) \preg_replace( '/[^A-Za-z0-9._-]/', '', $name )
		);
	}

	/**
	 * Counters arrive as strings and may be missing or hostile: what comes out is a non-negative int.
	 *
	 * @return void
	 */
	public function test_a_query_counter_is_a_non_negative_integer(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the test sets the query itself.
		$_GET = array(
			'rows'    => '42',
			'options' => '-7',
			'junk'    => 'many',
			'nested'  => array( '1' ),
		);

		try {
			$reader = new WpRequestReader();

			self::assertSame( 42, $reader->queryInt( 'rows' ) );
			self::assertSame( 0, $reader->queryInt( 'options' ), 'a negative counter is clamped' );
			self::assertSame( 0, $reader->queryInt( 'junk' ) );
			self::assertSame( 0, $reader->queryInt( 'nested' ), 'an array is not a number' );
			self::assertSame( 0, $reader->queryInt( 'absent' ) );
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- cleaning up the test's own superglobal.
			$_GET = array();
		}
	}

	/**
	 * An uploaded file is normalised to the three facts the handler needs, and nothing else.
	 *
	 * @return void
	 */
	public function test_an_uploaded_file_is_normalised(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test posts the upload itself.
		$_FILES = array(
			'antispam_backup_file' => array(
				'name'     => '../back up(1).json',
				'tmp_name' => '/tmp/phpXXXX',
				'error'    => 0,
			),
		);

		try {
			$file = ( new WpRequestReader() )->uploadedFile( 'antispam_backup_file' );

			$name = $file['name'] ?? '';

			self::assertStringNotContainsString( '/', $name, 'a path never survives' );
			self::assertStringNotContainsString( '(', $name, 'odd characters are stripped' );
			self::assertStringEndsWith( '.json', $name );
			self::assertSame( '/tmp/phpXXXX', $file['tmp'] ?? '' );
			self::assertSame( 0, $file['error'] ?? -1 );
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- cleaning up the test's own superglobal.
			$_FILES = array();
		}
	}

	/**
	 * No field, no file: a restore form posted without choosing a file is a null, not a warning.
	 *
	 * @return void
	 */
	public function test_a_missing_or_empty_upload_is_null(): void {
		$reader = new WpRequestReader();

		self::assertNull( $reader->uploadedFile( 'antispam_backup_file' ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test posts the upload itself.
		$_FILES = array(
			'empty'  => array(
				'name'     => 'backup.json',
				'tmp_name' => '',
				'error'    => 0,
			),
			'nested' => array(
				'name'     => array( 'one.json', 'two.json' ),
				'tmp_name' => array( '/tmp/a', '/tmp/b' ),
				'error'    => array( 0, 0 ),
			),
		);

		try {
			self::assertNull( $reader->uploadedFile( 'empty' ) );
			self::assertNull( $reader->uploadedFile( 'nested' ), 'a multi-file upload is not one file' );
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- cleaning up the test's own superglobal.
			$_FILES = array();
		}
	}
}
