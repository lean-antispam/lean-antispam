<?php
/**
 * ADR-116 §7.3 item 8: the public mirror gate — a tree that claims to be the free repository must not
 * carry the paid half, the mint tooling or the internal strategy documents.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Drives bin/public-tree-check.sh against small fixture trees.
 */
final class PublicTreeCheckTest extends TestCase {

	/**
	 * Root of the fixtures for one test.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Skips on a host that cannot run processes, and creates a temp directory otherwise.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! \function_exists( 'exec' ) ) {
			self::markTestSkipped( 'exec() is disabled: the mirror gate cannot be driven from this host.' );
		}

		$this->dir = \sys_get_temp_dir() . '/antispam-mirror-' . \bin2hex( \random_bytes( 4 ) );
		\mkdir( $this->dir, 0700, true );
	}

	/**
	 * Removes the fixture tree.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( '' !== $this->dir && \is_dir( $this->dir ) ) {
			$this->remove( $this->dir );
		}
	}

	/**
	 * Runs the gate against the fixture tree.
	 *
	 * @return array{0:int,1:string} Exit status and combined output.
	 */
	private function check(): array {
		$output = array();
		$status = 0;

		\exec(
			\escapeshellarg( ANTISPAM_ROOT . '/bin/public-tree-check.sh' ) . ' ' . \escapeshellarg( $this->dir ) . ' 2>&1',
			$output,
			$status
		);

		return array( $status, \implode( "\n", $output ) );
	}

	/**
	 * Writes one fixture file, creating the directories it needs.
	 *
	 * @param string $relative Path inside the fixture tree.
	 * @param string $contents File body.
	 * @return void
	 */
	private function put( string $relative, string $contents ): void {
		$path = $this->dir . '/' . $relative;

		if ( ! \is_dir( \dirname( $path ) ) ) {
			\mkdir( \dirname( $path ), 0700, true );
		}

		\file_put_contents( $path, $contents );
	}

	/**
	 * Removes a directory tree.
	 *
	 * @param string $path Directory to remove.
	 * @return void
	 */
	private function remove( string $path ): void {
		foreach ( (array) \scandir( $path ) as $entry ) {
			if ( ! \is_string( $entry ) || '.' === $entry || '..' === $entry ) {
				continue;
			}

			$child = $path . '/' . $entry;

			if ( \is_dir( $child ) ) {
				$this->remove( $child );
			} else {
				\unlink( $child );
			}
		}

		\rmdir( $path );
	}

	/**
	 * A tree with free code, tests that mention the add-on, and public docs passes.
	 *
	 * @return void
	 */
	public function test_a_clean_free_tree_passes(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n// free code\n" );
		$this->put( 'lean-antispam.php', "<?php\n" );
		$this->put( 'tests/Unit/ProTest.php', "<?php\nuse AntiSpam\\Pro\\PlanTable;\n" );
		$this->put( 'docs/ARCHITECTURE.md', "# Architecture\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( 'OK', $output );
	}

	/**
	 * The paid half appearing in the tree is the one thing the gate exists for.
	 *
	 * @return void
	 */
	public function test_the_addon_directory_fails_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( 'pro/lean-antispam-pro.php', "<?php\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'pro/ is present', $output );
	}

	/**
	 * Key-minting tools never travel with the free plugin.
	 *
	 * @return void
	 */
	public function test_mint_tooling_fails_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( 'bin/lib/license-mint.php', "<?php\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'bin/lib/license-mint.php', $output );
	}

	/**
	 * Shipped code that names the add-on or the private key fails the gate.
	 *
	 * @return void
	 */
	public function test_paid_references_in_shipped_code_fail_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\nuse AntiSpam\\Pro\\PlanTable;\n" );
		$this->put( 'src/Platform/Secret.php', "<?php\n// ANTISPAM_LICENSE_PRIVATE_KEY\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'src/Core/Thing.php', $output );
		self::assertStringContainsString( 'src/Platform/Secret.php', $output );
	}

	/**
	 * The vendor's own server tooling may name the key — `bin/` is not scanned by content.
	 *
	 * Only the code a customer installs is scanned, and `bin/` is not shipped in the artifact.
	 *
	 * @return void
	 */
	public function test_server_tooling_under_bin_is_not_scanned(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( 'bin/release-check.sh', "#!/usr/bin/env bash\n# ANTISPAM_LICENSE_PRIVATE_KEY\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 0, $status, $output );
	}

	/**
	 * Server-side scripts are not on the whitelist: the webhook, provisioner and ledger tools stay private.
	 *
	 * @return void
	 */
	public function test_server_scripts_outside_the_whitelist_fail_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( 'bin/dns-switch.sh', "#!/usr/bin/env bash\n" );
		$this->put( 'bin/reissue-license.php', "<?php\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'bin/dns-switch.sh', $output );
		self::assertStringContainsString( 'bin/reissue-license.php', $output );
	}

	/**
	 * The payment site and the server templates live in the private repository only (ADR-123).
	 *
	 * @return void
	 */
	public function test_site_and_deploy_directories_fail_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( 'site/index.html', "<html></html>\n" );
		$this->put( 'deploy/cloud-init.yaml', "packages: []\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'site/ is present', $output );
		self::assertStringContainsString( 'deploy/ is present', $output );
	}

	/**
	 * Agent, IDE and local-environment leftovers never reach the public tree.
	 *
	 * @return void
	 */
	public function test_agent_and_ide_leftovers_fail_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( '.reasonix/settings.json', "{}\n" );
		$this->put( 'reasonix.toml', "[permissions]\n" );
		$this->put( '.idea/workspace.xml', "<project/>\n" );
		$this->put( 'docker-compose.yml', "services: {}\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( '.reasonix', $output );
		self::assertStringContainsString( 'reasonix.toml', $output );
		self::assertStringContainsString( '.idea', $output );
		self::assertStringContainsString( 'docker-compose.yml', $output );
	}

	/**
	 * Generated build and dependency directories are refused wherever they appear.
	 *
	 * @return void
	 */
	public function test_build_and_dependency_leftovers_fail_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( 'test-results/report.txt', "ok\n" );
		$this->put( 'src/node_modules/left-pad/index.js', "module.exports = 1;\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'test-results', $output );
		self::assertStringContainsString( 'node_modules', $output );
	}

	/**
	 * Internal strategy documents are not part of the public tree (§7.1).
	 *
	 * @return void
	 */
	public function test_internal_documents_fail_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( 'docs/PLAN.md', "# PLAN\n" );
		$this->put( 'docs/REPO-PLAN.md', "# REPO-PLAN\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'docs/PLAN.md', $output );
		self::assertStringContainsString( 'docs/REPO-PLAN.md', $output );
	}

	/**
	 * Tests of private tooling never ship: the key minting, Paddle and site code is not in the tree.
	 *
	 * @return void
	 */
	public function test_tests_of_private_tooling_fail_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( 'tests/Unit/LicenseIssuanceTest.php', "<?php\n" );
		$this->put( 'tests/Unit/NodeTypesTest.php', "<?php\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( 'tests/Unit/LicenseIssuanceTest.php', $output );
		self::assertStringContainsString( 'tests/Unit/NodeTypesTest.php', $output );
	}

	/**
	 * `matrix.yml` ships with `ci.yml`: the nightly T12 cross runs on the mirror's free minutes, and
	 * both matrix jobs are gated on `vars.PUBLIC_TREE == 'true'`, so the private monorepo is a no-op.
	 *
	 * @return void
	 */
	public function test_the_matrix_workflow_ships_with_ci(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( '.github/workflows/ci.yml', "name: ci\n" );
		$this->put( '.github/workflows/matrix.yml', "name: matrix\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 0, $status, $output );
	}

	/**
	 * Workflows other than `ci.yml` and `matrix.yml` stay private — `site.yml`/`release.yml`/`ops.yml`
	 * carry deploy wiring.
	 *
	 * @return void
	 */
	public function test_private_workflows_fail_the_gate(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( '.github/workflows/ci.yml', "name: ci\n" );
		$this->put( '.github/workflows/matrix.yml', "name: matrix\n" );
		$this->put( '.github/workflows/site.yml', "name: site\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( '.github/workflows/site.yml', $output );
	}

	/**
	 * Dependabot stays private: the public tree is rebuilt as a single orphan commit from private `main`,
	 * so a dependency PR against it can never merge — it would only open dead branches there.
	 *
	 * @return void
	 */
	public function test_dependabot_config_stays_private(): void {
		$this->put( 'src/Core/Thing.php', "<?php\n" );
		$this->put( '.github/workflows/ci.yml', "name: ci\n" );
		$this->put( '.github/dependabot.yml', "version: 2\n" );

		[ $status, $output ] = $this->check();

		self::assertSame( 1, $status );
		self::assertStringContainsString( '.github/dependabot.yml', $output );
	}
}
