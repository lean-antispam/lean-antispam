<?php
/**
 * Analyser shim for the WordPress test case (T6).
 *
 * The WP test library is not a Composer dependency — bin/wp-tests-env.sh fetches it into the prefix,
 * pinned to the core version — so PHPStan would otherwise see `WP_UnitTestCase` as an unknown class
 * and the integration suite would have to leave the level-9 gate.
 *
 * This file is loaded **only** on the WordPress-free path (tests/bootstrap.php): an integration run
 * boots the real library first, so this declaration is never reached there and cannot shadow it.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

// The names below are WordPress'. `WP_UnitTestCase::_create_temporary_tables()` keeps its underscore,
// the factory classes live here instead of three loose files, and a guarded declaration next to a
// class is the whole point of a shim.
// phpcs:disable PSR2.Methods.MethodDeclaration.Underscore, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- mirrors the WP test library's API.

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	/**
	 * The WordPress test case, as far as the integration suite touches it.
	 */
	class WP_UnitTestCase extends PHPUnit\Framework\TestCase {

		/**
		 * Per-test setup hook (snake_case: the WP suite replaced setUp()).
		 *
		 * @return void
		 */
		public function set_up(): void {}

		/**
		 * Per-test teardown hook.
		 *
		 * @return void
		 */
		public function tear_down(): void {}

		/**
		 * Rewrites `CREATE TABLE` into `CREATE TEMPORARY TABLE` inside the test transaction.
		 *
		 * @param string $query Query WordPress is about to run.
		 * @return string
		 */
		public function _create_temporary_tables( string $query ): string {
			return $query;
		}

		/**
		 * Rewrites `DROP TABLE` into `DROP TEMPORARY TABLE` inside the test transaction.
		 *
		 * @param string $query Query WordPress is about to run.
		 * @return string
		 */
		public function _drop_temporary_tables( string $query ): string {
			return $query;
		}

		/**
		 * The test factory (posts, blogs, users) the suite builds fixtures with.
		 *
		 * @return WP_UnitTest_Factory
		 */
		public static function factory(): WP_UnitTest_Factory {
			return new WP_UnitTest_Factory();
		}
	}
}

if ( ! class_exists( 'WP_UnitTest_Factory' ) ) {
	/**
	 * Subset of the WP test factory the integration suite uses.
	 */
	class WP_UnitTest_Factory {

		/**
		 * Blog factory (multisite tests only).
		 *
		 * @var WP_UnitTest_Factory_For_Blog
		 */
		public $blog;

		/**
		 * User factory.
		 *
		 * @var WP_UnitTest_Factory_For_User
		 */
		public $user;

		/**
		 * Post factory.
		 *
		 * @var WP_UnitTest_Factory_For_Post
		 */
		public $post;

		/**
		 * Wires the sub-factories.
		 */
		public function __construct() {
			$this->blog = new WP_UnitTest_Factory_For_Blog();
			$this->user = new WP_UnitTest_Factory_For_User();
			$this->post = new WP_UnitTest_Factory_For_Post();
		}
	}
}

if ( ! class_exists( 'WP_UnitTest_Factory_For_User' ) ) {
	/**
	 * Creates a user with a role.
	 */
	class WP_UnitTest_Factory_For_User {

		/**
		 * Creates a user and returns its id.
		 *
		 * @param array<string,mixed> $args User arguments.
		 * @return int
		 */
		public function create( array $args = array() ): int {
			// The signature mirrors WP's factory; nothing here is called for real.
			unset( $args );

			return 1;
		}
	}
}

if ( ! class_exists( 'WP_UnitTest_Factory_For_Post' ) ) {
	/**
	 * Creates a post.
	 */
	class WP_UnitTest_Factory_For_Post {

		/**
		 * Creates a post and returns its id.
		 *
		 * @param array<string,mixed> $args Post arguments.
		 * @return int
		 */
		public function create( array $args = array() ): int {
			// The signature mirrors WP's factory; nothing here is called for real.
			unset( $args );

			return 1;
		}
	}
}

if ( ! class_exists( 'WP_UnitTest_Factory_For_Blog' ) ) {
	/**
	 * Creates a site in the network.
	 */
	class WP_UnitTest_Factory_For_Blog {

		/**
		 * Creates a site and returns its id.
		 *
		 * @param array<string,mixed> $args Site arguments.
		 * @return int
		 */
		public function create( array $args = array() ): int {
			// The signature mirrors WP's factory; nothing here is called for real.
			unset( $args );

			return 1;
		}
	}
}

if ( ! function_exists( 'tests_add_filter' ) ) {
	/**
	 * The WP test library's pre-load hook loader.
	 *
	 * @param string   $hook_name     Hook name.
	 * @param callable $callback      Callback.
	 * @param int      $priority      Priority.
	 * @param int      $accepted_args Accepted arguments.
	 * @return void
	 */
	function tests_add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {}
}
