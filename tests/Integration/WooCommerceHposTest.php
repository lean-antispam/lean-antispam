<?php
/**
 * WooCommerce on a real WordPress, HPOS on and off (GAP-2).
 *
 * The unit suite proves `OrderScorer`'s arithmetic and the guard's decision against doubles. What
 * only a real shop shows is that the order the listener is handed exists, that the hold lands in
 * whichever table the shop uses — `wp_wc_orders` under HPOS, `wp_posts` without — and that nothing
 * here reads or writes `postmeta`, which is the one thing that silently breaks on a live HPOS store
 * (ADR-024).
 *
 * The shop is the stand's: `woocommerce` is installed in the shared WordPress, and every test skips
 * when it is not (tests/Support/PluginPresence.php).
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\WooCheckoutGuard;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Core\Engine\DetectorRegistry;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Pro\OrderScorer;
use AntiSpam\Pro\OrderScoringListener;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use AntiSpam\Tests\Support\PhraseDetector;
use AntiSpam\Tests\Support\PluginPresence;
use AntiSpam\Tests\Support\RecordingEventDispatcher;

/**
 * Checkout blocking and order holding against the real shop.
 */
final class WooCommerceHposTest extends WordPressTestCase {

	/**
	 * Disposable domain the dataset double knows about.
	 */
	private const DISPOSABLE = 'mailinator.com';

	/**
	 * Schema, plan rows, and a cart session so notices have somewhere to go.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		PluginPresence::skipUnless( $this, 'woocommerce' );

		Installer::activate();
		EntitlementRegistry::declareRows( PlanTable::rows() );

		if ( function_exists( 'WC' ) && null === WC()->session ) {
			WC()->session = new \WC_Session_Handler();
			WC()->session->init();
		}

		\wc_clear_notices();
	}

	/**
	 * HPOS off: the order is a post, and the hold still arrives.
	 *
	 * @return void
	 */
	public function test_a_risky_order_is_held_with_hpos_off(): void {
		$this->hpos( false );

		$order = $this->order( 'buyer@' . self::DISPOSABLE, '600.00' );

		$this->listener()->assessOrder( $order->get_id(), array(), $order );

		self::assertSame( OrderScoringListener::HOLD_STATUS, $order->get_status(), 'a risky order was not held' );

		// The decision is in the site's own log, so the shop owner can see why the order was held.
		self::assertSame( 1, $this->checkout_decisions(), 'the checkout decision was not logged' );
	}

	/**
	 * HPOS on: same order, same hold, and no `postmeta` row for the order anywhere.
	 *
	 * @return void
	 */
	public function test_a_risky_order_is_held_with_hpos_on(): void {
		$this->hpos( true );

		self::assertTrue( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'precondition: HPOS is off' );

		$order = $this->order( 'buyer@' . self::DISPOSABLE, '600.00' );
		$id    = $order->get_id();

		$this->listener()->assessOrder( $id, array(), $order );

		self::assertSame( OrderScoringListener::HOLD_STATUS, $order->get_status(), 'a risky order was not held under HPOS' );

		// The status the customer sees comes back through the order object, not `post_status`.
		$reloaded = \wc_get_order( $id );

		self::assertInstanceOf( \WC_Order::class, $reloaded );

		self::assertSame( OrderScoringListener::HOLD_STATUS, $reloaded->get_status() );

		global $wpdb;

		$postmeta = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", $id, 'antispam%' ) );
		self::assertSame( 0, $postmeta, 'the listener wrote postmeta on an HPOS shop' );

		$meta = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d", $id ) );
		self::assertGreaterThan( 0, $meta, 'the HPOS order has no meta rows: the hold did not reach the custom table' );
	}

	/**
	 * A clean customer with a small first order is left alone, whichever store the shop uses.
	 *
	 * @param bool $hpos Whether the custom order tables are the authoritative store.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'hpos_modes' )]
	public function test_a_clean_order_is_not_held( bool $hpos ): void {
		$this->hpos( $hpos );

		$order = $this->order( 'buyer@example.org', '20.00' );

		$this->listener()->assessOrder( $order->get_id(), array(), $order );

		self::assertNotSame( OrderScoringListener::HOLD_STATUS, $order->get_status(), 'a clean order was held' );
	}

	/**
	 * Both storage modes, for the data providers.
	 *
	 * @return array<string,array{0:bool}>
	 */
	public static function hpos_modes(): array {
		return array(
			'HPOS off' => array( false ),
			'HPOS on'  => array( true ),
		);
	}

	/**
	 * The checkout guard blocks a spam checkout with a real WooCommerce notice, not a fatal.
	 *
	 * @return void
	 */
	public function test_the_guard_blocks_a_spam_checkout_with_a_real_notice(): void {
		$this->hpos( false );

		// A detector that blocks one known phrase stands in for the scoring stack: what is under test
		// is the guard reaching WooCommerce's notice bag, not the detectors.
		$guard = new WooCheckoutGuard(
			Pipeline::withDetectors(
				array( new PhraseDetector( DetectorKey::fromString( 'test.flagged' ), 'spam.example' ) ),
				DecisionPolicy::defaults()
			),
			new WpRequestFactory( new SystemClock() ),
			new WpTranslator( 'lean-antispam' ),
			new RecordingEventDispatcher()
		);

		// Honeypot filled: the field a human never sees, and the cheapest thing to fake.
		$guard->validate(
			array(
				'order_comments' => 'buy cheap pills at http://spam.example',
				'billing_email'  => 'buyer@example.org',
				'antispam_hp'    => 'http://spam.example',
			),
			null
		);

		$messages = array_map(
			static fn ( array $notice ): string => (string) ( $notice['notice'] ?? '' ),
			\wc_get_notices( 'error' )
		);

		self::assertNotSame( array(), $messages, 'the checkout guard added no WooCommerce notice' );
	}

	/**
	 * Switches the shop between the custom order tables and the classic post store.
	 *
	 * @param bool $on HPOS on.
	 * @return void
	 */
	private function hpos( bool $on ): void {
		\update_option( 'woocommerce_custom_orders_table_enabled', $on ? 'yes' : 'no' );
		\update_option( 'woocommerce_feature_custom_order_tables_enabled', 'yes' );

		// The controller memoises nothing, but the data store filter is attached once at boot.
		\wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
	}

	/**
	 * One real order with a billing address and a total.
	 *
	 * @param string $email Billing address.
	 * @param string $total Order total.
	 * @return \WC_Order
	 */
	private function order( string $email, string $total ): \WC_Order {
		$order = \wc_create_order();

		self::assertInstanceOf( \WC_Order::class, $order, 'WooCommerce did not create an order' );

		$order->set_billing_email( $email );
		$order->set_total( $total );
		$order->save();

		return $order;
	}

	/**
	 * The listener production wires up, on a dataset that knows one disposable domain.
	 *
	 * @return OrderScoringListener
	 */
	private function listener(): OrderScoringListener {
		$clock = new SystemClock();

		return new OrderScoringListener(
			new OrderScorer(),
			new ArrayDatasetProvider( array( 'disposable-domains' => array( 'domain' => array( self::DISPOSABLE ) ) ) ),
			new WpRateLimiter( $clock ),
			new WpDecisionLog( $clock, \wp_salt( 'antispam' ) ),
			new WpTranslator( 'lean-antispam' ),
			\wp_salt( 'antispam' ),
			60
		);
	}

	/**
	 * Checkout decisions the listener really wrote.
	 *
	 * @return int
	 */
	private function checkout_decisions(): int {
		global $wpdb;

		$table = \AntiSpam\Platform\WordPress\Migration\MigrationRunner::table( 'decisions' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE kind = %s", 'checkout' ) );
	}
}
