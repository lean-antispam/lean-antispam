<?php
/**
 * ADR-085 — the two seams the free plugin publishes for the site's own lists, from the add-on side.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Detector\CustomListDetector;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Core\Support\NullCustomList;
use AntiSpam\Platform\WordPress\Adapter\WpEventDispatcher;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Pro\Boot;
use AntiSpam\Pro\CustomListsTable;
use AntiSpam\Pro\WpCustomListStore;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The free plugin asks two filters; this is what the add-on answers, including when the plan lapses.
 */
final class ProCustomListWiringTest extends WordPressTestCase {

	/**
	 * Declares the provider an install with a valid key has.
	 *
	 * @param Entitlement $entitlement Entitlement to answer with.
	 * @return void
	 */
	private function entitlement( Entitlement $entitlement ): void {
		EntitlementRegistry::declareProvider(
			new class( $entitlement ) implements LicenseProviderInterface {
				/**
				 * Builds the stub.
				 *
				 * @param Entitlement $entitlement Entitlement to answer with.
				 */
				public function __construct( private readonly Entitlement $entitlement ) {
				}

				/**
				 * Fixed entitlement.
				 *
				 * @return Entitlement
				 */
				public function entitlement(): Entitlement {
					return $this->entitlement;
				}
			}
		);
	}

	/**
	 * A paying plan gets the real store, because a filter that returned nothing would look identical.
	 *
	 * @return void
	 */
	public function test_a_paid_plan_gets_the_store(): void {
		$this->entitlement( Entitlement::of( Plan::Solo, LicenseStatus::Active ) );

		self::assertInstanceOf( WpCustomListStore::class, Boot::customList( null ) );
	}

	/**
	 * A lapsed licence and a free site both get the inert implementation, so no query is made.
	 *
	 * @return void
	 */
	public function test_a_plan_without_the_feature_gets_the_inert_list(): void {
		foreach ( array( Entitlement::free(), Entitlement::of( Plan::Agency, LicenseStatus::Expired ) ) as $entitlement ) {
			$this->entitlement( $entitlement );

			$list = Boot::customList( null );

			self::assertInstanceOf( NullCustomList::class, $list );
		}
	}

	/**
	 * An earlier filter's value survives when this build does not sell the feature.
	 *
	 * @return void
	 */
	public function test_a_foreign_list_is_not_discarded_on_free(): void {
		$this->entitlement( Entitlement::free() );

		$foreign = new NullCustomList();

		self::assertSame( $foreign, Boot::customList( $foreign ) );
	}

	/**
	 * The detector is appended to the free plugin's list, and junk in that list is dropped.
	 *
	 * @return void
	 */
	public function test_the_detector_is_appended_and_junk_dropped(): void {
		$this->entitlement( Entitlement::of( Plan::Studio, LicenseStatus::Active ) );

		$detectors = Boot::detectors( array( new HoneypotDetector(), 'not-a-detector', 42 ) );

		// Studio also sells the two features that read the decision log (ADR-094), so the list is the
		// caller's detector, the site's lists, and those two — in that order.
		self::assertCount( 4, $detectors );
		self::assertInstanceOf( HoneypotDetector::class, $detectors[0] );
		self::assertInstanceOf( CustomListDetector::class, $detectors[1] );

		foreach ( $detectors as $detector ) {
			self::assertInstanceOf( DetectorInterface::class, $detector );
		}
	}

	/**
	 * A malformed list from an add-on never reaches the pipeline: the free plugin keeps its own answer.
	 *
	 * @return void
	 */
	public function test_a_broken_filter_value_falls_back_to_the_free_default(): void {
		$detectors = Boot::detectors( 'nonsense' );

		self::assertCount( 1, $detectors );
		self::assertInstanceOf( CustomListDetector::class, $detectors[0] );
	}

	/**
	 * The add-on's schema version is its own option, so the two plugins cannot shadow each other.
	 *
	 * @return void
	 */
	public function test_the_add_on_keeps_its_own_schema_version(): void {
		self::assertNotSame( MigrationRunner::VERSION_OPTION, Boot::SCHEMA_OPTION );

		$runner = new MigrationRunner(
			array( new CustomListsTable() ),
			new WpSettingsRepository(),
			new WpEventDispatcher(),
			Boot::SCHEMA_OPTION
		);

		self::assertSame( 0, $runner->currentVersion(), 'a fresh install starts at zero' );
		self::assertSame( 1, $runner->latestVersion(), 'the lists table is the add-on migration 1' );
	}
}
