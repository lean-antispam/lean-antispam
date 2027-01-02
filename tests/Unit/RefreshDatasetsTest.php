<?php
/**
 * `bin/refresh-datasets.php` — the offline half of the freshness workflow (ADR-272, K3).
 *
 * The network belongs to CI; what is tested here is the part that rewrites committed data: the same
 * two upstream files must always produce the same bytes, a truncated download must never wipe the
 * bundled list, and the readme's count is rewritten together with the data it describes.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Drives the refresh CLI on small fixtures in a temp directory.
 */
final class RefreshDatasetsTest extends TestCase {

	/**
	 * Temp workspace.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Dataset directory inside the workspace.
	 *
	 * @var string
	 */
	private string $datasets = '';

	/**
	 * Skips when processes cannot be spawned, then writes the fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! \function_exists( 'exec' ) ) {
			self::markTestSkipped( 'exec() is disabled: the refresh CLI cannot be driven from this host.' );
		}

		$this->dir      = \sys_get_temp_dir() . '/antispam-refresh-' . \bin2hex( \random_bytes( 4 ) );
		$this->datasets = $this->dir . '/datasets';
		\mkdir( $this->datasets, 0700, true );

		$this->fixture( 'tor-exit-nodes.json', 'tor', array( '1.1.1.1', '2.2.2.2', '3.3.3.3', '4.4.4.4' ) );
		$this->fixture( 'disposable-domains.json', 'disposable-domains', array( 'a.example', 'b.example', 'c.example', 'd.example' ) );

		\file_put_contents( $this->dir . '/tor.txt', "5.5.5.5\n1.1.1.1\n# a comment\n5.5.5.5\nnot-an-ip\n4.4.4.4\n" );
		\file_put_contents( $this->dir . '/mc.txt', "E.example\nf.example\n# comment\nnodot\na.example\nF.EXAMPLE\n" );
	}

	/**
	 * Removes the workspace.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( '' !== $this->dir && \is_dir( $this->dir ) ) {
			$entries = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $entries as $entry ) {
				if ( $entry instanceof \SplFileInfo ) {
					$entry->isDir() ? \rmdir( $entry->getPathname() ) : \unlink( $entry->getPathname() );
				}
			}

			\rmdir( $this->dir );
		}

		parent::tearDown();
	}

	/**
	 * The rewrite keeps the reviewed header, sorts and dedupes the entries, and sets count/date.
	 *
	 * @return void
	 */
	public function test_the_rewrite_keeps_the_header_and_sorts_unique_entries(): void {
		[ $status, $output ] = $this->refresh( '--date=2027-01-01' );

		self::assertSame( 0, $status, $output );

		$tor = $this->decode( 'tor-exit-nodes.json' );

		self::assertSame( 'tor', $tor['dataset'] );
		self::assertSame( 'https://example.invalid/tor', $tor['source'] );
		self::assertSame( 'Public data', $tor['license'] );
		self::assertSame( '2027-01-01', $tor['generated'] );
		self::assertSame( array( '1.1.1.1', '4.4.4.4', '5.5.5.5' ), $tor['entries'], 'duplicates, comments and non-IP lines are dropped' );
		self::assertSame( 3, $tor['count'] );

		$domains = $this->decode( 'disposable-domains.json' );

		self::assertSame( array( 'a.example', 'e.example', 'f.example' ), $domains['entries'], 'domains are lower-cased and deduped' );
		self::assertSame( 3, $domains['count'] );
	}

	/**
	 * The same sources always produce the same bytes, so an unchanged upstream means no diff.
	 *
	 * @return void
	 */
	public function test_a_second_run_is_byte_identical_and_passes_check(): void {
		self::assertSame( 0, $this->refresh( '--date=2027-01-01' )[0] );

		$before = (string) \file_get_contents( $this->datasets . '/tor-exit-nodes.json' );

		self::assertSame( 0, $this->refresh( '--date=2027-01-01' )[0] );
		self::assertSame( $before, (string) \file_get_contents( $this->datasets . '/tor-exit-nodes.json' ), 'a rerun with the same inputs must not churn the file' );

		[ $status, $output ] = $this->refresh( '--date=2027-01-01 --check' );
		self::assertSame( 0, $status, $output );

		[ $status, $output ] = $this->refresh( '--date=2027-01-02 --check' );
		self::assertSame( 1, $status );
		self::assertStringContainsString( 'stale', $output );
	}

	/**
	 * A truncated download is refused and the bundled list stays untouched.
	 *
	 * @return void
	 */
	public function test_a_truncated_source_is_refused_and_writes_nothing(): void {
		$before = (string) \file_get_contents( $this->datasets . '/tor-exit-nodes.json' );

		\file_put_contents( $this->dir . '/tor.txt', "5.5.5.5\n" );

		[ $status, $output ] = $this->refresh( '--date=2027-01-01' );

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'FAIL', $output );
		self::assertSame( $before, (string) \file_get_contents( $this->datasets . '/tor-exit-nodes.json' ), 'the bundled list must survive a failed refresh' );
	}

	/**
	 * The readme's stated count follows the refreshed list in the same run (F-04/F-05, ADR-278).
	 *
	 * @return void
	 */
	public function test_the_readme_count_is_rewritten_to_the_refreshed_one(): void {
		\file_put_contents( $this->dir . '/readme.txt', "A bundled list of 4 burner domains, refreshed.\n" );

		[ $status, $output ] = $this->refresh( '--date=2027-01-01 --readme=' . \escapeshellarg( $this->dir . '/readme.txt' ) );

		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( 'readme: 4 → 3', $output );
		self::assertSame(
			"A bundled list of 3 burner domains, refreshed.\n",
			(string) \file_get_contents( $this->dir . '/readme.txt' ),
			'the copy cannot advertise a count the same commit contradicts'
		);

		// A number the readme never states is not invented, and an up-to-date readme is left alone.
		\file_put_contents( $this->dir . '/readme.txt', "No numbers here.\n" );

		[ $status, $output ] = $this->refresh( '--date=2027-01-01 --readme=' . \escapeshellarg( $this->dir . '/readme.txt' ) );

		self::assertSame( 0, $status, $output );
		self::assertSame( "No numbers here.\n", (string) \file_get_contents( $this->dir . '/readme.txt' ) );
	}

	/**
	 * Without both downloaded sources there is nothing to refresh from.
	 *
	 * @return void
	 */
	public function test_the_sources_are_required(): void {
		[ $status, $output ] = $this->invoke( '--tor=' . \escapeshellarg( $this->dir . '/tor.txt' ) );

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'mailchecker', $output );
	}

	/**
	 * Writes one small dataset fixture.
	 *
	 * @param string       $file    File name.
	 * @param string       $dataset Dataset name.
	 * @param list<string> $entries Entries.
	 * @return void
	 */
	private function fixture( string $file, string $dataset, array $entries ): void {
		$body = \json_encode(
			array(
				'schema'    => 1,
				'dataset'   => $dataset,
				'generated' => '2026-12-09',
				'source'    => 'https://example.invalid/' . ( 'tor' === $dataset ? 'tor' : 'mailchecker' ),
				'license'   => 'tor' === $dataset ? 'Public data' : 'MIT',
				'count'     => \count( $entries ),
				'entries'   => $entries,
			),
			\JSON_UNESCAPED_SLASHES
		);

		\file_put_contents( $this->datasets . '/' . $file, $body . "\n" );
	}

	/**
	 * Reads one refreshed dataset file.
	 *
	 * @param string $file File name.
	 * @return array<string, mixed>
	 */
	private function decode( string $file ): array {
		$decoded = \json_decode( (string) \file_get_contents( $this->datasets . '/' . $file ), true );

		self::assertIsArray( $decoded );

		return $decoded;
	}

	/**
	 * Runs the CLI with the fixture sources and the fixture root, plus extra arguments.
	 *
	 * @param string $extra Extra arguments.
	 * @return array{int,string} Exit status and combined output.
	 */
	private function refresh( string $extra ): array {
		return $this->invoke(
			'--tor=' . \escapeshellarg( $this->dir . '/tor.txt' )
				. ' --mailchecker=' . \escapeshellarg( $this->dir . '/mc.txt' )
				. ' --root=' . \escapeshellarg( $this->datasets )
				. ' ' . $extra
		);
	}

	/**
	 * Runs the CLI.
	 *
	 * @param string $arguments Arguments after the script name.
	 * @return array{int,string} Exit status and combined output.
	 */
	private function invoke( string $arguments ): array {
		$output = array();
		$status = 0;

		\exec(
			\escapeshellarg( PHP_BINARY ) . ' ' . \escapeshellarg( ANTISPAM_ROOT . '/bin/refresh-datasets.php' ) . ' ' . $arguments . ' 2>&1',
			$output,
			$status
		);

		return array( $status, \implode( "\n", $output ) );
	}
}
