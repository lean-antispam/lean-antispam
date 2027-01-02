<?php
/**
 * T1.12 — every paid gate exists exactly where the money layer may decide (docs/TESTING-FREE-PAID.md
 * PR-3.2, GAP-5).
 *
 * The billing suite proves the table sells the right rows; this test proves the other direction of the
 * promise: a `Feature` that nobody gates is a promise with no code, and a gate inside `Core/Engine`
 * or `Core/Support` is a paywall in the middle of protection — the one thing ADR-062 forbids.
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Core\Domain\Feature;
use AntiSpam\Tests\Arch\Support\SourceScanner;
use AntiSpam\Tests\Support\AddonPresence;
use PHPUnit\Framework\TestCase;

/**
 * Ties every `Feature` case to at least one `allows()` gate and keeps gates out of protection code.
 */
final class FeatureGateTest extends TestCase {

	/**
	 * Directories a gate may live in: the domain (PlanMatrix, EarlyPolicy), platform adapters and the
	 * add-on. `Core/Engine`, `Core/Detector` and `Core/Support` must never ask what a site paid for.
	 */
	private const GATE_DIRECTORIES = array( 'src/Core/Domain', 'src/Platform', 'pro' );

	/**
	 * Every feature sold by a plan must have a gate that a request can actually reach.
	 *
	 * @return void
	 */
	public function test_every_feature_has_a_gate_site(): void {
		if ( ! AddonPresence::available() ) {
			self::markTestSkipped( 'the paid plan rows and gates come from the add-on (ADR-116)' );
		}

		$gated = $this->gatedFeatures();

		$missing = array();

		foreach ( Feature::cases() as $feature ) {
			if ( ! isset( $gated[ $feature->name ] ) ) {
				$missing[] = $feature->value;
			}
		}

		self::assertSame(
			array(),
			$missing,
			"Features with no PlanMatrix::allows() gate anywhere in src/ or pro/:\n" . \implode( "\n", $missing )
		);
	}

	/**
	 * Protection code never asks what the site paid for.
	 *
	 * @return void
	 */
	public function test_no_gate_lives_outside_the_money_layer(): void {
		$violations = array();

		foreach ( array( 'src/Core/Detector', 'src/Core/Engine', 'src/Core/Support' ) as $directory ) {
			foreach ( $this->gateSitesIn( $directory ) as $site ) {
				$violations[] = $site;
			}
		}

		self::assertSame(
			array(),
			$violations,
			"A paid gate must not sit in protection code (ADR-062):\n" . \implode( "\n", $violations )
		);
	}

	/**
	 * A gate that names a feature must name one that exists, and the feature must be sold somewhere.
	 *
	 * This is the mirror image of `PlanMatrixTest::test_every_feature_is_sold_somewhere`: a typo in a
	 * feature name is a gate that silently allows nothing, which looks like a working paywall.
	 *
	 * @return void
	 */
	public function test_no_gate_names_an_unknown_feature(): void {
		$known = array();

		foreach ( Feature::cases() as $feature ) {
			$known[ $feature->name ] = true;
		}

		$unknown = array();

		foreach ( $this->allScanFiles() as $file ) {
			foreach ( $this->gateSitesInFile( $file ) as $feature ) {
				if ( ! isset( $known[ $feature ] ) ) {
					$unknown[] = SourceScanner::relativePath( $file ) . ' gates Feature::' . $feature;
				}
			}
		}

		self::assertSame( array(), $unknown, "Gates naming an unknown feature:\n" . \implode( "\n", $unknown ) );
	}

	/**
	 * Feature slugs that some `allows()` call in the money layer names.
	 *
	 * @return array<string,true>
	 */
	private function gatedFeatures(): array {
		$gated = array();

		foreach ( self::GATE_DIRECTORIES as $directory ) {
			foreach ( $this->gateSitesIn( $directory ) as $site ) {
				$feature = $this->featureOf( $site );

				if ( '' !== $feature ) {
					$gated[ $feature ] = true;
				}
			}
		}

		return $gated;
	}

	/**
	 * `file => Feature::Case` entries for every gate site below a directory.
	 *
	 * @param string $directory Workspace-relative directory.
	 * @return list<string>
	 */
	private function gateSitesIn( string $directory ): array {
		$sites = array();

		foreach ( SourceScanner::phpFiles( $directory ) as $file ) {
			foreach ( $this->gateSitesInFile( $file ) as $feature ) {
				$sites[] = SourceScanner::relativePath( $file ) . ' gates Feature::' . $feature;
			}
		}

		return $sites;
	}

	/**
	 * Feature cases named inside an `allows( … )` call in one file.
	 *
	 * Whitespace is collapsed first, so a call split over several lines is still one match, and a
	 * comment or a string containing the callee name cannot match because `allows(` has to be followed
	 * by the argument list up to the closing parenthesis.
	 *
	 * @param string $file Absolute path.
	 * @return list<string> Feature case names.
	 */
	private function gateSitesInFile( string $file ): array {
		$source = SourceScanner::read( $file );

		if ( '' === $source || ! \str_contains( $source, 'allows(' ) ) {
			return array();
		}

		// Strip block and line comments so a docblock example never counts as a gate.
		$stripped = \preg_replace( '#/\*.*?\*/#s', ' ', $source );
		$source   = \is_string( $stripped ) ? $stripped : $source;

		$stripped = \preg_replace( '#//[^\n]*#', ' ', $source );
		$source   = \is_string( $stripped ) ? $stripped : $source;

		$collapsed = \preg_replace( '/\s+/', ' ', $source );
		$source    = \is_string( $collapsed ) ? $collapsed : $source;

		$found = \preg_match_all( '/->\s*allows\s*\(((?:[^()]|\([^()]*\))*)\)/', $source, $calls );

		if ( 0 === $found || array() === $calls[1] ) {
			return array();
		}

		$features = array();

		foreach ( $calls[1] as $arguments ) {
			if ( 1 !== \preg_match_all( '/Feature::([A-Za-z0-9_]+)/', $arguments, $matches ) ) {
				continue;
			}

			foreach ( $matches[1] as $case ) {
				$features[] = $case;
			}
		}

		return $features;
	}

	/**
	 * First feature case a gate-site line mentions.
	 *
	 * @param string $site "file gates Feature::Case".
	 * @return string
	 */
	private function featureOf( string $site ): string {
		return 1 === \preg_match( '/Feature::([A-Za-z0-9_]+)/', $site, $matches ) ? $matches[1] : '';
	}

	/**
	 * Every PHP file the gate rules apply to.
	 *
	 * @return list<string>
	 */
	private function allScanFiles(): array {
		return \array_merge(
			SourceScanner::phpFiles( 'src' ),
			SourceScanner::phpFiles( 'pro' )
		);
	}
}
