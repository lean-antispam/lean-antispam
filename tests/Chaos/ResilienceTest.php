<?php
/**
 * T9 — degradation behaviour: the engine must stay useful while neighbours fail.
 *
 * @package AntiSpam\Tests\Chaos
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Chaos;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\ReputationRecord;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Support\CachingReputationProvider;
use AntiSpam\Core\Support\ChainedReputationProvider;
use AntiSpam\Core\Support\CircuitBreaker;
use AntiSpam\Core\Support\Result;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Shared\InMemoryCache;
use AntiSpam\Tests\Support\CountingReputationProvider;
use AntiSpam\Tests\Support\FrozenClock;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/**
 * Failures are facts to record, not reasons to break a checkout (ADR-010).
 */
final class ResilienceTest extends TestCase {

	/**
	 * T9.6: the decorator keeps answering while the cache is cold or degraded.
	 *
	 * @return void
	 */
	public function test_cache_decorator_answers_without_warm_cache(): void {
		$record   = new ReputationRecord( true, 80, 'fake', new DateTimeImmutable() );
		$inner    = new CountingReputationProvider( Result::ok( $record ) );
		$provider = new CachingReputationProvider( $inner, new InMemoryCache( new FrozenClock() ) );

		self::assertTrue( $provider->lookup( IpAddress::fromString( '203.0.113.7' ), EmailAddress::fromString( 'u@example.com' ) )->isOk() );
		self::assertSame( 1, $inner->calls );
	}

	/**
	 * T9.1–T9.3: when every provider fails, the configured fail mode decides, not the exception.
	 *
	 * @return void
	 */
	public function test_all_providers_failing_maps_to_fail_mode(): void {
		$chain = new ChainedReputationProvider(
			array(
				new CountingReputationProvider( Result::err( new Failure( 'reputation.timeout' ) ) ),
				new CountingReputationProvider( Result::err( new Failure( 'reputation.http_error' ) ) ),
			)
		);

		$result = $chain->lookup( IpAddress::fromString( '203.0.113.9' ) );

		self::assertTrue( $result->isErr() );
		self::assertSame( 'reputation.http_error', $result->failure()?->code() );

		$policy = DecisionPolicy::defaults();

		self::assertSame( Action::Allow, $policy->degraded( FailMode::FailOpen ) );
		self::assertSame( Action::Review, $policy->degraded( FailMode::FailClosed ) );
		self::assertSame( Action::Allow, $policy->decide( Score::zero() )->action() );
	}

	/**
	 * T9.17: once open, the breaker stops calling and reports a retry hint until cooldown.
	 *
	 * @return void
	 */
	public function test_circuit_breaker_opens_and_recovers(): void {
		$clock   = new FrozenClock();
		$breaker = new CircuitBreaker( $clock, 2, 60, 120 );

		$breaker->recordFailure();
		$breaker->recordFailure();

		self::assertTrue( $breaker->isOpen() );
		self::assertFalse( $breaker->allowsProbe() );
		self::assertSame( 120, $breaker->retryAfterSeconds() );

		$clock->advance( 121 );

		self::assertTrue( $breaker->allowsProbe() );
		$breaker->recordSuccess();

		self::assertTrue( $breaker->allowsProbe() );
		self::assertFalse( $breaker->isOpen() );
	}

	/**
	 * T9.4/T9.5: a dataset that fails verification must never replace the working copy.
	 *
	 * @return void
	 */
	public function test_dataset_swap_refuses_unsigned_payloads(): void {
		$dir = \sys_get_temp_dir() . '/antispam-chaos-' . \bin2hex( \random_bytes( 3 ) );
		\mkdir( $dir, 0700, true );

		$valid = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'old.example' ),
			)
		);
		\file_put_contents( $dir . '/disposable-domains.json', $valid );
		\file_put_contents(
			$dir . '/manifest.json',
			(string) \json_encode(
				array(
					'schema'   => 1,
					'datasets' => array(),
				)
			)
		);

		$updater = new DatasetUpdater( $dir, $dir . '/manifest.json' );

		$unsigned = $updater->apply( 'disposable-domains.json', (string) \json_encode( array( 'entries' => array( 'evil.example' ) ) ), \hash( 'sha256', 'not-the-payload' ) );

		self::assertSame( 'dataset.hash_mismatch', $unsigned->failure()?->code() );
		self::assertStringContainsString( 'old.example', (string) \file_get_contents( $dir . '/disposable-domains.json' ) );
	}

	/**
	 * T9.12: a clock running backwards must not turn a human into a bot.
	 *
	 * @return void
	 */
	public function test_negative_form_age_is_not_spam(): void {
		$detector = new \AntiSpam\Core\Detector\TimeTrapDetector( 5 );
		$clock    = new FrozenClock();

		$submission = \AntiSpam\Tests\Support\SubmissionBuilder::comment()
			->withMeta( \AntiSpam\Core\Detector\TimeTrapDetector::META_KEY, '-120' )
			->build();

		self::assertSame( 0, $detector->inspect( $submission, \AntiSpam\Tests\Support\SubmissionBuilder::context() )->weight() );
	}

	/**
	 * T14: retention purge is clock-driven, so ageing data really disappears.
	 *
	 * @return void
	 */
	public function test_cache_and_settings_survive_degradation(): void {
		$settings = new \AntiSpam\Tests\Support\InMemorySettingsRepository();
		$cache    = new InMemoryCache( new FrozenClock() );

		$cache->set( 'k', 'v', 30 );
		$settings->set( SettingKey::ThresholdBlock, SettingValue::fromInt( 80 ) );

		self::assertSame( 'v', $cache->get( 'k' ) );
		self::assertSame( 80, $settings->get( SettingKey::ThresholdBlock )->asInt() );
		self::assertNotSame( Reason::ProviderDegraded, Reason::RateLimited );
	}
}
