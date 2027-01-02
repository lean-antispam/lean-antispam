<?php
/**
 * T1.9 — Port signatures are a public API: changes must be an explicit, reviewed diff.
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Port signatures are a public API, so changes must show up as an explicit diff.
 *
 * Regenerate deliberately after an approved API change:
 * ANTISPAM_WRITE_SNAPSHOT=1 vendor/bin/phpunit --filter ContractsSnapshotTest
 */
final class ContractsSnapshotTest extends TestCase {

	/**
	 * Compares the current port signatures against tests/Arch/contracts.snapshot.json.
	 *
	 * @return void
	 */
	public function test_port_signatures_match_the_committed_snapshot(): void {
		$current = $this->snapshot();
		$path    = ANTISPAM_TESTS_DIR . '/Arch/contracts.snapshot.json';

		if ( '1' === \getenv( 'ANTISPAM_WRITE_SNAPSHOT' ) ) {
			$encoded = \json_encode( $current, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES );

			self::assertIsString( $encoded );
			$written = \file_put_contents( $path, $encoded . "\n" );

			self::assertNotFalse( $written, 'Cannot rewrite ' . SourceScanner::relativePath( $path ) . '.' );

			return;
		}

		self::assertFileExists( $path, 'Commit tests/Arch/contracts.snapshot.json (ADR-013).' );

		$raw = SourceScanner::read( $path );
		// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- PHPStan type annotation, not a docblock.
		/** @var array<string, list<string>>|null $expected */
		$expected = \json_decode( $raw, true );

		self::assertIsArray( $expected, 'contracts.snapshot.json must contain a JSON object.' );

		self::assertSame(
			$expected,
			$current,
			"Port signatures changed. If this is intentional: bump the version, add an ADR in docs/DECISIONS.md, then run\n"
			. 'ANTISPAM_WRITE_SNAPSHOT=1 vendor/bin/phpunit --filter ContractsSnapshotTest'
		);
	}

	/**
	 * Builds a name → signatures map for every port.
	 *
	 * @return array<string, list<string>>
	 */
	private function snapshot(): array {
		$snapshot = array();

		foreach ( SourceScanner::phpFiles( 'src/Core/Contract' ) as $file ) {
			$code = SourceScanner::read( $file );
			$name = SourceScanner::primaryClassName( $code );

			if ( '' === $name ) {
				continue;
			}

			$snapshot[ $name ] = SourceScanner::methodSignatures( $code );
		}

		\ksort( $snapshot );

		return $snapshot;
	}
}
