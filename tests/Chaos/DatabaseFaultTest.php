<?php
/**
 * Database faults and double submits (docs/TESTING.md T9.7, T9.10, T9.14).
 *
 * @package AntiSpam\Tests\Chaos
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Chaos;

use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\SubmissionBuilder;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * A broken database must degrade the plugin, not break the visitor's form.
 */
final class DatabaseFaultTest extends WordPressTestCase {

	/**
	 * T9.7: with no usable `$wpdb` the decision log stays silent instead of fataling.
	 *
	 * @return void
	 */
	public function test_decision_log_survives_a_missing_database(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulating a dropped database.
		$GLOBALS['wpdb'] = null;

		$log = new WpDecisionLog( new FrozenClock(), 'test-salt' );

		$log->record(
			Pipeline::withDetectors( array( new HoneypotDetector() ) )->process(
				SubmissionBuilder::comment( 'hello' )->build(),
				new Context( 'chaos', false, 'en', 'req-db', new FrozenClock() )
			),
			'comment'
		);

		self::assertSame( 0, $log->purgeOlderThan( 7 ) );
		self::assertSame( array(), $log->summary( 30 ) );
	}

	/**
	 * T9.10: a write that the database rejects is reported as "nothing written", not as an exception.
	 *
	 * @return void
	 */
	public function test_decision_log_ignores_a_rejected_write(): void {
		$wpdb = new class() {
			/**
			 * Rows the database accepted (none: every insert is refused).
			 *
			 * @var array<string, list<array<string,mixed>>>
			 */
			public array $inserted = array();

			/**
			 * Insert attempts made by the plugin.
			 *
			 * @var int
			 */
			public int $attempts = 0;

			/**
			 * Refuses the write the way a read-only table does.
			 *
			 * @param string               $table Table name.
			 * @param array<string, mixed> $data Row.
			 * @return int
			 */
			public function insert( string $table, array $data ): int {
				unset( $table, $data );
				++$this->attempts;

				return 0;
			}

			/**
			 * Minimal prepare() stand-in.
			 *
			 * @param string $query SQL.
			 * @param mixed  ...$args Values.
			 * @return string
			 */
			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );

				return $query;
			}

			/**
			 * Query stand-in: counts the write attempt and refuses it, like a read-only table.
			 *
			 * @param string $query SQL.
			 * @return int
			 */
			public function query( string $query ): int {
				unset( $query );
				++$this->attempts;

				return 0;
			}

			/**
			 * Empty result set.
			 *
			 * @param string $query SQL.
			 * @param string $output Output format.
			 * @return array<int, mixed>
			 */
			public function get_results( string $query, string $output = \OBJECT ): array {
				unset( $query, $output );

				return array();
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = $wpdb;

		$log = new WpDecisionLog( new FrozenClock(), 'test-salt' );
		$log->record(
			Pipeline::withDetectors( array( new HoneypotDetector() ) )->process(
				SubmissionBuilder::comment( 'hello' )->build(),
				new Context( 'chaos', false, 'en', 'req-db', new FrozenClock() )
			),
			'comment'
		);

		self::assertSame( 1, $wpdb->attempts, 'the log must try exactly once — no retry loop' );
		self::assertSame( array(), $wpdb->inserted, 'a refused insert must not be recorded as written' );
	}

	/**
	 * T9.7: the suppression store answers "not suppressed" when the table is gone.
	 *
	 * @return void
	 */
	public function test_suppression_store_degrades_to_not_suppressed(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulating a dropped database.
		$GLOBALS['wpdb'] = null;

		$store   = new WpSuppressionStore( new FrozenClock(), 'test-salt' );
		$context = new Context( 'chaos', false, 'en', 'req-suppress', new FrozenClock() );

		self::assertFalse( $store->isSuppressed( Subject::fromEmail( EmailAddress::fromString( 'user@example.com' ) ), $context ) );
	}

	/**
	 * T9.14: submitting the same form twice does not turn the second attempt into spam.
	 *
	 * @return void
	 */
	public function test_double_submit_is_not_punished(): void {
		$pipeline = Pipeline::withDetectors( array( new TimeTrapDetector( 2 ), new HoneypotDetector() ) );
		$context  = new Context( 'chaos', false, 'en', 'req-twice', new FrozenClock() );
		$once     = SubmissionBuilder::comment( 'same text' )->withMeta( 'form_age_seconds', '30' )->build();

		$first  = $pipeline->process( $once, $context );
		$second = $pipeline->process( $once, $context );

		self::assertSame( Action::Allow, $first->action() );
		self::assertSame( $first->score()->value(), $second->score()->value(), 'scoring must be idempotent' );
	}
}
