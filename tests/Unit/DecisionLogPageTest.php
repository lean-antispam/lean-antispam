<?php
/**
 * ADR-076 / ADR-087 — the free log screen: a table of decisions, and the three hooks an add-on needs.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Admin\DecisionLogPage;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * Seeing your own log is the base product; the shapes an add-on sells are tested in ProDecisionLogTest.
 */
final class DecisionLogPageTest extends WordPressTestCase {

	/**
	 * A salted subject hash.
	 *
	 * @var string
	 */
	private const HASH = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

	/**
	 * Rows the fake database answers with.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $rows = array();

	/**
	 * Prepares the fake database and the admin request.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'esc_html' )->returnArg();
	}

	/**
	 * Forgets the fake database.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );

		parent::tearDown();
	}

	/**
	 * A row, as the query returns it.
	 *
	 * @param string $kind Subject kind, empty when the row has none.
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
	 * A log row and no add-on: no action column, and no form that would do nothing.
	 *
	 * @return void
	 */
	public function test_a_log_without_an_add_on_has_no_action_column(): void {
		$this->rows = array( $this->row() );

		$html = $this->render();

		self::assertStringContainsString( 'honeypot,keywords', $html );
		self::assertStringNotContainsString( 'Allow list', $html, 'the column belongs to whoever can act on a row' );
		self::assertStringNotContainsString( '<form', $html );
	}

	/**
	 * When a filter answers, the column and the fragment appear — escaped through `wp_kses_post`.
	 *
	 * @return void
	 */
	public function test_a_filter_answer_adds_the_column_and_the_markup(): void {
		$this->rows = array( $this->row() );

		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value = null ): mixed {
				return DecisionLogPage::ROW_ACTIONS_HOOK === $hook ? array( '<button class="button">Act</button>' ) : $value;
			}
		);

		$html = $this->render();

		self::assertStringContainsString( 'Allow list', $html );
		self::assertStringContainsString( '<button class="button">Act</button>', $html );
	}

	/**
	 * A malformed answer is not allowed to add a column, let alone markup.
	 *
	 * @return void
	 */
	public function test_a_malformed_answer_adds_nothing(): void {
		$this->rows = array( $this->row() );

		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value = null ): mixed {
				return DecisionLogPage::ROW_ACTIONS_HOOK === $hook ? array( '', 42, null, array( 'nested' ) ) : $value;
			}
		);

		$html = $this->render();

		self::assertStringNotContainsString( 'Allow list', $html );
	}

	/**
	 * An empty log says so instead of rendering an empty table.
	 *
	 * @return void
	 */
	public function test_an_empty_log_says_so(): void {
		$this->rows = array();

		self::assertStringContainsString( 'No decisions recorded yet.', $this->render() );
	}

	/**
	 * The add-on registers on the free screen's published hook names, so the two cannot drift.
	 *
	 * @return void
	 */
	public function test_the_hook_names_are_the_published_contract(): void {
		self::assertSame( 'antispam_decision_log_section', DecisionLogPage::SECTION_HOOK );
		self::assertSame( 'antispam_decision_log_row_actions', DecisionLogPage::ROW_ACTIONS_HOOK );
		self::assertSame( 'antispam_decision_log_footer', DecisionLogPage::FOOTER_HOOK );
	}

	/**
	 * Renders the page with a fake `$wpdb` behind the log.
	 *
	 * @return string
	 */
	private function render(): string {
		$rows = $this->rows;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fake database is how a unit test drives the query.
		$GLOBALS['wpdb'] = new class( $rows ) {
			/**
			 * Rows to answer with.
			 *
			 * @var list<array<string,mixed>>
			 */
			private array $rows;

			/**
			 * Stores the rows.
			 *
			 * @param list<array<string,mixed>> $rows Rows.
			 */
			public function __construct( array $rows ) {
				$this->rows = $rows;
			}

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
			 * Answers with the prepared rows.
			 *
			 * @param string $query SQL.
			 * @param string $output Output format.
			 * @return list<array<string,mixed>>
			 */
			public function get_results( string $query, string $output = 'OBJECT' ): array {
				unset( $query, $output );

				return $this->rows;
			}
		};

		$page = new DecisionLogPage( new WpDecisionLog( new FrozenClock(), 'salt' ), new WpTranslator() );

		\ob_start();
		$page->render();

		return (string) \ob_get_clean();
	}
}
