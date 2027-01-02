<?php
/**
 * Docs/WP-UI-PLAN.md U3.3 — `wp antispam dataset rollback <file>`: the copy the updater always kept,
 * finally reachable (F-18).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Cli\AntispamCommand;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Tests\Support\CliFailureException;
use AntiSpam\Tests\Support\FixedDecisionLogReader;
use AntiSpam\Tests\Support\FixedSiteFacts;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemoryPolicyLists;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\RecordingOutput;
use AntiSpam\Tests\Support\RecordingPolicyImporter;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The rollback is the only way back from a bad list without waiting for the next channel refresh, so a
 * silent no-op would be worse than a refusal: every case below either restores the file or exits non-zero.
 */
final class DatasetRollbackTest extends WordPressTestCase {

	/**
	 * Temporary datasets directory.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * A datasets directory holding one list and a matching manifest.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		EntitlementRegistry::declareProvider( new \AntiSpam\Tests\Support\EntitledLicenseProvider( \AntiSpam\Core\Domain\Entitlement::free() ) );

		$this->dir = \sys_get_temp_dir() . '/antispam-rollback-' . \bin2hex( \random_bytes( 4 ) );
		\mkdir( $this->dir, 0700, true );

		$payload = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'old.example' ),
			)
		);
		\file_put_contents( $this->dir . '/disposable-domains.json', $payload );
		\file_put_contents(
			$this->dir . '/manifest.json',
			(string) \json_encode(
				array(
					'schema'   => 1,
					'datasets' => array( 'disposable-domains.json' => array( 'sha256' => \hash( 'sha256', $payload ) ) ),
				)
			)
		);
	}

	/**
	 * Removes the temporary directory.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( (array) \glob( $this->dir . '/*' ) as $file ) {
			if ( \is_string( $file ) && \is_file( $file ) ) {
				\unlink( $file );
			}
		}

		if ( \is_dir( $this->dir ) ) {
			\rmdir( $this->dir );
		}

		parent::tearDown();
	}

	/**
	 * A bad list can be put back: the previous payload is restored and the manifest follows it.
	 *
	 * @return void
	 */
	public function test_rollback_restores_the_previous_copy(): void {
		$fresh = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'new.example' ),
			)
		);

		$this->updater()->apply( 'disposable-domains.json', $fresh, \hash( 'sha256', $fresh ) );

		list( $command, $output ) = $this->command();

		$command->dataset( array( 'rollback', 'disposable-domains.json' ) );

		self::assertStringContainsString( 'old.example', (string) \file_get_contents( $this->dir . '/disposable-domains.json' ) );
		self::assertCount( 1, $output->successes );
		self::assertStringContainsString( 'Restored disposable-domains.json', $output->successes[0] );
	}

	/**
	 * No previous copy: refuse loudly instead of pretending. The screen shows no button for this case.
	 *
	 * @return void
	 */
	public function test_rollback_without_a_previous_copy_fails(): void {
		list( $command, $output ) = $this->command();

		$message = $this->failureOf(
			static function () use ( $command ): void {
				$command->dataset( array( 'rollback', 'disposable-domains.json' ) );
			}
		);

		self::assertStringContainsString( 'No previous copy', $message );
		self::assertSame( array(), $output->successes );
	}

	/**
	 * A command without a file name is a usage error, not a rollback of "nothing".
	 *
	 * @return void
	 */
	public function test_the_usage_is_checked_before_any_file_is_touched(): void {
		list( $command ) = $this->command();

		$message = $this->failureOf(
			static function () use ( $command ): void {
				$command->dataset( array( 'rollback' ) );
			}
		);

		self::assertStringContainsString( 'Usage: wp antispam dataset rollback', $message );
	}

	/**
	 * A host without a dataset directory (no updater wired) refuses instead of fataling.
	 *
	 * @return void
	 */
	public function test_a_host_without_datasets_refuses(): void {
		list( $command ) = $this->command( null );

		$message = $this->failureOf(
			static function () use ( $command ): void {
				$command->dataset( array( 'rollback', 'disposable-domains.json' ) );
			}
		);

		self::assertStringContainsString( 'No dataset directory', $message );
	}

	/**
	 * One command over the temporary datasets directory.
	 *
	 * @param DatasetUpdater|null|false $updater Updater to wire; false means the real one, null means none.
	 * @return array{0:AntispamCommand,1:RecordingOutput}
	 */
	private function command( DatasetUpdater|null|false $updater = false ): array {
		$output = new RecordingOutput();
		$clock  = new FrozenClock( '2026-12-30T00:00:00+00:00' );

		$command = new AntispamCommand(
			new InMemorySettingsRepository(),
			new FixedDecisionLogReader(),
			new FixedSiteFacts(),
			new InMemoryPolicyLists(),
			new RecordingPolicyImporter(),
			\AntiSpam\Core\Support\EntitlementRegistry::provider(),
			$clock,
			$output,
			null,
			null,
			null,
			null,
			false === $updater ? $this->updater() : $updater
		);

		return array( $command, $output );
	}

	/**
	 * The updater over the temporary directory.
	 *
	 * @return DatasetUpdater
	 */
	private function updater(): DatasetUpdater {
		return new DatasetUpdater( $this->dir, $this->dir . '/manifest.json' );
	}

	/**
	 * Runs a refusal and returns the message it printed.
	 *
	 * @param callable $run Code expected to fail.
	 * @return string
	 */
	private function failureOf( callable $run ): string {
		try {
			$run();
		} catch ( CliFailureException $failure ) {
			return $failure->getMessage();
		}

		self::fail( 'The command was expected to refuse.' );
	}
}
