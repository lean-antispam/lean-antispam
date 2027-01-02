<?php
/**
 * Whether the paid add-on is present in this checkout (ADR-116: two repositories).
 *
 * The add-on used to be a `pro/` directory next to `src/`. When it lives in its own private
 * repository, the public tree has no `pro/` at all — and the unit/arch/contract suites still have to
 * be runnable there. So each test class that needs an add-on class is skipped, not failed, when the
 * add-on is missing; everything else runs unchanged.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Resolves the add-on directory and decides which tests cannot run without it.
 */
final class AddonPresence {

	/**
	 * Environment variable naming the add-on checkout (the private repository's root).
	 */
	public const ENV = 'ANTISPAM_PRO_DIR';

	/**
	 * The add-on directory, or null when it is not in this tree.
	 *
	 * `ANTISPAM_PRO_DIR` wins; without it, `<root>/pro` is used when it actually holds an autoloader,
	 * so the private monorepo checkout keeps running the full suite with no environment at all.
	 *
	 * @param string $root Repository root (the free plugin's tree).
	 * @return string|null
	 */
	public static function resolve( string $root ): ?string {
		// `ANTISPAM_NO_PRO=1` simulates the catalog build: the add-on is present in the tree but must
		// be invisible, exactly as it is in the Free artefact (ADR-083). `composer ci:free` uses it.
		if ( \in_array( \strtolower( (string) \getenv( 'ANTISPAM_NO_PRO' ) ), array( '1', 'true', 'on' ), true ) ) {
			return null;
		}

		$candidates = array();
		$configured = \getenv( self::ENV );

		if ( \is_string( $configured ) && '' !== \trim( $configured ) ) {
			$candidates[] = \rtrim( \trim( $configured ), '/' );
		}

		$candidates[] = $root . '/pro';

		foreach ( $candidates as $candidate ) {
			if ( \is_readable( $candidate . '/autoload.php' ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Whether the add-on was loaded for this run.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return \defined( 'ANTISPAM_PRO_DIR' );
	}

	/**
	 * Skips a test class whose file needs the add-on when the add-on is not loaded.
	 *
	 * The file is inspected rather than the class: a `use AntiSpam\Pro\…` statement alone is enough to
	 * make the test meaningless here, and reflection cannot see a class that was never autoloaded.
	 *
	 * @param TestCase $test Test case instance.
	 * @return void
	 */
	public static function skipIfMissing( TestCase $test ): void {
		if ( self::available() ) {
			return;
		}

		$file = ( new \ReflectionClass( $test ) )->getFileName();

		if ( false === $file ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a source file from disk, not a remote URL.
		$source = (string) \file_get_contents( $file );

		if ( \str_contains( $source, 'AntiSpam\\Pro' ) || \str_contains( $source, 'ANTISPAM_PRO_DIR' ) ) {
			$test::markTestSkipped(
				'the paid add-on is not present: set ' . self::ENV . ' to run the add-on suites (ADR-116)'
			);
		}
	}

	/**
	 * Skips a test class that drives a paid plan when no tariff table was declared.
	 *
	 * The tariff table is the add-on's: `EntitlementRegistry::rows()` is empty in the public tree, so
	 * `PlanMatrix` grants no feature and a test like "an Agency site enforces the owner's policy"
	 * fails for a reason that says nothing about the code under test. Markers are the same two the
	 * paid gate is built from — `PlanMatrix` itself and a paid `Plan` case.
	 *
	 * @param TestCase $test Test case instance.
	 * @return void
	 */
	public static function skipWithoutPlanRows( TestCase $test ): void {
		if ( self::available() || array() !== \AntiSpam\Core\Support\EntitlementRegistry::rows() ) {
			return;
		}

		$file = ( new \ReflectionClass( $test ) )->getFileName();

		if ( false === $file ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a source file from disk, not a remote URL.
		$source = (string) \file_get_contents( $file );

		$paid = \str_contains( $source, 'PlanMatrix' )
			|| 1 === \preg_match( '/Plan::(Agency|Studio|Solo)\b/', $source );

		if ( $paid ) {
			$test::markTestSkipped(
				'no tariff table is declared: the paid plans come from the add-on (ADR-116)'
			);
		}
	}
}
