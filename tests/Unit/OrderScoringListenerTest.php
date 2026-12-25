<?php
/**
 * ADR-080 — the listener that holds a WooCommerce order, driven with a stand-in order object.
 *
 * WooCommerce is not installed in the test environment on purpose (the plugin must work without it), so
 * the listener is written against the order object's methods and driven here with a fake that has the
 * same shape. `wc_get_orders()` is stubbed, which is also how the "first order" branch is exercised.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\RateLimitResult;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Pro\OrderScorer;
use AntiSpam\Core\Support\NullEventDispatcher;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Pro\OrderScoringListener;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use AntiSpam\Tests\Support\FixedRateLimiter;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\OrderScoringOrderFake;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The order object is the only WooCommerce API used, so a small fake is a faithful stand-in.
 */
final class OrderScoringListenerTest extends WordPressTestCase {

	/**
	 * Disposable domain used by the dataset double.
	 *
	 * @var string
	 */
	private const DISPOSABLE = 'burner.example';

	/**
	 * Removes the fake global database.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );

		parent::tearDown();
	}

	/**
	 * A high-risk order is put on hold, with a note that names the signals.
	 *
	 * @return void
	 */
	public function test_a_high_risk_order_is_held(): void {
		Functions\when( 'wc_get_orders' )->justReturn( array() );
		Functions\when( 'do_action' )->justReturn( null );

		// Two signals: a burner domain (45) and a first order above the ceiling (30) — 75, over 60.
		$order = new OrderScoringOrderFake( 'buyer@' . self::DISPOSABLE, '600.00' );

		$this->listener( 60 )->assessOrder( 42, array(), $order );

		self::assertSame( OrderScoringListener::HOLD_STATUS, $order->status, 'the order was not held' );
		self::assertStringContainsString( 'score 75', (string) $order->note, 'the note names the score the order was held for' );
	}

	/**
	 * A big first order with a real mailbox is not enough on its own at the default threshold.
	 *
	 * @return void
	 */
	public function test_a_large_first_order_alone_does_not_hold(): void {
		Functions\when( 'wc_get_orders' )->justReturn( array() );
		Functions\when( 'do_action' )->justReturn( null );

		$order = new OrderScoringOrderFake( 'buyer@example.org', '1200.00' );

		$this->listener( 60 )->assessOrder( 43, array(), $order );

		self::assertNull( $order->status, 'one signal below the threshold must not hold the order' );
	}

	/**
	 * The same order is held once the shop owner lowers the threshold.
	 *
	 * @return void
	 */
	public function test_the_threshold_is_the_shop_owner_s_decision(): void {
		Functions\when( 'wc_get_orders' )->justReturn( array() );
		Functions\when( 'do_action' )->justReturn( null );

		$order = new OrderScoringOrderFake( 'buyer@example.org', '1200.00' );

		$this->listener( 20 )->assessOrder( 44, array(), $order );

		self::assertSame( OrderScoringListener::HOLD_STATUS, $order->status );
		self::assertStringContainsString( 'score 30', (string) $order->note );
	}

	/**
	 * An order with no usable address is left alone: nothing to score, nothing to hold.
	 *
	 * @return void
	 */
	public function test_an_order_without_an_email_is_ignored(): void {
		Functions\when( 'wc_get_orders' )->justReturn( array() );
		Functions\when( 'do_action' )->justReturn( null );

		$order = new OrderScoringOrderFake( '', '50.00' );

		$this->listener( 1 )->assessOrder( 45, array(), $order );

		self::assertNull( $order->status );
	}

	/**
	 * A listener wired the way the bootstrap wires it.
	 *
	 * @param int $threshold Hold threshold.
	 * @return OrderScoringListener
	 */
	private function listener( int $threshold ): OrderScoringListener {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the decision log needs a database; a fake is enough here.
		$GLOBALS['wpdb'] = new class() {
			/**
			 * Prepared statement.
			 *
			 * @param string $query SQL.
			 * @param mixed  ...$args Arguments.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				unset( $args );

				return $query;
			}

			/**
			 * Executes.
			 *
			 * @param string $query SQL.
			 * @return int
			 */
			public function query( string $query ): int {
				unset( $query );

				return 1;
			}
		};

		$clock = new FrozenClock();

		return new OrderScoringListener(
			new OrderScorer(),
			new ArrayDatasetProvider( array( DatasetId::fromString( 'disposable-domains' )->value() => array( 'domain' => array( self::DISPOSABLE ) ) ) ),
			// Allowed: this test is about the score, not about the velocity counter.
			new FixedRateLimiter( RateLimitResult::allowed( 2 ) ),
			new WpDecisionLog( $clock, 'salt' ),
			new WpTranslator(),
			'salt',
			$threshold
		);
	}

	/**
	 * Documents that the default threshold is the one the settings screen shows.
	 *
	 * @return void
	 */
	public function test_the_default_threshold_is_sixty(): void {
		self::assertSame( 60, SettingKey::ThresholdOrderHold->defaultValue()->asInt() );
	}
}
