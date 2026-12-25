<?php
/**
 * ADR-080 — order scoring: what makes an order suspicious, and what never does on its own.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Pro\OrderFacts;
use AntiSpam\Pro\OrderScorer;
use PHPUnit\Framework\TestCase;

/**
 * Pure arithmetic, so every weight and every combination is asserted without WooCommerce.
 */
final class OrderScoringTest extends TestCase {

	/**
	 * Skips this suite when the add-on is not in the tree (ADR-116).
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		\AntiSpam\Tests\Support\AddonPresence::skipIfMissing( $this );
	}

	/**
	 * An order with no signal at all is not held, whatever the threshold.
	 *
	 * @return void
	 */
	public function test_a_clean_order_scores_zero(): void {
		$outcome = ( new OrderScorer() )->assess( $this->facts(), 1 );

		self::assertSame( 0, $outcome['score'] );
		self::assertSame( array(), $outcome['signals'] );
		self::assertFalse( $outcome['hold'], 'one clean order must never be held' );
	}

	/**
	 * Each signal adds its own weight and is named in the log.
	 *
	 * @return void
	 */
	public function test_each_signal_is_named_and_weighted(): void {
		$scorer = new OrderScorer();

		$disposable = $scorer->assess( $this->facts( disposable: true ), 100 );
		self::assertSame( OrderScorer::WEIGHT_DISPOSABLE, $disposable['score'] );
		self::assertContains( 'disposable_email', $disposable['signals'] );

		$velocity = $scorer->assess( $this->facts( velocity: true ), 100 );
		self::assertSame( OrderScorer::WEIGHT_VELOCITY, $velocity['score'] );
		self::assertContains( 'order_velocity', $velocity['signals'] );

		$big = $scorer->assess( $this->facts( totalCents: OrderScorer::FIRST_ORDER_CEILING_CENTS ), 100 );
		self::assertSame( OrderScorer::WEIGHT_FIRST_ORDER_VALUE, $big['score'] );
		self::assertContains( 'first_order_value', $big['signals'] );
	}

	/**
	 * A repeat customer spending a lot is not the fraud pattern: it is a good customer.
	 *
	 * @return void
	 */
	public function test_a_repeat_customer_is_not_penalised_for_the_total(): void {
		$outcome = ( new OrderScorer() )->assess( $this->facts( firstOrder: false, totalCents: 900000 ), 1 );

		self::assertSame( 0, $outcome['score'] );
		self::assertFalse( $outcome['hold'] );
	}

	/**
	 * Two weak signals together cross the default threshold.
	 *
	 * @return void
	 */
	public function test_signals_add_up_to_a_hold(): void {
		$outcome = ( new OrderScorer() )->assess( $this->facts( disposable: true, velocity: true ), 60 );

		self::assertSame( OrderScorer::WEIGHT_DISPOSABLE + OrderScorer::WEIGHT_VELOCITY, $outcome['score'] );
		self::assertTrue( $outcome['hold'] );
	}

	/**
	 * The threshold is clamped, so a mis-stored setting cannot hold everything or nothing.
	 *
	 * @return void
	 */
	public function test_the_threshold_is_clamped(): void {
		$facts  = $this->facts( disposable: true );
		$scorer = new OrderScorer();

		self::assertTrue( $scorer->assess( $facts, 0 )['hold'], 'a threshold of 0 still means "hold a signal"' );
		self::assertFalse( $scorer->assess( $this->facts(), 0 )['hold'], 'but not without a signal' );
		self::assertFalse( $scorer->assess( $facts, 500 )['hold'] );
	}

	/**
	 * Facts with the given signals on.
	 *
	 * @param bool $disposable Billing domain disposable.
	 * @param bool $velocity Too many orders from one address.
	 * @param bool $firstOrder No previous order.
	 * @param int  $totalCents Order total.
	 * @return OrderFacts
	 */
	private function facts(
		bool $disposable = false,
		bool $velocity = false,
		bool $firstOrder = true,
		int $totalCents = 2500
	): OrderFacts {
		return new OrderFacts( \str_repeat( 'a', 64 ), $disposable, $velocity, $firstOrder, $totalCents );
	}
}
