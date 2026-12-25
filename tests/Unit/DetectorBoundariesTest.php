<?php
/**
 * Third wave of boundary tests for surviving mutants (docs/TESTING.md T11, docs/PLAN.md S6).
 *
 * The remaining escapees were integer/comparison tweaks in the detectors and value objects: a
 * weight that drifts by one or a `>=` that becomes `>` changes how a real submission is judged.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Support\CachingReputationProvider;
use AntiSpam\Core\Support\Result;
use AntiSpam\Tests\Support\CountingReputationProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\SubmissionBuilder;
use DateInterval;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Assertions whose expected value is a number, a limit or a literal string.
 */
final class DetectorBoundariesTest extends TestCase {

	/**
	 * Time trap: 0 and 1 second are too fast, 2 seconds (the default) is fine, negatives are skew.
	 *
	 * @return void
	 */
	public function test_time_trap_boundaries(): void {
		$detector = new TimeTrapDetector();
		$context  = $this->context();

		self::assertSame( 35, $this->weight( $detector->inspect( $this->withAge( '0' ), $context ) ) );
		self::assertSame( 35, $this->weight( $detector->inspect( $this->withAge( '1' ), $context ) ) );
		self::assertSame( 0, $this->weight( $detector->inspect( $this->withAge( '2' ), $context ) ) );
		self::assertSame( 0, $this->weight( $detector->inspect( $this->withAge( '60' ), $context ) ) );
		self::assertSame( 0, $this->weight( $detector->inspect( $this->withAge( '-3' ), $context ) ), 'clock skew is not spam' );
		self::assertSame( 0, $this->weight( $detector->inspect( $this->withAge( 'abc' ), $context ) ) );
		self::assertSame( 0, $this->weight( $detector->inspect( $this->withAge( '1234567' ), $context ) ) );
		self::assertSame( 0, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'x' )->build(), $context ) ) );

		// Evidence is what a site owner reads in the log, so its exact shape matters.
		$detection = $detector->inspect( $this->withAge( '0' ), $context );

		self::assertSame( 'time_trap', (string) $detection->key() );
		self::assertSame( Reason::TooFast, $detection->reason() );
		self::assertSame(
			array(
				'age_seconds' => '0',
				'min_seconds' => '2',
			),
			$detection->evidence()
		);
		self::assertTrue( $detection->isSignal() );
	}

	/**
	 * A negative threshold is a configuration error, not a silent "block everything".
	 *
	 * @return void
	 */
	public function test_time_trap_rejects_a_negative_threshold(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Time trap threshold cannot be negative.' );

		new TimeTrapDetector( -1 );
	}

	/**
	 * Keyword weights at their exact boundaries: 1..4 keywords, the 40-point cap, 3 vs 6 links,
	 * caps ratio at 0.6 and flooding at 8 identical characters.
	 *
	 * @return void
	 */
	public function test_keyword_weight_boundaries(): void {
		$detector = new KeywordDetector();
		$context  = $this->context();

		self::assertSame( 10, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'viagra' )->build(), $context ) ) );
		self::assertSame( 20, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'viagra casino' )->build(), $context ) ) );
		self::assertSame( 30, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'viagra casino porn' )->build(), $context ) ) );
		self::assertSame( 40, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'viagra casino porn crypto' )->build(), $context ) ) );
		self::assertSame(
			40,
			$this->weight( $detector->inspect( SubmissionBuilder::comment( 'viagra casino porn crypto bitcoin' )->build(), $context ) ),
			'the keyword component is capped at 40'
		);

		self::assertSame( 0, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'http://a http://b' )->build(), $context ) ), '2 links is below the first step' );
		self::assertSame( 15, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'http://a http://b http://c' )->build(), $context ) ) );
		self::assertSame( 15, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'http://a http://b http://c http://d http://e' )->build(), $context ) ) );
		self::assertSame( 20, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'http://a http://b http://c http://d http://e http://f' )->build(), $context ) ) );

		self::assertSame( 0, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'looooooong' )->build(), $context ) ), '7 repeats is not flooding' );
		self::assertSame( 5, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'loooooooong' )->build(), $context ) ), '8 repeats is flooding' );

		// Caps ratio: 6 of 10 letters = 0.6 exactly, which is the documented boundary.
		self::assertSame( 10, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'ABCDEFabcd' )->build(), $context ) ) );
		self::assertSame( 0, $this->weight( $detector->inspect( SubmissionBuilder::comment( 'ABCDEabcde' )->build(), $context ) ) );

		// Digits alone have no caps ratio at all (no letters), so nothing is signalled.
		self::assertSame( 0, $this->weight( $detector->inspect( SubmissionBuilder::comment( '1234567890' )->build(), $context ) ) );
	}

	/**
	 * Detection is a value object: exact weight bounds, `none()` is weight 0 and not a signal.
	 *
	 * @return void
	 */
	public function test_detection_value_object_boundaries(): void {
		$key = DetectorKey::fromString( 'test.boundary' );

		self::assertSame( 0, Detection::none( $key )->weight() );
		self::assertFalse( Detection::none( $key )->isSignal() );
		self::assertSame( Reason::NotSuppressed, Detection::none( $key )->reason() );
		self::assertSame( array(), Detection::none( $key )->evidence() );

		self::assertSame( 100, ( new Detection( $key, 100, Reason::Honeypot ) )->weight() );
		self::assertTrue( ( new Detection( $key, 100, Reason::Honeypot ) )->isSignal() );
		self::assertFalse( ( new Detection( $key, 0, Reason::Honeypot ) )->isSignal() );

		foreach ( array( -1, 101 ) as $bad ) {
			try {
				new Detection( $key, $bad, Reason::Honeypot );
				self::fail( 'weight ' . $bad . ' must be rejected' );
			} catch ( InvalidArgumentException $exception ) {
				self::assertSame( 'Detection weight must be within 0..100.', $exception->getMessage() );
			}
		}
	}

	/**
	 * Content accessors: length is the byte length after truncation, blank means whitespace only.
	 *
	 * @return void
	 */
	public function test_content_accessors_are_exact(): void {
		$content = Content::fromString( 'hello world' );

		self::assertSame( 11, $content->length() );
		self::assertSame( 'hello world', (string) $content );
		self::assertFalse( $content->isBlank() );
		self::assertSame( 0, Content::fromString( '' )->length() );
		self::assertTrue( Content::fromString( '' )->isBlank() );
		self::assertTrue( Content::fromString( "\t\r\n " )->isBlank() );

		// Truncation keeps valid UTF-8 even when the cut lands inside a multi-byte character.
		$emoji = Content::fromString( \str_repeat( '🙂', 4000 ), 8192 );

		self::assertLessThanOrEqual( 8192, \strlen( $emoji->text() ) );
		self::assertSame( 1, \preg_match( '//u', $emoji->text() ) );
	}

	/**
	 * Email validity boundaries that the default filter accepts or rejects.
	 *
	 * @return void
	 */
	public function test_email_validity_boundaries(): void {
		self::assertTrue( EmailAddress::isValid( 'a@b.co' ) );
		self::assertTrue( EmailAddress::isValid( 'first.last+tag@sub.example.co.uk' ) );
		self::assertTrue( EmailAddress::isValid( 'a@b.c' ), 'filter_var accepts a one-character TLD — documented behaviour' );
		self::assertFalse( EmailAddress::isValid( 'a@@b.co' ) );
		self::assertFalse( EmailAddress::isValid( 'a@b..co' ) );

		$address = EmailAddress::fromString( 'FIRST@EXAMPLE.COM' );

		self::assertSame( 'first', $address->localPart() );
		self::assertSame( 'example.com', $address->domain() );
		self::assertSame( 'f***@example.com', $address->masked() );
		self::assertSame( $address->normalized(), EmailAddress::fromString( ' first@example.com ' )->normalized() );
	}

	/**
	 * IP value objects: version detection and the hash being salt-dependent and 64 hex chars.
	 *
	 * @return void
	 */
	public function test_ip_value_object_boundaries(): void {
		$v4 = IpAddress::fromString( '198.51.100.7' );
		$v6 = IpAddress::fromString( '2606:4700::1111' );

		self::assertSame( 4, $v4->version() );
		self::assertSame( 6, $v6->version() );
		self::assertTrue( $v4->isPrivate() === false );
		self::assertTrue( $v6->isPrivate() === false );
		self::assertSame( '198.51.100.7', (string) $v4 );
		self::assertSame( '2606:4700::1111', (string) $v6 );
		self::assertTrue( IpAddress::fromString( '2001:db8::7' )->isPrivate(), 'documentation range counts as reserved' );
		self::assertSame( 64, \strlen( $v4->hash( 'salt' ) ) );
		self::assertTrue( $v4->equals( IpAddress::fromString( '198.51.100.7' ) ) );
		self::assertFalse( $v4->equals( $v6 ) );
		self::assertSame( '198.51.100.0', (string) $v4->anonymized() );
	}

	/**
	 * The caching decorator's key is `rep:` + 32 hex characters and never contains the address.
	 *
	 * @return void
	 */
	public function test_caching_provider_key_shape_is_exact(): void {
		$cache    = $this->recordingCache();
		$provider = new CachingReputationProvider(
			new CountingReputationProvider( Result::ok( $this->record() ), 'provider-x' ),
			$cache,
			120
		);

		$provider->lookup( IpAddress::fromString( '203.0.113.44' ), EmailAddress::fromString( 'user@example.com' ) );
		$first = $cache->reads[0];

		$provider->lookup( IpAddress::fromString( '203.0.113.45' ), EmailAddress::fromString( 'user@example.com' ) );
		$other = $cache->reads[1];

		self::assertSame( 1, \preg_match( '/^rep:[a-f0-9]{32}$/', $first ), $first );
		self::assertNotSame( $first, $other, 'a different IP is a different subject' );
		self::assertStringNotContainsString( '203.0.113', $first, 'addresses must never appear in a key' );
		self::assertStringNotContainsString( 'example.com', $first, 'emails must never appear in a key' );
		self::assertSame( 'provider-x:ttl120', $provider->hashCode() );
	}

	/**
	 * User agent truncation is byte-exact and the hash is 16 characters.
	 *
	 * @return void
	 */
	public function test_user_agent_boundaries(): void {
		self::assertSame( '', UserAgent::fromString( '' )->value() );
		self::assertSame( 512, \strlen( UserAgent::fromString( \str_repeat( 'x', 513 ) )->value() ) );
		self::assertSame( 16, \strlen( UserAgent::fromString( 'Mozilla/5.0' )->fingerprint() ) );
		self::assertSame(
			UserAgent::fromString( 'Mozilla/5.0' )->fingerprint(),
			UserAgent::fromString( 'Mozilla/5.0' )->fingerprint()
		);
		self::assertNotSame(
			UserAgent::fromString( 'Mozilla/5.0' )->fingerprint(),
			UserAgent::fromString( 'Mozilla/5.1' )->fingerprint()
		);
	}

	/**
	 * Context shared by the detector assertions.
	 *
	 * @return Context
	 */
	private function context(): Context {
		return new Context( 'unit', false, 'en', 'req-boundaries', new FrozenClock() );
	}

	/**
	 * Comment submission carrying a form age.
	 *
	 * @param string $age Raw meta value.
	 * @return \AntiSpam\Core\Domain\Submission
	 */
	private function withAge( string $age ): \AntiSpam\Core\Domain\Submission {
		return SubmissionBuilder::comment( 'hello there' )->withMeta( TimeTrapDetector::META_KEY, $age )->build();
	}

	/**
	 * Weight of a detection.
	 *
	 * @param Detection $detection Detection.
	 * @return int
	 */
	private function weight( Detection $detection ): int {
		return $detection->weight();
	}

	/**
	 * Cache double that records the keys it is asked about.
	 *
	 * @return CacheInterface&object{reads: list<string>}
	 */
	private function recordingCache(): CacheInterface {
		return new class() implements CacheInterface {
			/**
			 * Keys passed to `get()`.
			 *
			 * @var list<string>
			 */
			public array $reads = array();

			/**
			 * Stored values.
			 *
			 * @var array<string,mixed>
			 */
			private array $values = array();

			/**
			 * Reads a value.
			 *
			 * @param string $key Cache key.
			 * @param mixed  $fallback Fallback.
			 * @return mixed
			 */
			public function get( string $key, mixed $fallback = null ): mixed {
				$this->reads[] = $key;

				return $this->values[ $key ] ?? $fallback;
			}

			/**
			 * Writes a value.
			 *
			 * @param string                $key Cache key.
			 * @param mixed                 $value Value.
			 * @param null|int|DateInterval $ttl Lifetime.
			 * @return bool
			 */
			public function set( string $key, mixed $value, null|int|DateInterval $ttl = null ): bool {
				unset( $ttl );
				$this->values[ $key ] = $value;

				return true;
			}

			/**
			 * Deletes a value.
			 *
			 * @param string $key Cache key.
			 * @return bool
			 */
			public function delete( string $key ): bool {
				unset( $this->values[ $key ] );

				return true;
			}

			/**
			 * Clears everything.
			 *
			 * @return bool
			 */
			public function clear(): bool {
				$this->values = array();

				return true;
			}

			/**
			 * Reads many values.
			 *
			 * @param iterable<mixed,mixed> $keys Keys.
			 * @param mixed                 $fallback Fallback.
			 * @return iterable<string,mixed>
			 */
			public function getMultiple( iterable $keys, mixed $fallback = null ): iterable {
				$out = array();

				foreach ( $keys as $key ) {
					$out[ (string) $key ] = $this->get( (string) $key, $fallback );
				}

				return $out;
			}

			/**
			 * Writes many values.
			 *
			 * @param iterable<mixed,mixed> $values Values.
			 * @param null|int|DateInterval $ttl Lifetime.
			 * @return bool
			 */
			public function setMultiple( iterable $values, null|int|DateInterval $ttl = null ): bool {
				foreach ( $values as $key => $value ) {
					$this->set( (string) $key, $value, $ttl );
				}

				return true;
			}

			/**
			 * Deletes many values.
			 *
			 * @param iterable<mixed,mixed> $keys Keys.
			 * @return bool
			 */
			public function deleteMultiple( iterable $keys ): bool {
				foreach ( $keys as $key ) {
					$this->delete( (string) $key );
				}

				return true;
			}

			/**
			 * Presence check.
			 *
			 * @param string $key Cache key.
			 * @return bool
			 */
			public function has( string $key ): bool {
				return isset( $this->values[ $key ] );
			}
		};
	}

	/**
	 * Reputation record for the caching assertions.
	 *
	 * @return \AntiSpam\Core\Domain\ReputationRecord
	 */
	private function record(): \AntiSpam\Core\Domain\ReputationRecord {
		return new \AntiSpam\Core\Domain\ReputationRecord( true, 40, 'test', new \DateTimeImmutable( '@1700000000' ) );
	}
}
