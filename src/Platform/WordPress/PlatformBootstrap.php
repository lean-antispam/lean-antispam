<?php
/**
 * Wires Core to WordPress: the only place that constructs platform objects.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress;

use AntiSpam\Core\Contract\ChallengeVerifierInterface;
use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Contract\EventDispatcherInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Detector\DisposableEmailDetector;
use AntiSpam\Core\Detector\EmailDomainDetector;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Detector\TorExitDetector;
use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Engine\AutoApproval;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Engine\DetectorRegistry;
use AntiSpam\Core\Engine\EarlyFlood;
use AntiSpam\Core\Engine\EarlyLayer;
use AntiSpam\Core\Engine\HistoryScanner;
use AntiSpam\Core\Engine\AllowListPipeline;
use AntiSpam\Core\Engine\RateLimitedPipeline;
use AntiSpam\Core\Engine\ReputationPipeline;
use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Support\BreakerReputationProvider;
use AntiSpam\Core\Support\CachingReputationProvider;
use AntiSpam\Core\Support\CircuitBreaker;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Core\Support\NullCustomList;
use AntiSpam\Core\Support\NullReputationProvider;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Platform\WordPress\Adapter\WpArtifactCache;
use AntiSpam\Platform\WordPress\Adapter\WpCache;
use AntiSpam\Platform\WordPress\Adapter\WpReputationProvider;
use AntiSpam\Platform\WordPress\Adapter\WpDatasetStamp;
use AntiSpam\Platform\WordPress\Adapter\WpAuthorHistory;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Cli\AntispamCommand;
use AntiSpam\Platform\WordPress\Cli\WpCliOutput;
use AntiSpam\Platform\WordPress\Cli\WpPolicyImporter;
use AntiSpam\Platform\WordPress\Cli\WpPolicyLists;
use AntiSpam\Platform\WordPress\Cli\WpSiteFacts;
use AntiSpam\Platform\WordPress\Adapter\WpEventDispatcher;
use AntiSpam\Platform\WordPress\Adapter\WpHistorySource;
use AntiSpam\Platform\WordPress\Adapter\WpScanCandidateStore;
use AntiSpam\Platform\WordPress\Adapter\WpScanSession;
use AntiSpam\Platform\WordPress\Adapter\WpDatasetFetcher;
use AntiSpam\Platform\WordPress\Adapter\WpDnsResolver;
use AntiSpam\Platform\WordPress\Adapter\WpEarlyStats;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpPrivacyEraser;
use AntiSpam\Platform\WordPress\Adapter\WpPrivacyExporter;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpDataFacts;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\AdminSkin;
use AntiSpam\Platform\WordPress\Admin\BackupHandler;
use AntiSpam\Platform\WordPress\Admin\DataHandler;
use AntiSpam\Platform\WordPress\Admin\DecisionLogPage;
use AntiSpam\Platform\WordPress\Admin\HistoryScanPage;
use AntiSpam\Platform\WordPress\Admin\ScanHandler;
use AntiSpam\Platform\WordPress\Admin\StatusPage;
use AntiSpam\Platform\WordPress\Admin\UpgradeDismissHandler;
use AntiSpam\Platform\WordPress\Admin\UpgradeNotice;
use AntiSpam\Platform\WordPress\Admin\StatusSection;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Platform\WordPress\Rest\RestController;
use AntiSpam\Platform\WordPress\Hook\CommentGuard;
use AntiSpam\Platform\WordPress\Hook\ContactForm7Guard;
use AntiSpam\Platform\WordPress\Hook\EarlyRequestGuard;
use AntiSpam\Platform\WordPress\Hook\ElementorFormsGuard;
use AntiSpam\Platform\WordPress\Hook\FluentFormsGuard;
use AntiSpam\Platform\WordPress\Hook\GravityFormsGuard;
use AntiSpam\Platform\WordPress\Hook\LoginGuard;
use AntiSpam\Platform\WordPress\Hook\LostPasswordGuard;
use AntiSpam\Platform\WordPress\Hook\OwnFormGuard;
use AntiSpam\Platform\WordPress\Hook\RegistrationGuard;
use AntiSpam\Platform\WordPress\Hook\WooCheckoutGuard;
use AntiSpam\Platform\WordPress\Hook\WooHposCompatibility;
use AntiSpam\Platform\WordPress\Hook\WpFormsGuard;
use AntiSpam\Core\Support\UrlGuard;
use AntiSpam\Platform\WordPress\Support\DatasetChannel;
use AntiSpam\Platform\WordPress\Support\LicenseLapse;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;
use AntiSpam\Platform\WordPress\Support\VendorKey;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Shared\PackedDatasetProvider;
use AntiSpam\Shared\SystemClock;
use InvalidArgumentException;

/**
 * Boot registers lifecycle hooks; register() attaches runtime hooks on `plugins_loaded`
 * so nothing depends on plugin load order (REASONIX.md §WordPress specifics).
 */
final class PlatformBootstrap {

	/**
	 * Plugin text domain (equals the slug).
	 */
	public const TEXT_DOMAIN = 'lean-antispam';

	/**
	 * Dataset ids and their files.
	 *
	 * Public because the add-on wires the same lists: which files ship, and where, is a fact of the
	 * package, not a secret of this class (ADR-088).
	 *
	 * @return array<string,string>
	 */
	public static function datasetFiles(): array {
		$dir = self::datasetsDir();

		return array(
			'disposable-domains' => $dir . '/disposable-domains.json',
			'tor-exit-nodes'     => $dir . '/tor-exit-nodes.json',
		);
	}

	/**
	 * Compiled artifacts per dataset id, or an empty array when this build ships none.
	 *
	 * `tor-exit-nodes` has no compiled form on purpose: 1 320 addresses load in 21 KB from JSON, and a
	 * second format there would be code to maintain for no measurable gain (ADR-090).
	 *
	 * @return array<string, array{bloom:string,idx:string}>
	 */
	public static function packedDatasets(): array {
		$dir = self::datasetsDir();

		return array(
			'disposable-domains' => array(
				'bloom' => $dir . '/disposable-domains.bloom',
				'idx'   => $dir . '/disposable-domains.idx',
			),
		);
	}

	/**
	 * The dataset port this build uses: compiled artifacts first, hash-pinned JSON underneath.
	 *
	 * One factory for the free plugin and the add-on, so an add-on can never read a different copy of
	 * the same lists than the pipeline decides with.
	 *
	 * @return \AntiSpam\Core\Contract\DatasetProviderInterface
	 */
	public static function datasets(): \AntiSpam\Core\Contract\DatasetProviderInterface {
		return new PackedDatasetProvider(
			self::packedDatasets(),
			new JsonDatasetProvider( self::datasetFiles(), self::manifestPath() ),
			self::manifestPath(),
			new WpDatasetStamp(),
			new WpArtifactCache()
		);
	}

	/**
	 * Absolute path of the datasets directory.
	 *
	 * @return string
	 */
	private static function datasetsDir(): string {
		$dir = \defined( 'ANTISPAM_DIR' ) ? ANTISPAM_DIR : \dirname( __DIR__, 3 );

		return $dir . '/datasets';
	}

	/**
	 * File names the update channel may replace — the lists that ship with the plugin.
	 *
	 * `revoked-licenses.json` is deliberately absent: revocations travel with a plugin release,
	 * because a channel that can pull a licence into "revoked" is a channel an attacker can aim at
	 * the customer (ADR-065).
	 *
	 * @return list<string>
	 */
	private static function updatableDatasets(): array {
		$names = array();

		foreach ( self::datasetFiles() as $path ) {
			$names[] = \basename( $path );
		}

		return $names;
	}

	/**
	 * Channel root from a constant; empty means "this build has no update server".
	 *
	 * @return string
	 */
	private static function datasetBaseUrl(): string {
		$configured = \defined( 'ANTISPAM_DATASET_BASE_URL' ) ? \constant( 'ANTISPAM_DATASET_BASE_URL' ) : '';

		return \is_string( $configured ) ? \trim( $configured ) : '';
	}

	/**
	 * What the update server learns about the site: the plugin version, nothing else.
	 *
	 * @return string
	 */
	private static function userAgent(): string {
		return 'Lean-AntiSpam/' . ( \defined( 'ANTISPAM_VERSION' ) ? \constant( 'ANTISPAM_VERSION' ) : '0' );
	}

	/**
	 * The only writer of dataset files — one factory, so the CLI and the channel act on the same files.
	 *
	 * @return DatasetUpdater
	 */
	public static function datasetUpdater(): DatasetUpdater {
		return new DatasetUpdater( self::datasetsDir(), self::manifestPath() );
	}

	/**
	 * The update channel wired to this install's settings and licence.
	 *
	 * @return DatasetChannel
	 */
	private static function datasetChannel(): DatasetChannel {
		$settings = new WpSettingsRepository();

		return new DatasetChannel(
			$settings,
			new WpDatasetFetcher( self::datasetBaseUrl(), $settings, new UrlGuard(), self::userAgent() ),
			self::datasetUpdater(),
			self::manifestPath()
		);
	}

	/**
	 * Attaches lifecycle hooks. Called once from the plugin entry file.
	 *
	 * @return void
	 */
	public static function boot(): void {
		$file = \defined( 'ANTISPAM_FILE' ) ? ANTISPAM_FILE : '';

		if ( '' !== $file ) {
			\register_activation_hook( $file, array( Installer::class, 'activate' ) );
			\register_deactivation_hook( $file, array( Installer::class, 'deactivate' ) );
		}

		// `wp antispam` (ADR-099). Registered whenever WP-CLI is present and never behind
		// `is_main_site()`: that gate would hide the command from `wp --url=subsite` and from `wp @all`,
		// which is the fleet case the command exists for.
		//
		// It waits for `plugins_loaded` (after the add-on's priority 1) because the command asks the
		// registry for the licence provider: capturing it while this file loads returned the empty
		// provider and printed plan=free on a site with a valid key (ADR-121). Later than the add-on,
		// never later than WP-CLI's own dispatch, which runs after every plugin has loaded.
		if ( \defined( 'WP_CLI' ) && \WP_CLI && \class_exists( 'WP_CLI' ) ) {
			\add_action( 'plugins_loaded', array( self::class, 'registerCli' ), 20, 0 );
		}

		\add_action( 'plugins_loaded', array( self::class, 'register' ), 10, 0 );
		// WooCommerce asks while it loads, so this listener cannot wait for `plugins_loaded`
		// (docs/PAID-NOTICES.md G13).
		WooHposCompatibility::register();
		\add_action( 'rest_api_init', array( self::class, 'registerRest' ) );
		\add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'registerPrivacyExporter' ) );
		\add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'registerPrivacyEraser' ) );
		\add_action( Cron::HOOK_DATASETS, array( self::class, 'refreshDatasets' ), 10, 0 );
		\add_action( Cron::HOOK_PURGE, array( self::class, 'purgeRetention' ), 10, 0 );
		// The day a paid plan is lost is written down once, so losing it costs no data
		// (docs/WP-UI-PLAN.md U3.1). Two triggers: the admin and the daily purge — whichever is first
		// records the lapse, and neither writes an option while the state is unchanged.
		\add_action( 'admin_init', array( self::class, 'syncLicenseLapse' ), 10, 0 );
	}

	/**
	 * Records or clears the moment a paid plan was lost, and writes nothing in the steady state.
	 *
	 * @return void
	 */
	public static function syncLicenseLapse(): void {
		( new LicenseLapse() )->sync();
	}

	/**
	 * Registers the CLI surface.
	 *
	 * The command is deliberately thin: it owns argument parsing and output, while the policy object,
	 * the importer and the log reader do the work — all of them are covered by unit tests, which a
	 * WP-CLI subprocess could not be.
	 *
	 * @return void
	 */
	public static function registerCli(): void {
		$clock  = new SystemClock();
		$salt   = \function_exists( 'wp_salt' ) ? \wp_salt( 'antispam' ) : 'salt';
		$lists  = new WpPolicyLists();
		$values = new WpSettingsRepository();

		\WP_CLI::add_command(
			'antispam',
			new AntispamCommand(
				$values,
				new WpDecisionLog( $clock, $salt ),
				new WpSiteFacts(),
				$lists,
				new WpPolicyImporter( $values, $lists ),
				// The add-on declares its provider at `plugins_loaded` priority 1 and this runs at 20,
				// so the registry answers with the site's real plan.
				EntitlementRegistry::provider(),
				$clock,
				new WpCliOutput(),
				self::scanSession( $clock ),
				new WpHistorySource(),
				new WpDnsResolver(),
				new WpEarlyStats( $values, $clock ),
				// `wp antispam dataset rollback <file>` — the rollback copy the updater keeps
				// (docs/WP-UI-PLAN.md U3.3).
				self::datasetUpdater()
			)
		);
	}

	/**
	 * Attaches runtime hooks: guards, settings screen.
	 *
	 * Translations are not loaded here: WordPress loads plugin translations itself for anything
	 * installed from WordPress.org, and the just-in-time loader (WP 6.8+) also covers local
	 * `.mo` files. `load_plugin_textdomain()` has been discouraged since WP 4.6.
	 *
	 * @return void
	 */
	public static function register(): void {
		Installer::maybeUpgrade();
		self::container()->attach();

		( new SettingsPage( new WpSettingsRepository(), new WpTranslator( self::TEXT_DOMAIN ) ) )->register();

		// One stylesheet on our own screens (ADR-243): registered before the pages so it is already
		// listening on `admin_enqueue_scripts` when a screen of ours is the one being rendered.
		( new AdminSkin() )->register();

		$salt = \function_exists( 'wp_salt' ) ? \wp_salt( 'antispam' ) : 'salt';

		$clock       = new SystemClock();
		$translator  = new WpTranslator( self::TEXT_DOMAIN );
		$entitlement = EntitlementRegistry::provider()->entitlement();

		( new DecisionLogPage( new WpDecisionLog( $clock, $salt ), $translator ) )->register();

		// The status panel above the settings form (P7.6): the same two read ports `wp antispam status`
		// uses, so the screen and the command can never disagree about the numbers.
		$status = new StatusSection(
			new WpDecisionLog( $clock, $salt ),
			new WpSiteFacts(),
			new WpSettingsRepository(),
			$translator,
			new WpEarlyStats( new WpSettingsRepository(), $clock )
		);

		$status->register();

		// The dashboard of U5: the same three blocks, the last twenty decisions, the tips that follow
		// from the numbers, and — behind one anchor — what is stored on the site plus the two buttons
		// that act on it (docs/WP-UI-PLAN.md U5, U3.4).
		( new StatusPage(
			$status,
			new WpDecisionLog( $clock, $salt ),
			new WpSettingsRepository(),
			new WpDataFacts( new WpSettingsRepository(), new WpSiteFacts(), self::datasetUpdater() ),
			$translator,
			new WpRequestReader(),
			new RetentionPolicy(),
			$entitlement
		) )->register();
		( new DataHandler( $translator ) )->register();
		// Backup and restore: the pair that makes the delete button above reversible (P5 of
		// docs/WP-UI-PLAN.md U3.3) — no feature gate, the owner's own data.
		( new BackupHandler( $translator, new WpRequestReader(), null, $clock, $entitlement ) )->register();

		// The free half of P7.3: read history that predates the plugin and list it with reasons. The
		// cleanup *actions* are the add-on's — it renders into `HistoryScanPage::ACTIONS_HOOK` — so a
		// catalog build never shows a button it cannot honour (ADR-075).
		$scan = self::scanSession( $clock );

		( new HistoryScanPage( $scan, new WpScanCandidateStore( $clock ), new WpHistorySource(), $translator ) )->register();
		( new ScanHandler( $scan, new WpRequestReader(), $translator ) )->register();

		// One informational line about the paid add-on, on our own settings screen and nowhere else
		// (ADR-238). It asks `Edition::hasPaidFeatures()`, so it disappears by itself in a build that
		// already ships the add-on — no Pro class is ever named here (ADR-084).
		( new UpgradeNotice( new WpDecisionLog( $clock, $salt ), $translator ) )->register();
		( new UpgradeDismissHandler( $translator ) )->register();
		// `SuppressHandler` is absent on purpose: the one-click allow-list entry and the aggregate view
		// are the add-on's (ADR-087), which registers its own admin-post route and row actions.
	}

	/**
	 * Registers the REST routes.
	 *
	 * @return void
	 */
	public static function registerRest(): void {
		$clock    = new SystemClock();
		$settings = new WpSettingsRepository();
		$events   = new WpEventDispatcher();
		$salt     = \function_exists( 'wp_salt' ) ? \wp_salt( 'antispam' ) : 'salt';

		$controller = new RestController(
			new WpDecisionLog( $clock, $salt ),
			new WpSuppressionStore( $clock, $salt ),
			new WpRateLimiter( $clock ),
			new WpTranslator( self::TEXT_DOMAIN )
		);

		unset( $settings, $events );
		$controller->register();
	}

	/**
	 * Registers the GDPR exporter.
	 *
	 * @param array<string,array<string,mixed>> $exporters Registered exporters.
	 * @return array<string,array<string,mixed>>
	 */
	public static function registerPrivacyExporter( array $exporters = array() ): array {
		$salt = \function_exists( 'wp_salt' ) ? \wp_salt( 'antispam' ) : 'salt';
		$er   = new WpPrivacyExporter( $salt );

		$exporters['antispam'] = array(
			'exporter_friendly_name' => \__( 'Lean-AntiSpam', 'lean-antispam' ),
			'callback'               => static fn ( string $email ): array => $er->export( $email ),
		);

		return $exporters;
	}

	/**
	 * Registers the GDPR eraser.
	 *
	 * @param array<string,array<string,mixed>> $erasers Registered erasers.
	 * @return array<string,array<string,mixed>>
	 */
	public static function registerPrivacyEraser( array $erasers = array() ): array {
		$salt = \function_exists( 'wp_salt' ) ? \wp_salt( 'antispam' ) : 'salt';
		$er   = new WpPrivacyEraser( $salt );

		$erasers['antispam'] = array(
			'eraser_friendly_name' => \__( 'Lean-AntiSpam', 'lean-antispam' ),
			'callback'             => static function ( string $email ) use ( $er ): array {
				$removed = $er->erase( $email );

				return array(
					'items_removed'  => $removed > 0,
					'items_retained' => false,
					'messages'       => array(),
					'done'           => true,
				);
			},
		);

		return $erasers;
	}

	/**
	 * Warms dataset caches (cron callback).
	 *
	 * @return void
	 */
	public static function refreshDatasets(): void {
		$clock = new SystemClock();
		$cron  = new Cron( $clock );

		$cron->run(
			Cron::HOOK_DATASETS,
			static function (): void {
				$channel = self::datasetChannel();

				// The lists run first, so the versions reported below are the ones now on disk.
				$files     = $channel->sync( self::updatableDatasets() );
				$revocated = $channel->syncRevocations( VendorKey::shipped() );

				// Paid freshness (ADR-114): the add-on hands its stored key over through a filter, so the
				// free plugin never learns what a licence is and a build without the add-on sends nothing.
				// The server checks the key; a copy with no valid key simply stops receiving updates.
				$licence = \apply_filters( 'antispam_licensed_dataset_key', '' );
				$fetch   = \is_string( $licence ) && '' !== \trim( $licence )
					? $channel->syncLicensed( $licence, self::updatableDatasets() )
					: array(
						'updated' => 0,
						'skipped' => 0,
						'failed'  => 0,
						'reason'  => 'licensed.no_key',
					);

				$provider = new JsonDatasetProvider( self::datasetFiles(), self::manifestPath() );
				$provider->version( DatasetId::fromString( 'tor-exit-nodes' ) );
				$provider->version( DatasetId::fromString( 'disposable-domains' ) );

				\do_action(
					'antispam_datasets_refreshed',
					array(
						'degraded'          => $provider->isDegraded(),
						'reason'            => $provider->failure()?->code(),
						'updated'           => $files['updated'],
						'skipped'           => $files['skipped'],
						'failed'            => $files['failed'],
						'channel'           => $files['reason'],
						'revocations'       => $revocated['status'],
						'revocation_reason' => $revocated['reason'],
						'licensed'          => $fetch['updated'],
						'licensed_reason'   => $fetch['reason'],
					)
				);
			}
		);
	}

	/**
	 * Cron callback: deletes rows older than the retention window (T14).
	 *
	 * @return void
	 */
	public static function purgeRetention(): void {
		$clock    = new SystemClock();
		$settings = new WpSettingsRepository();
		$cron     = new Cron( $clock );

		$cron->run(
			Cron::HOOK_PURGE,
			static function () use ( $clock, $settings ): void {
				// Record the lapse before pricing the ceiling: the purge is the one job that deletes, and
				// it must know that grace is open before it decides how much to keep (docs/WP-UI-PLAN.md U3.1).
				( new LicenseLapse() )->sync();

				// The ceiling follows the licence — through the add-on, which answers the filter — and a
				// lapsed plan keeps 30 days instead of failing (ADR-075, ADR-086).
				$days = ( new RetentionPolicy() )->days( $settings->get( SettingKey::RetentionDays )->asInt() );
				$salt = \function_exists( 'wp_salt' ) ? \wp_salt( 'antispam' ) : 'salt';

				$deleted  = ( new WpDecisionLog( $clock, $salt ) )->purgeOlderThan( $days );
				$deleted += ( new WpSuppressionStore( $clock, $salt ) )->purgeExpired( \max( 90, $days ) );
				// The review list is a working set, not an archive: it expires with the log (P7.3).
				$deleted += ( new WpScanCandidateStore( $clock ) )->purgeOlderThan( $days );
				// Counters live in the options table, so nothing else would ever sweep them (T14).
				$deleted += WpRateLimiter::purge();
				// The early layer's per-minute flush locks are options too; the ring itself trims on write.
				$deleted += WpEarlyStats::purgeLocks();

				\do_action( 'antispam_retention_purged', $deleted );
			}
		);
	}

	/**
	 * Absolute path of the dataset manifest.
	 *
	 * @return string
	 */
	public static function manifestPath(): string {
		$dir = \defined( 'ANTISPAM_DIR' ) ? ANTISPAM_DIR : \dirname( __DIR__, 3 );

		return $dir . '/datasets/manifest.json';
	}

	/**
	 * Builds the wired object graph and attaches every guard.
	 *
	 * @return self
	 */
	public static function container(): self {
		return new self();
	}

	/**
	 * Attaches guards (keeping the object graph local to this instance).
	 *
	 * @return void
	 */
	private function attach(): void {
		$clock    = new SystemClock();
		$events   = new WpEventDispatcher();
		$settings = new WpSettingsRepository();

		// The site's own lists and their detector are the add-on's (ADR-085): this build ships the inert
		// port implementation and asks for the real one, so a catalog install makes no query, matches no
		// pattern and cannot reach the table at all.
		$lists = \apply_filters( 'antispam_custom_list', null );
		$lists = $lists instanceof CustomListInterface ? $lists : new NullCustomList();

		$registry = new DetectorRegistry( self::detectors(), array(), $events );

		$limiter = new WpRateLimiter( $clock );
		$policy  = self::policy( $settings, $events );

		// Allow list first: an allowed client must not spend its rate budget or reach a detector.
		// Reputation sits between the budget and the detectors: only a submission the local score
		// already held for review reaches it (ADR-004, ADR-270).
		$pipeline = new AllowListPipeline(
			$lists,
			new RateLimitedPipeline(
				new ReputationPipeline(
					$registry->pipeline( $policy ),
					self::reputation( $settings, $clock ),
					$policy,
					self::failMode( $settings )
				),
				$limiter,
				new RateLimitPolicy( 5, 600 )
			)
		);
		$requests = new WpRequestFactory( $clock, self::trustedProxies() );
		$t        = new WpTranslator( self::TEXT_DOMAIN );
		$salt     = \function_exists( 'wp_salt' ) ? \wp_salt( 'antispam' ) : 'salt';
		$allow    = new WpSuppressionStore( $clock, $salt );
		$log      = new WpDecisionLog( $clock, $salt );

		// Proof-of-work is the add-on's (ADR-088): it registers its own hooks and hands the guards a
		// verifier through this filter. Without one the challenge tier stays exactly as decorative as it
		// was in 1.2, and no script is enqueued on any page (ADR-079). Order scoring (ADR-080) hooks the
		// same way — the add-on registers it, WooCommerce being absent simply means the hook never fires.
		$candidate = \apply_filters( 'antispam_challenge_verifier', null );
		$pow       = $candidate instanceof ChallengeVerifierInterface ? $candidate : null;

		$guards = array(
			new CommentGuard(
				$pipeline,
				$requests,
				$t,
				$events,
				$allow,
				$log,
				$pow,
				// People the site already approved twice do not wait for moderation (ADR-244): dry run
				// is the one switch that turns the rule off, because observing must not publish.
				new AutoApproval( $settings->get( SettingKey::DryRun )->asBool() ),
				new WpAuthorHistory()
			),
			new RegistrationGuard( $pipeline, $requests, $t, $events, $allow, $log, $pow ),
			new LostPasswordGuard( $pipeline, $requests, $t, $events, $allow, $log ),
			// Not a SubmissionGuard: wp-login.php has no content to score, only attempts to count (F3).
			new LoginGuard( $limiter, $requests, $t, $settings ),
			new WooCheckoutGuard( $pipeline, $requests, $t, $events, $allow, $log ),
			new ContactForm7Guard( $pipeline, $requests, $t, $events, $allow, $log ),
			new ElementorFormsGuard( $pipeline, $requests, $t, $events, $allow, $log ),
			new WpFormsGuard( $pipeline, $requests, $t, $events, $allow, $log ),
			new GravityFormsGuard( $pipeline, $requests, $t, $events, $allow, $log ),
			new FluentFormsGuard( $pipeline, $requests, $t, $events, $allow, $log ),
			// The documented `antispam_judge` filter: a site's own form gets the same decision (F-13).
			new OwnFormGuard( $pipeline, $requests, $t, $events, $allow, $log, $pow ),
		);

		// Hooks for inactive plugins are inert in WordPress, so registering all of them is
		// cheaper and less error-prone than feature-detecting each integration.
		foreach ( $guards as $guard ) {
			$guard->register();
		}

		// The early layer (P7.5, ADR-105/106): a listed address is refused on `init`, before the page is
		// built. It shares the pipeline's dataset provider, so the list a deny uses is the list the
		// scoring uses — one copy, one update channel.
		( new EarlyRequestGuard(
			new EarlyLayer( self::datasets(), $settings ),
			$events,
			new EarlyFlood( $limiter, $settings ),
			new WpRequestReader(),
			// Lazy on purpose: building the policy verifies the licence, and a page view must not pay for
			// a decision the layers never make (ADR-108).
			static fn (): EarlyPolicy => EarlyPolicy::forSite( $settings, new PlanMatrix(), EntitlementRegistry::provider()->entitlement() ),
			new WpEarlyStats( $settings, $clock )
		) )->register();
	}

	/**
	 * Reputation provider chain: lazy, cached and breaker-guarded, and absent until the site owner
	 * pastes a key (ADR-004: we never ship one and never proxy traffic).
	 *
	 * Without a key the null object answers, so the free plugin makes no outbound request at all —
	 * and a "not configured" answer is never counted as degradation (ADR-270).
	 *
	 * @param SettingsRepositoryInterface $settings Settings.
	 * @param \Psr\Clock\ClockInterface   $clock Time source.
	 * @return ReputationProviderInterface
	 */
	private static function reputation( SettingsRepositoryInterface $settings, \Psr\Clock\ClockInterface $clock ): ReputationProviderInterface {
		if ( '' === $settings->get( SettingKey::ReputationApiKey )->asString() ) {
			return new NullReputationProvider();
		}

		return new CachingReputationProvider(
			new BreakerReputationProvider(
				new WpReputationProvider( $settings, $clock ),
				new CircuitBreaker( $clock )
			),
			new WpCache(),
			\max( 1, $settings->get( SettingKey::ReputationTtl )->asInt() )
		);
	}

	/**
	 * Configured fail mode, or fail-open when the stored value is not one of the known cases.
	 *
	 * @param SettingsRepositoryInterface $settings Settings.
	 * @return FailMode
	 */
	private static function failMode( SettingsRepositoryInterface $settings ): FailMode {
		return FailMode::tryFrom( $settings->get( SettingKey::FailMode )->asString() ) ?? FailMode::FailOpen;
	}

	/**
	 * Trusted proxy addresses from a constant, if defined.
	 *
	 * @return list<string>
	 */
	private static function trustedProxies(): array {
		if ( ! \defined( 'ANTISPAM_TRUSTED_PROXIES' ) ) {
			return array();
		}

		$configured = \constant( 'ANTISPAM_TRUSTED_PROXIES' );

		if ( ! \is_array( $configured ) ) {
			return array();
		}

		return \array_values( \array_filter( $configured, 'is_string' ) );
	}

	/**
	 * Decision policy from settings, falling back to safe defaults if the stored values are invalid.
	 *
	 * @param SettingsRepositoryInterface $settings Settings port.
	 * @param EventDispatcherInterface    $events Telemetry.
	 * @return DecisionPolicy
	 */
	/**
	 * The detector set, in one place: the guards and the history scan must score identically.
	 *
	 * @return list<DetectorInterface>
	 */
	private static function detectors(): array {
		$datasets = self::datasets();

		$detectors = \apply_filters(
			'antispam_detectors',
			array(
				new HoneypotDetector(),
				new TimeTrapDetector(),
				new DisposableEmailDetector( $datasets ),
				new EmailDomainDetector( new WpDnsResolver(), $datasets ),
				new TorExitDetector( $datasets ),
				new KeywordDetector(),
			)
		);

		return \is_array( $detectors )
			? \array_values( \array_filter( $detectors, static fn ( $detector ): bool => $detector instanceof DetectorInterface ) )
			: array();
	}

	/**
	 * Scoring only: detectors, weights, thresholds — no allow list and no rate budget.
	 *
	 * A scan answers "what would this existing row score", not "may this client pass", so the two
	 * wrappers `attach()` puts around the pipeline are deliberately absent here (P7.3).
	 *
	 * @return PipelineInterface
	 */
	private static function scannerPipeline(): PipelineInterface {
		$events   = new WpEventDispatcher();
		$settings = new WpSettingsRepository();
		$registry = new DetectorRegistry( self::detectors(), array(), $events );

		return $registry->pipeline( self::policy( $settings, $events ) );
	}

	/**
	 * The resumable scan, wired for one of the two callers (screen and CLI).
	 *
	 * @param \Psr\Clock\ClockInterface $clock Time source.
	 * @return WpScanSession
	 */
	private static function scanSession( \Psr\Clock\ClockInterface $clock ): WpScanSession {
		return new WpScanSession(
			new WpHistorySource(),
			new HistoryScanner( self::scannerPipeline() ),
			new WpScanCandidateStore( $clock ),
			$clock
		);
	}

	/**
	 * Settings as a decision policy, falling back to the defaults on hostile values (ADR-008).
	 *
	 * @param SettingsRepositoryInterface $settings Settings.
	 * @param EventDispatcherInterface    $events Event bus.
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
