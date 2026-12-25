<?php
/**
 * ADR-077 / ADR-087 — the log screen's paid half: the summary and the one-click allow list.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\DecisionLogPage;
use AntiSpam\Pro\DecisionLogSection;
use AntiSpam\Pro\SuppressHandler;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use AntiSpam\Tests\Support\TestStore;
use Brain\Monkey\Functions;

/**
 * Both halves answer the same question the free screen asks: does this plan sell the shape of the log?
 */
final class ProDecisionLogTest extends WordPressTestCase {

	/**
	 * A salted subject hash.
	 *
	 * @var string
	 */
	private const HASH = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

	/**
	 * Prepares the admin functions the forms and links use.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/admin-post.php' );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'wp_nonce_field' )->alias(
			static function (): void {
				echo '<input type="hidden" name="_wpnonce" value="nonce" />';
			}
		);
	}

	/**
	 * Forgets the fake database and the request flag.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $_GET['antispam-suppressed'] );

		parent::tearDown();
	}

	/**
	 * A log row, as the query returns it.
	 *
	 * @param string $kind Subject kind.
	 * @return array<string,mixed>
	 */
	private function row( string $kind = 'ip' ): array {
		return array(
			'created_at'   => '2026-12-11 10:00:00',
			'kind'         => 'comment',
			'action'       => 'block',
			'score'        => 95,
			'reasons'      => 'honeypot,keywords',
			'subject_hash' => self::HASH,
			'subject_kind' => $kind,
		);
	}

	/**
	 * A handler over an in-memory store.
	 *
	 * @param Entitlement $entitlement Entitlement to answer with.
	 * @return SuppressHandler
	 */
	private function handler( Entitlement $entitlement ): SuppressHandler {
		return new SuppressHandler( new \AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore( new FrozenClock(), 'salt' ), new WpTranslator(), $entitlement );
	}

	/**
	 * A paying plan gets one form per row, carrying the hash the log stored.
	 *
	 * @return void
	 */
	public function test_a_paid_plan_gets_the_form(): void {
		$fragments = $this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ) )->row( array(), $this->row() );

		self::assertCount( 1, $fragments );
		self::assertStringContainsString( 'name="hash" value="' . self::HASH . '"', $fragments[0] );
		self::assertStringContainsString( 'name="kind" value="ip"', $fragments[0] );
		self::assertStringContainsString( 'name="_wpnonce"', $fragments[0] );
		self::assertStringContainsString( SuppressHandler::ACTION, $fragments[0] );
	}

	/**
	 * A free or lapsed plan gets nothing, even for a perfectly good row.
	 *
	 * @return void
	 */
	public function test_a_plan_without_the_row_gets_no_form(): void {
		foreach ( array( Entitlement::free(), Entitlement::of( Plan::Agency, LicenseStatus::Expired ) ) as $entitlement ) {
			self::assertSame( array(), $this->handler( $entitlement )->row( array(), $this->row() ) );
		}
	}

	/**
	 * A row without a subject offers no action that would do nothing.
	 *
	 * @return void
	 */
	public function test_a_row_without_a_subject_offers_nothing(): void {
		$handler = $this->handler( Entitlement::of( Plan::Agency, LicenseStatus::Active ) );

		self::assertSame( array(), $handler->row( array(), $this->row( '' ) ) );

		$broken                 = $this->row();
		$broken['subject_hash'] = 'not-a-hash';

		self::assertSame( array(), $handler->row( array(), $broken ) );
	}

	/**
	 * Earlier filters keep their fragments, and junk in the answer is dropped rather than trusted.
	 *
	 * @return void
	 */
	public function test_earlier_fragments_survive_and_junk_is_dropped(): void {
		$fragments = $this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ) )
			->row( array( '<a href="#">earlier</a>', 42, null ), $this->row() );

		self::assertCount( 2, $fragments );
		self::assertSame( '<a href="#">earlier</a>', $fragments[0] );
	}

	/**
	 * The summary is Studio and above; Solo and Free still see every row, just not the shape.
	 *
	 * @return void
	 */
	public function test_the_summary_follows_the_plan(): void {
		self::assertStringNotContainsString(
			'What the log adds up to',
			$this->section( Entitlement::of( Plan::Solo, LicenseStatus::Active ) ),
			'Solo sells the rows and the allow list, not the summary'
		);
		self::assertStringContainsString(
			'What the log adds up to',
			$this->section( Entitlement::of( Plan::Studio, LicenseStatus::Active ) )
		);
	}

	/**
	 * The redirect from the allow-list click is announced by the half that caused it.
	 *
	 * @return void
	 */
	public function test_the_suppression_notice_comes_from_the_paid_half(): void {
		$_GET['antispam-suppressed'] = '1';

		self::assertStringContainsString(
			'Client added to the allow list.',
			$this->section( Entitlement::free() ),
			'the notice is not a paid feature — it explains what just happened'
		);
	}

	/**
	 * The sentence under the table appears only where the column does.
	 *
	 * @return void
	 */
	public function test_the_footer_follows_the_plan(): void {
		self::assertSame( '', $this->footer( Entitlement::free() ) );
		self::assertNotSame( '', $this->footer( Entitlement::of( Plan::Solo, LicenseStatus::Active ) ) );
	}

	/**
	 * Renders the summary slot.
	 *
	 * @param Entitlement $entitlement Entitlement to answer with.
	 * @return string
	 */
	private function section( Entitlement $entitlement ): string {
		$section = new DecisionLogSection( $this->log(), new WpTranslator(), $entitlement );

		\ob_start();
		$section->render( DecisionLogPage::PER_PAGE );

		return (string) \ob_get_clean();
	}

	/**
	 * Renders the footer slot.
	 *
	 * @param Entitlement $entitlement Entitlement to answer with.
	 * @return string
	 */
	private function footer( Entitlement $entitlement ): string {
		$section = new DecisionLogSection( $this->log(), new WpTranslator(), $entitlement );

		\ob_start();
		$section->footer( 30 );

		return (string) \ob_get_clean();
	}

	/**
	 * Decision log over a database that answers "nothing recorded".
	 *
	 * @return WpDecisionLog
	 */
	private function log(): WpDecisionLog {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fake database is how a unit test drives the query.
		$GLOBALS['wpdb'] = new class() {
			/**
			 * Prefix WordPress would use.
			 *
			 * @var string
			 */
			public $prefix = 'wp_';

			/**
			 * Pretends to prepare.
			 *
			 * @param string $query SQL.
			 * @param mixed  ...$args Bound arguments.
			 * @return string
			 */
			public function prepare( string $query, ...$args ): string {
				unset( $args );

				return $query;
			}

			/**
			 * No rows, whatever was asked.
			 *
			 * @param string $query SQL.
			 * @param string $output Output format.
			 * @return list<array<string,mixed>>
			 */
			public function get_results( string $query, string $output = 'OBJECT' ): array {
				unset( $query, $output );

				return array();
			}
		};

		return new WpDecisionLog( new FrozenClock(), 'salt' );
	}
}
