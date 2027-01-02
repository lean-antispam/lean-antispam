<?php
/**
 * ADR-084 — the licence seam: an add-on declares what this install sells and what it bought.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Core\Support\NullLicenseProvider;
use AntiSpam\Pro\PlanTable;
use PHPUnit\Framework\TestCase;

/**
 * The default state is a WordPress.org build: nothing declared, nothing sold, no licence. Everything
 * else is what an add-on put there — and a typo in an add-on must sell less, never more.
 */
final class EntitlementRegistryTest extends TestCase {

	/**
	 * What `tests/bootstrap.php` declared before this test class ran.
	 *
	 * The registry is process-wide static state, and resetting it without putting the declaration back
	 * made every later test read an empty matrix — green or red depending on file discovery order
	 * (which is why this failed in CI and not locally). Captured and restored here.
	 *
	 * @var array<string,list<Feature>>
	 */
	private array $declared = array();

	/**
	 * Every test starts from "no add-on".
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// ADR-116: without the add-on in this tree, only the tests that need it are skipped.
		\AntiSpam\Tests\Support\AddonPresence::skipIfMissing( $this );

		$this->declared = EntitlementRegistry::rows();

		EntitlementRegistry::reset();
	}

	/**
	 * Leaves no declarations behind for the next test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		EntitlementRegistry::reset();
		EntitlementRegistry::declareRows( $this->declared );

		parent::tearDown();
	}

	/**
	 * No add-on means no rows and Free — the catalog build, without a flag to flip.
	 *
	 * @return void
	 */
	public function test_nothing_is_declared_by_default(): void {
		self::assertSame( array(), EntitlementRegistry::rows() );
		self::assertInstanceOf( NullLicenseProvider::class, EntitlementRegistry::provider() );

		$matrix = new PlanMatrix();

		foreach ( Plan::cases() as $plan ) {
			self::assertSame( array(), $matrix->featuresOf( $plan ) );
		}
	}

	/**
	 * Declared rows are what every gate reads, with no `if` in between.
	 *
	 * @return void
	 */
	public function test_declared_rows_reach_the_matrix(): void {
		EntitlementRegistry::declareRows( PlanTable::rows() );

		$matrix = new PlanMatrix();

		self::assertTrue( $matrix->allows( Entitlement::of( Plan::Agency, LicenseStatus::Active ), Feature::WooOrderScoring ) );
		self::assertFalse( $matrix->allows( Entitlement::of( Plan::Solo, LicenseStatus::Active ), Feature::WooOrderScoring ) );
	}

	/**
	 * Unknown plan slugs, non-Feature values and duplicates are dropped rather than trusted.
	 *
	 * @return void
	 */
	public function test_a_malformed_declaration_sells_less(): void {
		EntitlementRegistry::declareRows(
			array(
				'solo'     => array( Feature::CustomLists, Feature::CustomLists, 'custom_lists', 42 ),
				'platinum' => array( Feature::WooOrderScoring ),
				'agency'   => 'not-a-list',
			)
		);

		$rows = EntitlementRegistry::rows();

		self::assertSame( array( 'solo' => array( Feature::CustomLists ) ), $rows );
	}

	/**
	 * The last declaration wins, so a white-label build can replace the table.
	 *
	 * @return void
	 */
	public function test_the_last_declaration_wins(): void {
		EntitlementRegistry::declareRows( PlanTable::rows() );
		EntitlementRegistry::declareRows( array( 'solo' => array( Feature::CustomLists ) ) );

		self::assertSame( array( 'solo' => array( Feature::CustomLists ) ), EntitlementRegistry::rows() );
	}

	/**
	 * A declared provider is what the gates ask; the default is not kept as a fallback.
	 *
	 * @return void
	 */
	public function test_a_declared_provider_is_used(): void {
		$provider = new class() implements LicenseProviderInterface {
			/**
			 * Agency, active — a licence the vendor signed.
			 *
			 * @return Entitlement
			 */
			public function entitlement(): Entitlement {
				return Entitlement::of( Plan::Agency, LicenseStatus::Active );
			}
		};

		EntitlementRegistry::declareProvider( $provider );

		self::assertSame( $provider, EntitlementRegistry::provider() );
	}

	/**
	 * Deactivation forgets everything: the add-on's rows must not survive it.
	 *
	 * @return void
	 */
	public function test_reset_forgets_rows_and_provider(): void {
		EntitlementRegistry::declareRows( PlanTable::rows() );
		EntitlementRegistry::reset();

		self::assertSame( array(), EntitlementRegistry::rows() );
		self::assertInstanceOf( NullLicenseProvider::class, EntitlementRegistry::provider() );
	}
}
