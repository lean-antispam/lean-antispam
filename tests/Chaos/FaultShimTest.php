<?php
/**
 * Fault-shim suite: the ports fail like a network does (docs/TESTING.md T9.2, T9.3, T9.6, T9.8, T9.15, T9.16).
 *
 * @package AntiSpam\Tests\Chaos
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Chaos;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Support\CachingReputationProvider;
use AntiSpam\Core\Support\ChainedReputationProvider;
use AntiSpam\Tests\Support\FaultShimReputationProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\SubmissionBuilder;
use DateInterval;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A broken upstream must cost one attempt, not a retry storm, and must never poison the cache.
 */
final class FaultShimTest extends TestCase {

	/**
	 * T9.2/T9.3: every failing lookup costs exactly one attempt per provider, with no sleeps.
	 *
	 * @return void
	 */
	public function test_failing_providers_are_not_retried(): void {
		$timeout = new FaultShimReputationProvider( 'timeout', 'upstream-a' );
		$dns     = new FaultShimReputationProvider( 'dns', 'upstream-b' );
		$chain   = new ChainedReputationProvider( array( $timeout, $dns ) );

		$started = \hrtime( true );

		for ( $i = 0; $i < 50; $i++ ) {
			$result = $chain->lookup( IpAddress::fromString( '203.0.113.10' ) );

			self::assertTrue( $result->isErr() );
		}

		$elapsed_ms = ( \hrtime( true ) - $started ) / 1_000_000;

		// One attempt each per lookup: no retry loop, no backoff sleep inside the port.
		self::assertSame( 50, $timeout->calls );
		self::assertSame( 50, $dns->calls );
		// 100 failing lookups in well under a second: nothing sleeps or spins.
		self::assertLessThan( 1000.0, $elapsed_ms );
	}

	/**
	 * T9.3: a transport exception escapes the provider, so the adapter (not Core) owns the catch.
	 *
	 * @return void
	 */
	public function test_transport_exception_is_not_swallowed_by_decorators(): void {
		$provider = new CachingReputationProvider(
			new FaultShimReputationProvider( 'tls', 'upstream-tls', true ),
			$this->spyCache()
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'transport: tls' );

		$provider->lookup( IpAddress::fromString( '203.0.113.11' ) );
	}

	/**
	 * T9.6: a cache entry of the wrong type is ignored and the answer is recomputed.
	 *
	 * @return void
	 */
	public function test_poisoned_cache_value_is_recomputed(): void {
		$cache = $this->spyCache();
		$inner = new FaultShimReputationProvider( 'garbage', 'upstream-poisoned' );
		// Failures are not cached at all, so a warm cache with junk under our key is the worst case.
		$cache->set( $this->expectedKey( 'upstream-poisoned', 86400 ), 'not-a-record' );

		$provider = new CachingReputationProvider( $inner, $cache, 86400 );

		self::assertTrue( $provider->lookup( IpAddress::fromString( '203.0.113.12' ) )->isErr() );
		self::assertSame( 1, $inner->calls, 'a wrong-typed cache entry must not satisfy the lookup' );
	}

	/**
	 * T9.6: cache keys are namespaced per provider, so one provider never reads another's data.
	 *
	 * @return void
	 */
	public function test_cache_keys_are_not_shared_between_providers(): void {
		$cache = $this->spyCache();

		( new CachingReputationProvider( new FaultShimReputationProvider( 'http', 'upstream-one' ), $cache ) )
			->lookup( IpAddress::fromString( '203.0.113.13' ) );
		( new CachingReputationProvider( new FaultShimReputationProvider( 'http', 'upstream-two' ), $cache ) )
			->lookup( IpAddress::fromString( '203.0.113.13' ) );

		self::assertGreaterThanOrEqual( 2, \count( $cache->reads ) );
		self::assertNotSame( $cache->reads[0], $cache->reads[1] );
	}

	/**
	 * T9.8: a 10 MB body is truncated to the documented budget instead of exploding memory.
	 *
	 * @return void
	 */
	public function test_giant_body_is_truncated(): void {
		$content = Content::fromString( \str_repeat( 'a', 10 * 1024 * 1024 ) );

		self::assertLessThanOrEqual( Content::DEFAULT_MAX_BYTES, \strlen( $content->text() ) );
		self::assertSame( 1, \preg_match( '//u', $content->text() ), 'truncation must keep valid UTF-8' );
	}

	/**
	 * T9.15: emoji, RTL, zero-width joiners and base64 blobs score deterministically.
	 *
	 * @return void
	 */
	public function test_unicode_and_encoded_payloads_are_scored_deterministically(): void {
		$pipeline = Pipeline::withDetectors(
			array(
				new HoneypotDetector(),
				new KeywordDetector(),
			)
		);

		$payloads = array(
			'Здравейте! 👋 Це тест з zero-width: ​‌‍﻿ символом.',
			'مرحبا بالعالم — نص عربي طويل بلا معنى لاختبار الاستقرار.',
			'base64: ' . \base64_encode( \str_repeat( 'spam ', 200 ) ),
			'👨‍👩‍👧‍👦 🏳️‍🌈 🇺🇦 ' . "\u{202E}reversed",
		);

		$context  = new Context( 'chaos', false, 'uk', 'req-chaos', new FrozenClock() );
		$decision = null;

		foreach ( $payloads as $payload ) {
			$submission = SubmissionBuilder::comment( $payload )->withIp( '203.0.113.20' )->build();
			$decision   = $pipeline->process( $submission, $context );

			// Same input, same verdict: no exception, no dependence on locale or encoding.
			self::assertSame(
				$decision->score()->value(),
				$pipeline->process( $submission, $context )->score()->value()
			);
		}

		self::assertNotNull( $decision );
	}

	/**
	 * T9.16: 1 000 form fields and a giant header are accepted, truncated and scored.
	 *
	 * @return void
	 */
	public function test_many_fields_and_giant_header_do_not_break_scoring(): void {
		$builder = SubmissionBuilder::comment( 'legit comment' );

		for ( $i = 0; $i < 1000; $i++ ) {
			$builder = $builder->withMeta( 'field_' . $i, \str_repeat( 'x', 32 ) );
		}

		$submission = $builder->build();
		$userAgent  = UserAgent::fromString( \str_repeat( 'A', 100_000 ) );

		self::assertLessThanOrEqual( 512, \strlen( $userAgent->value() ) );
		self::assertSame( 'x', \substr( (string) $submission->meta( 'field_999' ), 0, 1 ) );

		$decision = Pipeline::withDetectors( array( new HoneypotDetector() ) )->process(
			$submission,
			new Context( 'chaos', false, 'en', 'req-fields', new FrozenClock() )
		);

		self::assertSame( \AntiSpam\Core\Domain\Action::Allow, $decision->action() );
	}

	/**
	 * Cache double that records every key it is asked about.
	 *
	 * @return CacheInterface&object{reads: list<string>}
	 */
	private function spyCache(): CacheInterface {
		return new class() implements CacheInterface {
			/**
			 * Keys passed to `get()`, in order.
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
			 * Reads several values.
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
			 * Writes several values.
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
			 * Deletes several values.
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
			 * PSR-16 presence check.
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
	 * Cache key the decorator should use for a provider identity at a TTL.
	 *
	 * @param string $identity Provider identity.
	 * @param int    $ttl Cache lifetime.
	 * @return string
	 */
	private function expectedKey( string $identity, int $ttl ): string {
		$cache = $this->spyCache();

		( new CachingReputationProvider( new FaultShimReputationProvider( 'garbage', $identity ), $cache, $ttl ) )
			->lookup( IpAddress::fromString( '203.0.113.99' ) );

		return $cache->reads[0];
	}
}
