<?php
/**
 * T1.3 — Every port is classified, and every adapter implements what it owes (ADR-028).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * A new port fails this test until someone decides who implements it — nothing is forgotten silently.
 */
final class ContractImplementationTest extends TestCase {

	/**
	 * Ports each platform adapter must implement itself (they touch platform APIs).
	 *
	 * @var list<string>
	 */
	private const ADAPTER_REQUIRED = array(
		'SettingsRepositoryInterface',
		'EventDispatcherInterface',
		'TranslatorInterface',
		'RateLimiterInterface',
		'SuppressionStoreInterface',
		'MigrationInterface',
		'ReputationProviderInterface',
		'TelemetryInterface',
		// Bulk cleanup reads the site's own history (P7.3): every platform either has history or says
		// it has none, and only the adapter knows which tables exist.
		'HistorySourceInterface',
		// The email domain signal needs DNS (P7.4): asking is platform work, and a platform that will
		// not ask still has to say so rather than silently inheriting somebody else's resolver (ADR-103).
		'DnsResolverInterface',
	);

	/**
	 * Ports the add-on plugin implements instead of the platform adapter (ADR-084).
	 *
	 * A catalog build ships no licence provider at all: requiring one under `src/Platform/WordPress`
	 * would demand exactly the dead, unlockable code Guideline 5 is about. The port still has one
	 * owner, which is what this test guards — but the owner is `pro/`.
	 *
	 * @var list<string>
	 */
	private const ADDON_PROVIDED = array(
		'LicenseProviderInterface',
		// The site's own lists are the add-on's feature: a catalog build ships no table, no screen and
		// no store, so it owes no implementation of the port (ADR-085).
		'CustomListInterface',
		// The strike ledger reads the site's own decision log, and both detectors that use it are the
		// add-on's paid features (ADR-094): a catalog build ships `NullStrikeLedger` and sells nothing.
		'StrikeLedgerInterface',
		// Proof-of-work is the add-on's feature too (ADR-088): the guards take `null` in a catalog build.
		'ChallengeVerifierInterface',
	);

	/**
	 * Ports implemented once for every platform (Core or Shared infrastructure).
	 *
	 * @var list<string>
	 */
	private const PLATFORM_AGNOSTIC = array(
		'DetectorInterface',
		'PipelineInterface',
		'CacheInterface',
		'DatasetProviderInterface',
		'RandomInterface',
	);

	/**
	 * Ports with a scheduled owner: S4 (persistence, reputation) or S5 (GDPR tooling). Licensing left
	 * this list once both adapters implemented it (ADR-062).
	 *
	 * @var array<string,string>
	 */
	private const DEFERRED = array(
		'PrivacyExporterInterface' => 'S5',
		'PrivacyEraserInterface'   => 'S5',
	);

	/**
	 * Every port must be classified exactly once.
	 *
	 * @return void
	 */
	public function test_every_port_is_classified(): void {
		$ports = $this->portNames();

		if ( array() === $ports ) {
			self::markTestSkipped( 'src/Core/Contract is empty — ports land in stage S1.' );
		}

		$classified = \array_merge( self::ADAPTER_REQUIRED, self::ADDON_PROVIDED, self::PLATFORM_AGNOSTIC, \array_keys( self::DEFERRED ) );
		$duplicates = \array_diff_assoc( $classified, \array_unique( $classified ) );

		self::assertSame( array(), $duplicates, 'A port is classified in more than one bucket.' );

		foreach ( $ports as $port ) {
			self::assertContains(
				$port,
				$classified,
				\sprintf( 'Port %s is not classified: decide whether adapters implement it, Shared owns it, or defer it to a stage.', $port )
			);
		}

		foreach ( $classified as $listed ) {
			self::assertContains( $listed, $ports, \sprintf( 'Classified port %s no longer exists in src/Core/Contract.', $listed ) );
		}
	}

	/**
	 * Adapter-required ports are implemented by every adapter under src/Platform.
	 *
	 * @return void
	 */
	public function test_adapter_required_ports_are_implemented(): void {
		$platformFiles = SourceScanner::phpFiles( 'src/Platform' );

		if ( array() === $platformFiles ) {
			self::markTestSkipped( 'src/Platform is empty — the first adapter lands in stage S3.' );
		}

		$byPlatform = $this->groupByPlatform( $platformFiles );
		$violations = array();

		foreach ( $byPlatform as $platform => $files ) {
			foreach ( self::ADAPTER_REQUIRED as $port ) {
				if ( ! $this->platformImplements( $files, $port ) ) {
					$violations[] = \sprintf( '%s: port %s has no implementation', $platform, $port );
				}
			}
		}

		self::assertSame( array(), $violations, "Every adapter owes these ports:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * The ports the add-on took over are implemented there, and not in the WordPress adapter.
	 *
	 * The standalone adapter keeps its own provider: it is a platform of its own, not half of a pair.
	 *
	 * @return void
	 */
	public function test_the_addon_implements_the_ports_it_took_over(): void {
		if ( ! \AntiSpam\Tests\Support\AddonPresence::available() || ! \is_dir( SourceScanner::projectRoot() . '/pro/src' ) ) {
			self::markTestSkipped( 'The paid add-on is not present in this checkout (ADR-116).' );
		}

		$addonFiles = SourceScanner::phpFiles( 'pro/src' );

		self::assertNotSame( array(), $addonFiles, 'pro/src must exist: it is where the paid half lives (ADR-084).' );

		$violations = array();

		foreach ( self::ADDON_PROVIDED as $port ) {
			if ( ! $this->platformImplements( $addonFiles, $port ) ) {
				$violations[] = \sprintf( 'pro/src implements no %s', $port );
			}

			if ( $this->platformImplements( SourceScanner::phpFiles( 'src/Platform/WordPress' ), $port ) ) {
				$violations[] = \sprintf( 'src/Platform/WordPress still implements %s — that is the add-on\'s job (ADR-084)', $port );
			}
		}

		self::assertSame( array(), $violations, \implode( "\n", $violations ) );
	}

	/**
	 * Interface names declared in src/Core/Contract.
	 *
	 * @return list<string>
	 */
	private function portNames(): array {
		$ports = array();

		foreach ( SourceScanner::phpFiles( 'src/Core/Contract' ) as $file ) {
			$name = SourceScanner::primaryClassName( SourceScanner::read( $file ) );

			if ( '' !== $name ) {
				$ports[] = $name;
			}
		}

		\sort( $ports );

		return $ports;
	}

	/**
	 * Groups platform files by adapter name.
	 *
	 * @param list<string> $files Absolute paths.
	 * @return array<string, list<string>>
	 */
	private function groupByPlatform( array $files ): array {
		$grouped = array();

		foreach ( $files as $file ) {
			$parts = \explode( '/', SourceScanner::relativePath( $file ) );
			$name  = $parts[2] ?? '';

			if ( '' === $name ) {
				continue;
			}

			$grouped[ $name ][] = $file;
		}

		return $grouped;
	}

	/**
	 * Whether any file of the platform declares `implements|extends <Port>`.
	 *
	 * @param list<string> $files Absolute paths of one adapter.
	 * @param string       $portName Short interface name.
	 * @return bool
	 */
	private function platformImplements( array $files, string $portName ): bool {
		$pattern = '/(implements|extends)[^{;]*\b' . \preg_quote( $portName, '/' ) . '\b/';

		foreach ( $files as $file ) {
			if ( 1 === \preg_match( $pattern, SourceScanner::codeWithoutComments( SourceScanner::read( $file ) ) ) ) {
				return true;
			}
		}

		return false;
	}
}
