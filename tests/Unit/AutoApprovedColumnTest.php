<?php
/**
 * ADR-244 — the paid half of the auto-approval: the badge on the comments list and the way back.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Hook\CommentGuard;
use AntiSpam\Pro\AutoApprovedColumn;
use AntiSpam\Pro\UnapproveHandler;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Brain\Monkey\Filters;
use RuntimeException;

/**
 * One column, one row action, one handler — gated by the plan, never by the comment.
 */
final class AutoApprovedColumnTest extends WordPressTestCase {

	/**
	 * Stubs the request reader needs plus the shared WordPress functions.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_key' )->alias(
			static fn ( string $key ): string => (string) \preg_replace( '/[^a-z0-9_\-]/', '', \strtolower( $key ) )
		);
	}

	/**
	 * The fake request is torn down so no other test sees it.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_GET = array();

		parent::tearDown();
	}

	/**
	 * The column exists for a plan that sells it and nowhere else.
	 *
	 * @return void
	 */
	public function test_the_column_is_a_paid_surface(): void {
		Filters\expectAdded( 'manage_edit-comments_columns' )->never();
		( new AutoApprovedColumn( new WpTranslator(), $this->entitlement( Plan::Free ) ) )->register();

		Filters\expectAdded( 'manage_edit-comments_columns' )->once();
		Actions\expectAdded( 'manage_comments_custom_column' )->once();
		Filters\expectAdded( 'comment_row_actions' )->once();
		( new AutoApprovedColumn( new WpTranslator(), $this->entitlement( Plan::Studio ) ) )->register();

		$paid = new AutoApprovedColumn( new WpTranslator(), $this->entitlement( Plan::Studio ) );

		self::assertArrayHasKey( AutoApprovedColumn::COLUMN, $paid->column( array( 'author' => 'Author' ) ) );
	}

	/**
	 * The badge is printed for a comment the rule approved and for no other.
	 *
	 * @return void
	 */
	public function test_the_badge_marks_only_auto_approved_comments(): void {
		Functions\when( 'get_comment_meta' )->alias(
			static fn ( int $id, string $key ): string => ( 7 === $id && CommentGuard::META === $key ) ? '1' : ''
		);

		$column = new AutoApprovedColumn( new WpTranslator(), $this->entitlement( Plan::Studio ) );

		\ob_start();
		$column->render( AutoApprovedColumn::COLUMN, 7 );
		$marked = (string) \ob_get_clean();

		self::assertStringContainsString( 'las-pill', $marked );
		self::assertStringContainsString( 'Verified locally', $marked );

		\ob_start();
		$column->render( AutoApprovedColumn::COLUMN, 8 );
		$plain = (string) \ob_get_clean();

		self::assertSame( '', $plain );
	}

	/**
	 * The one action offered is the undo, and only on a comment the rule approved.
	 *
	 * @return void
	 */
	public function test_the_row_action_is_the_undo(): void {
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce-1' );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'get_comment_meta' )->alias(
			static fn ( int $id ): string => 7 === $id ? '1' : ''
		);

		$column = new AutoApprovedColumn( new WpTranslator(), $this->entitlement( Plan::Studio ) );
		$marked = $column->rowAction( array(), (object) array( 'comment_ID' => 7 ) );

		self::assertStringContainsString( 'action=' . AutoApprovedColumn::ACTION, $marked['antispam-unapprove'] );
		self::assertStringContainsString( 'comment=7', $marked['antispam-unapprove'] );

		self::assertSame( array(), $column->rowAction( array(), (object) array( 'comment_ID' => 8 ) ) );
	}

	/**
	 * A comment the rule did not approve is never touched by the handler.
	 *
	 * @return void
	 */
	public function test_the_handler_skips_a_comment_the_rule_did_not_approve(): void {
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias(
			static function ( mixed $first, mixed $second = '', mixed $third = '' ): string {
				if ( \is_array( $first ) ) {
					return (string) $second . '?' . \http_build_query( $first );
				}

				return (string) $third . '?' . (string) $first . '=' . (string) $second;
			}
		);
		Functions\when( 'get_comment_meta' )->justReturn( '' );

		$redirect = '';

		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);

		$_GET = array( 'comment' => '7' );

		$this->handler()->handle();

		self::assertStringContainsString( 'antispam-unapproved=skipped', $redirect );
	}

	/**
	 * Capability first: a user who may not moderate never reaches the write.
	 *
	 * @return void
	 */
	public function test_the_handler_refuses_without_the_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_die' )->alias(
			static function (): void {
				throw new RuntimeException( 'wp_die' );
			}
		);

		try {
			$this->handler()->handle();
			self::fail( 'the handler ran without the capability' );
		} catch ( RuntimeException $expected ) {
			unset( $expected );
		}

		self::assertTrue( true );
	}

	/**
	 * Handler wired to a plan that sells the column.
	 *
	 * @return UnapproveHandler
	 */
	private function handler(): UnapproveHandler {
		return new UnapproveHandler(
			null,
			new WpTranslator(),
			$this->entitlement( Plan::Studio ),
			new WpRequestReader()
		);
	}

	/**
	 * Entitlement for a plan.
	 *
	 * @param Plan $plan Plan.
	 * @return Entitlement
	 */
	private function entitlement( Plan $plan ): Entitlement {
		return Entitlement::of( $plan, LicenseStatus::Active, 1 );
	}
}
