<?php
/**
 * "Zero outbound HTTP" as an invariant, not a paragraph in the readme (ADR-097, P7.0).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\FunctionCalls;
use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * `src/` may not talk to the network. Two adapters are the documented exceptions, both opt-in and
 * both requiring the site owner to configure a URL or paste a key — without that configuration they
 * exist but never fire.
 *
 * Why a test and not a paragraph: "nothing leaves your site" is the whole product claim (ADR-001/062),
 * and a claim nobody checks is a claim that rots. This gate makes it true or makes CI red.
 */
final class NoOutboundHttpTest extends TestCase {

	/**
	 * Functions that open a connection to somewhere the site owner did not configure.
	 *
	 * @var list<string>
	 */
	private const FORBIDDEN = array(
		'wp_remote_get',
		'wp_remote_post',
		'wp_remote_request',
		'wp_remote_head',
		'wp_safe_remote_get',
		'wp_safe_remote_post',
		'wp_safe_remote_request',
		'curl_init',
		'curl_exec',
		'curl_multi_exec',
		'fsockopen',
		'pfsockopen',
		'stream_socket_client',
		'socket_create',
		'socket_connect',
	);

	/**
	 * Relative paths allowed to contain an outbound call, each with its reason.
	 *
	 * @var array<string,string>
	 */
	private const ALLOWED = array(
		'src/Platform/WordPress/Adapter/WpReputationProvider.php' => 'opt-in reputation provider: fires only when the owner pasted their own API key (ADR-058+).',
		'src/Platform/WordPress/Adapter/WpDatasetFetcher.php'     => 'opt-in dataset channel: fetches the signed manifest from a URL the owner configured (ADR-071/072).',
	);

	/**
	 * No file under `src/` opens a connection, except the two documented opt-in adapters.
	 *
	 * @return void
	 */
	public function test_no_outbound_calls_outside_the_opt_in_adapters(): void {
		$violations = array();

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			$relative = SourceScanner::relativePath( $file );

			if ( \array_key_exists( $relative, self::ALLOWED ) ) {
				continue;
			}

			foreach ( $this->callsIn( $file ) as $call ) {
				$violations[] = $relative . ':' . $call;
			}
		}

		self::assertSame(
			array(),
			$violations,
			"Outbound HTTP is not allowed outside the opt-in adapters:\n" . \implode( "\n", $violations )
		);
	}

	/**
	 * The allowlist must stay honest in both directions.
	 *
	 * A stale entry is the dangerous one: if the adapter stops making the call, the exception silently
	 * becomes permission for whoever edits that file next. A missing entry just fails the test above,
	 * which is loud enough.
	 *
	 * @return void
	 */
	public function test_every_exception_still_makes_the_call_it_is_exempted_for(): void {
		$root = SourceScanner::projectRoot();

		foreach ( \array_keys( self::ALLOWED ) as $relative ) {
			$path = $root . '/' . $relative;

			self::assertFileExists( $path, 'Exempted file no longer exists: ' . $relative );
			self::assertNotSame(
				array(),
				$this->callsIn( $path ),
				'Stale exception in NoOutboundHttpTest::ALLOWED: ' . $relative . ' no longer makes an outbound call.'
			);
		}
	}

	/**
	 * Forbidden calls in one file, as "line name".
	 *
	 * @param string $file Absolute path.
	 * @return list<string>
	 */
	private function callsIn( string $file ): array {
		$found = array();

		foreach ( FunctionCalls::in( $file ) as $call ) {
			if ( \in_array( $call['name'], self::FORBIDDEN, true ) ) {
				$found[] = $call['line'] . ' ' . $call['name'];
			}
		}

		return $found;
	}
}
