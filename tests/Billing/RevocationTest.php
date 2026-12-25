<?php
/**
 * T13 — a refunded licence stops unlocking extras, and a stale list is not trusted (ADR-065).
 *
 * @package AntiSpam\Tests\Billing
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Billing;

use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\RevocationList;
use AntiSpam\Shared\JsonRevocationList;
use AntiSpam\Shared\SignedLicenseKey;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\LicenseKeyFactory;
use PHPUnit\Framework\TestCase;

/**
 * Refunds cannot be pushed to a site that never calls home, so the plugin is told by a list. Two
 * promises: a listed id unlocks nothing while still showing the plan, and an old list is ignored
 * rather than revoking a licence the vendor may have reinstated.
 */
final class RevocationTest extends TestCase {

	/**
	 * Files written by a test, removed afterwards.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Clock the loader under test uses, so fixture dates never depend on wall time.
	 *
	 * @var FrozenClock|null
	 */
	private ?FrozenClock $frozenClock = null;

	/**
	 * Shared frozen clock.
	 *
	 * @return FrozenClock
	 */
	private function clock(): FrozenClock {
		return $this->frozenClock ??= new FrozenClock();
	}

	/**
	 * Removes the temporary lists.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( \is_file( $file ) ) {
				\unlink( $file );
			}
		}

		parent::tearDown();
	}

	/**
	 * The list is a set of ids and nothing else.
	 *
	 * @return void
	 */
	public function test_the_list_holds_ids_only(): void {
		$list = RevocationList::fromEntries( array( 'lic_a', 'lic_b', '', 42, null ) );

		self::assertTrue( $list->isRevoked( 'lic_a' ) );
		self::assertTrue( $list->isRevoked( 'lic_b' ) );
		self::assertFalse( $list->isRevoked( 'lic_c' ) );
		self::assertFalse( $list->isRevoked( '' ) );
		self::assertSame( 2, $list->count(), 'Empty and non-string entries are not ids.' );
		self::assertNull( RevocationList::empty()->updatedAt() );
	}

	/**
	 * A fresh list is applied.
	 *
	 * @return void
	 */
	public function test_a_fresh_list_is_loaded(): void {
		$path = $this->write( 1, array( 'lic_refunded' ) );

		$list = ( new JsonRevocationList( $path, $this->clock() ) )->load();

		self::assertInstanceOf( RevocationList::class, $list );
		self::assertTrue( $list->isRevoked( 'lic_refunded' ) );
	}

	/**
	 * A stale list is ignored: we cannot know what the vendor decided since.
	 *
	 * @return void
	 */
	public function test_a_stale_list_is_ignored(): void {
		$path = $this->write( JsonRevocationList::MAX_AGE_DAYS + 1, array( 'lic_refunded' ) );

		self::assertNull( ( new JsonRevocationList( $path, $this->clock() ) )->load() );
	}

	/**
	 * A list without a date, or without a file, is not a list.
	 *
	 * @return void
	 */
	public function test_an_undated_or_missing_list_is_not_used(): void {
		self::assertNull( ( new JsonRevocationList( '/nonexistent/revoked.json', $this->clock() ) )->load() );

		$path          = \sys_get_temp_dir() . '/antispam-revoked-' . \bin2hex( \random_bytes( 6 ) ) . '.json';
		$this->files[] = $path;

		\file_put_contents( $path, '{"ids":["lic_refunded"]}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		self::assertNull( ( new JsonRevocationList( $path, $this->clock() ) )->load() );
	}

	/**
	 * A revoked key keeps its plan on screen and unlocks nothing.
	 *
	 * @return void
	 */
	public function test_a_revoked_key_degrades_to_free(): void {
		$factory = LicenseKeyFactory::create();
		$key     = $factory->key(
			array(
				'id'   => 'lic_refunded',
				'plan' => 'agency',
			)
		);

		$revoked     = RevocationList::fromEntries( array( 'lic_refunded' ) );
		$entitlement = ( new SignedLicenseKey( new FrozenClock(), $factory->publicKey(), $revoked ) )->entitlementFor( $key );

		self::assertSame( Plan::Agency, $entitlement->plan() );
		self::assertSame( LicenseStatus::Revoked, $entitlement->status() );
		self::assertFalse( $entitlement->isEntitled() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * A list that does not mention this licence changes nothing.
	 *
	 * @return void
	 */
	public function test_an_unlisted_key_still_works(): void {
		$factory = LicenseKeyFactory::create();
		$key     = $factory->key(
			array(
				'id'   => 'lic_current',
				'plan' => 'solo',
			)
		);

		$revoked     = RevocationList::fromEntries( array( 'lic_refunded' ) );
		$entitlement = ( new SignedLicenseKey( new FrozenClock(), $factory->publicKey(), $revoked ) )->entitlementFor( $key );

		self::assertSame( Plan::Solo, $entitlement->plan() );
		self::assertSame( LicenseStatus::Active, $entitlement->status() );
	}

	/**
	 * Without a list nothing is revoked — the plugin never invents a revocation.
	 *
	 * @return void
	 */
	public function test_a_missing_list_revokes_nothing(): void {
		$factory = LicenseKeyFactory::create();
		$key     = $factory->key(
			array(
				'id'   => 'lic_refunded',
				'plan' => 'studio',
			)
		);

		$entitlement = ( new SignedLicenseKey( new FrozenClock(), $factory->publicKey() ) )->entitlementFor( $key );

		self::assertSame( LicenseStatus::Active, $entitlement->status() );
	}

	/**
	 * Writes a revocation list fixture.
	 *
	 * @param int          $ageDays How many days ago the vendor published it.
	 * @param list<string> $ids Ids.
	 * @return string Path.
	 */
	private function write( int $ageDays, array $ids ): string {
		$updated = $this->clock()->now()->modify( '-' . $ageDays . ' days' )->format( \DATE_ATOM );
		$path    = \sys_get_temp_dir() . '/antispam-revoked-' . \bin2hex( \random_bytes( 6 ) ) . '.json';
		$body    = \json_encode(
			array(
				'schema'  => 1,
				'updated' => $updated,
				'ids'     => $ids,
			)
		);

		self::assertIsString( $body );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		\file_put_contents( $path, $body );

		$this->files[] = $path;

		return $path;
	}
}
