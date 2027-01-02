<?php
/**
 * ADR-081 — a release artifact is signed with the same primitive as a licence key.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Shared\ReleaseSignature;
use PHPUnit\Framework\TestCase;

/**
 * Sign, verify, and refuse: the three outcomes the release gate depends on.
 */
final class ReleaseSignatureTest extends TestCase {

	/**
	 * Temporary directory holding the fake artifacts.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Creates the working directory.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! ReleaseSignature::isAvailable() ) {
			self::markTestSkipped( 'ext-sodium is unavailable: signing cannot be exercised here.' );
		}

		$this->dir = \sys_get_temp_dir() . '/antispam-release-' . \bin2hex( \random_bytes( 4 ) );
		\mkdir( $this->dir, 0700, true );
	}

	/**
	 * Removes it.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( (array) \glob( $this->dir . '/*' ) as $file ) {
			if ( \is_string( $file ) && \is_file( $file ) ) {
				\unlink( $file );
			}
		}

		if ( '' !== $this->dir && \is_dir( $this->dir ) ) {
			\rmdir( $this->dir );
		}

		parent::tearDown();
	}

	/**
	 * A signed artifact verifies with the matching public key — and only with it.
	 *
	 * @return void
	 */
	public function test_a_signed_artifact_verifies_with_its_own_key(): void {
		$keypair = ReleaseSignature::keygen();
		$other   = ReleaseSignature::keygen();

		self::assertNotNull( $keypair );
		self::assertNotNull( $other );

		$artifact  = $this->artifact( 'plugin build' );
		$signature = ReleaseSignature::signFile( $artifact, $keypair['secret'] );

		self::assertNotNull( $signature );
		self::assertTrue( ReleaseSignature::verifyFile( $artifact, $signature, $keypair['public'] ) );
		self::assertFalse( ReleaseSignature::verifyFile( $artifact, $signature, $other['public'] ), 'another key must not accept our build' );
	}

	/**
	 * One changed byte invalidates the signature: that is the whole point.
	 *
	 * @return void
	 */
	public function test_a_tampered_artifact_does_not_verify(): void {
		$keypair = ReleaseSignature::keygen();

		self::assertNotNull( $keypair );

		$artifact  = $this->artifact( 'plugin build' );
		$signature = ReleaseSignature::signFile( $artifact, $keypair['secret'] );

		self::assertNotNull( $signature );

		\file_put_contents( $artifact, 'plugin build, plus a backdoor' );

		self::assertFalse( ReleaseSignature::verifyFile( $artifact, $signature, $keypair['public'] ) );
	}

	/**
	 * Garbage in, false out — never an exception on a download page.
	 *
	 * @return void
	 */
	public function test_malformed_input_is_refused(): void {
		$keypair = ReleaseSignature::keygen();

		self::assertNotNull( $keypair );

		$artifact = $this->artifact( 'plugin build' );

		self::assertFalse( ReleaseSignature::verifyFile( $artifact, '', $keypair['public'] ) );
		self::assertFalse( ReleaseSignature::verifyFile( $artifact, 'not-base64url!', $keypair['public'] ) );
		self::assertFalse( ReleaseSignature::verifyFile( $artifact, 'AAAA', $keypair['public'] ) );
		self::assertNull( ReleaseSignature::signFile( $artifact, 'not-a-key' ) );
		self::assertNull( ReleaseSignature::signFile( $this->dir . '/missing.zip', $keypair['secret'] ) );
	}

	/**
	 * `SHA256SUMS` lists every artifact, sorted by name, and nothing when it cannot read them.
	 *
	 * @return void
	 */
	public function test_checksums_are_sorted_and_complete(): void {
		$second = $this->artifact( 'second', 'b.zip' );
		$first  = $this->artifact( 'first', 'a.zip' );

		$sums = ReleaseSignature::checksums(
			array(
				'b.zip' => $second,
				'a.zip' => $first,
			)
		);

		self::assertSame(
			\hash_file( 'sha256', $first ) . '  a.zip' . "\n" . \hash_file( 'sha256', $second ) . '  b.zip' . "\n",
			$sums
		);
		self::assertSame( '', ReleaseSignature::checksums( array( 'gone.zip' => $this->dir . '/gone.zip' ) ) );
	}

	/**
	 * Writes a fake artifact.
	 *
	 * @param string $body Contents.
	 * @param string $name File name.
	 * @return string Absolute path.
	 */
	private function artifact( string $body, string $name = 'lean-antispam-1.2.0.zip' ): string {
		$path = $this->dir . '/' . $name;

		\file_put_contents( $path, $body );

		return $path;
	}
}
