<?php
/**
 * Bootstrap for non-WordPress hosts: the same Core, wired through the ports, no platform globals.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Contract\EventDispatcherInterface;
use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Contract\MigrationInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Core\Contract\TelemetryInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Detector\DisposableEmailDetector;
use AntiSpam\Core\Detector\EmailDomainDetector;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Detector\TorExitDetector;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Engine\DetectorRegistry;
use AntiSpam\Core\Engine\RateLimitedPipeline;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Support\Container;
use AntiSpam\Core\Support\NullLicenseProvider;
use AntiSpam\Platform\Standalone\Adapter\StandaloneDnsResolver;
use AntiSpam\Platform\Standalone\Adapter\StandaloneEventDispatcher;
use AntiSpam\Platform\Standalone\Adapter\StandaloneLicenseProvider;
use AntiSpam\Platform\Standalone\Adapter\StandaloneMigration;
use AntiSpam\Platform\Standalone\Adapter\StandaloneRateLimiter;
use AntiSpam\Platform\Standalone\Adapter\StandaloneReputationProvider;
use AntiSpam\Platform\Standalone\Adapter\StandaloneSettingsRepository;
use AntiSpam\Platform\Standalone\Adapter\StandaloneSuppressionStore;
use AntiSpam\Platform\Standalone\Adapter\StandaloneTelemetry;
use AntiSpam\Platform\Standalone\Adapter\StandaloneTranslator;
use AntiSpam\Shared\InMemoryCache;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Shared\JsonRevocationList;
use AntiSpam\Shared\SignedLicenseKey;
use AntiSpam\Shared\SystemClock;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * `StandaloneBootstrap::create()` is the whole integration surface for a non-WordPress host: it
 * builds the same detector set the plugin uses, over the same `Pipeline`, and hands back a PSR-11
 * container with every port bound. Nothing here reaches for a superglobal, a constant or a global
 * function, so the caller decides where settings live and what the cache is.
 */
final class StandaloneBootstrap {

	/**
	 * Use create().
	 *
	 * @param Container                 $container Bound ports.
	 * @param PipelineInterface         $pipeline Detector set with the rate-limit decorator.
	 * @param StandaloneEventDispatcher $events Event buffer for diagnostics.
	 */
	private function __construct(
		private readonly Container $container,
		private readonly PipelineInterface $pipeline,
		private readonly StandaloneEventDispatcher $events
	) {
	}

	/**
	 * Wires the standalone adapter.
	 *
	 * @param string                    $salt             Required: subject and limiter keys are hashed with it.
	 * @param string                    $settingsPath     Path of the JSON settings file.
	 * @param CacheInterface|null       $cache            Shared storage for buckets and suppressions.
	 * @param LoggerInterface|null      $logger           Optional PSR-3 sink for events.
	 * @param array<string,string>      $translations     Key => template overrides.
	 * @param string|null               $licenseKey       Vendor-signed key from the host's configuration.
	 * @param string|null               $licensePublicKey Vendor Ed25519 public key, base64url.
	 * @param DnsResolverInterface|null $dnsResolver      Mail-domain resolver; default resolves nothing.
	 * @return self
	 *
	 * @throws InvalidArgumentException When the salt is empty.
	 */
	public static function create(
		string $salt,
		string $settingsPath,
		?CacheInterface $cache = null,
		?LoggerInterface $logger = null,
		array $translations = array(),
		?string $licenseKey = null,
		?string $licensePublicKey = null,
		?DnsResolverInterface $dnsResolver = null
	): self {
		if ( '' === \trim( $salt ) ) {
			throw new InvalidArgumentException( 'Standalone bootstrap needs a non-empty salt: every stored and rate-limited subject is hashed with it.' );
		}

		$clock        = new SystemClock();
		$cache      ??= new InMemoryCache( $clock );
		$events       = new StandaloneEventDispatcher( $logger );
		$settings     = new StandaloneSettingsRepository( $settingsPath );
		$limiter      = new StandaloneRateLimiter( $cache, $clock );
		$suppressions = new StandaloneSuppressionStore( $cache, $clock, $salt );
		$datasets     = new JsonDatasetProvider( self::datasetFiles(), self::manifestPath() );
		$dns          = $dnsResolver ?? new StandaloneDnsResolver();
		$license      = \is_string( $licensePublicKey ) && '' !== \trim( $licensePublicKey )
			? new StandaloneLicenseProvider(
				new SignedLicenseKey(
					$clock,
					\trim( $licensePublicKey ),
					( new JsonRevocationList( self::revocationPath(), $clock ) )->load()
				),
				$licenseKey
			)
			: new NullLicenseProvider();

		$registry = new DetectorRegistry(
			array(
				new HoneypotDetector(),
				new TimeTrapDetector(),
				new DisposableEmailDetector( $datasets ),
				new EmailDomainDetector( $dns, $datasets ),
				new TorExitDetector( $datasets ),
				new KeywordDetector(),
			),
			array(),
			$events
		);

		$pipeline = new RateLimitedPipeline(
			$registry->pipeline( self::policy( $settings, $events ) ),
			$limiter,
			new RateLimitPolicy( 5, 600 )
		);

		$container = new Container();
		$container->singleton( ClockInterface::class, static fn (): ClockInterface => $clock );
		$container->singleton( CacheInterface::class, static fn (): CacheInterface => $cache );
		$container->singleton( SettingsRepositoryInterface::class, static fn (): SettingsRepositoryInterface => $settings );
		$container->singleton( EventDispatcherInterface::class, static fn (): EventDispatcherInterface => $events );
		$container->singleton( RateLimiterInterface::class, static fn (): RateLimiterInterface => $limiter );
		$container->singleton( SuppressionStoreInterface::class, static fn (): SuppressionStoreInterface => $suppressions );
		$container->singleton( TranslatorInterface::class, static fn (): TranslatorInterface => new StandaloneTranslator( $translations ) );
		$container->singleton( ReputationProviderInterface::class, static fn (): ReputationProviderInterface => new StandaloneReputationProvider() );
		$container->singleton( TelemetryInterface::class, static fn (): TelemetryInterface => new StandaloneTelemetry() );
		$container->singleton( LicenseProviderInterface::class, static fn (): LicenseProviderInterface => $license );
		$container->singleton( MigrationInterface::class, static fn (): MigrationInterface => new StandaloneMigration() );
		$container->singleton( DnsResolverInterface::class, static fn (): DnsResolverInterface => $dns );
		$container->singleton( PipelineInterface::class, static fn (): PipelineInterface => $pipeline );

		return new self( $container, $pipeline, $events );
	}

	/**
	 * PSR-11 container with every port bound.
	 *
	 * @return Container
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Scorer the host should call for every submission.
	 *
	 * @return PipelineInterface
	 */
	public function pipeline(): PipelineInterface {
		return $this->pipeline;
	}

	/**
	 * Names of the events dispatched while wiring — a host can assert on them after a submission.
	 *
	 * @return list<string>
	 */
	public function eventNames(): array {
		return $this->events->names();
	}

	/**
	 * Dataset files shipped with the package.
	 *
	 * @return array<string,string>
	 */
	private static function datasetFiles(): array {
		$dir = \dirname( __DIR__, 3 );

		return array(
			'disposable-domains' => $dir . '/datasets/disposable-domains.json',
			'tor-exit-nodes'     => $dir . '/datasets/tor-exit-nodes.json',
		);
	}

	/**
	 * Bundled list of refunded licence ids (ADR-065).
	 *
	 * @return string
	 */
	private static function revocationPath(): string {
		return \dirname( __DIR__, 3 ) . '/datasets/revoked-licenses.json';
	}

	/**
	 * Manifest describing the bundled datasets.
	 *
	 * @return string
	 */
	private static function manifestPath(): string {
		return \dirname( __DIR__, 3 ) . '/datasets/manifest.json';
	}

	/**
	 * Decision policy from settings, falling back to safe defaults if the stored values are invalid.
	 *
	 * @param SettingsRepositoryInterface $settings Settings port.
	 * @param EventDispatcherInterface    $events Telemetry.
	 * @return DecisionPolicy
	 */
	private static function policy( SettingsRepositoryInterface $settings, EventDispatcherInterface $events ): DecisionPolicy {
		try {
			return new DecisionPolicy(
				$settings->get( SettingKey::ThresholdBlock )->asInt(),
				$settings->get( SettingKey::ThresholdReview )->asInt(),
				$settings->get( SettingKey::ThresholdChallenge )->asInt(),
				$settings->get( SettingKey::DryRun )->asBool()
			);
		} catch ( InvalidArgumentException $exception ) {
			$events->dispatch( 'settings.invalid_thresholds', array( 'detail' => $exception->getMessage() ) );

			return DecisionPolicy::defaults();
		}
	}
}
