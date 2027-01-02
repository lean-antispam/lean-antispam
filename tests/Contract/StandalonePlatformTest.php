<?php
/**
 * S9 portability proof: the same Core answers a submission with no WordPress in the process.
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Contract\EventDispatcherInterface;
use AntiSpam\Core\Contract\MigrationInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Core\Contract\TelemetryInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Platform\Standalone\StandaloneBootstrap;
use AntiSpam\Shared\SystemClock;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/**
 * This is the S9 gate: if the standalone adapter needed one change in `src/Core/`, the architecture
 * claim is false. Nothing here is WordPress-aware — the process has no `add_action`, no options, no DB.
 */
#[Group( 'standalone' )]
final class StandalonePlatformTest extends TestCase {

	/**
	 * Settings file for the test.
	 *
	 * @var string
	 */
	private string $settingsPath = '';

	/**
	 * Creates a unique settings path.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->settingsPath = \sys_get_temp_dir() . '/antispam-standalone-' . \bin2hex( \random_bytes( 8 ) ) . '.json';
	}

	/**
	 * Removes the files the bootstrap wrote.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( array( $this->settingsPath, $this->settingsPath . '.tmp' ) as $file ) {
			if ( \is_file( $file ) ) {
				\unlink( $file );
			}
		}

		parent::tearDown();
	}

	/**
	 * Every port the architecture promises is bound, so a host never wires anything by hand.
	 *
	 * @return void
	 */
	public function test_every_port_is_bound(): void {
		$container = $this->bootstrap()->container();

		$ports = array(
			ClockInterface::class,
			CacheInterface::class,
			DnsResolverInterface::class,
			EventDispatcherInterface::class,
			MigrationInterface::class,
			PipelineInterface::class,
			RateLimiterInterface::class,
			ReputationProviderInterface::class,
			SettingsRepositoryInterface::class,
			SuppressionStoreInterface::class,
			TelemetryInterface::class,
			TranslatorInterface::class,
		);

		foreach ( $ports as $port ) {
			self::assertTrue( $container->has( $port ), $port . ' is not bound by the standalone bootstrap.' );
		}
	}

	/**
	 * The same detector set the plugin runs, plus the rate-limit decorator.
	 *
	 * @return void
	 */
	public function test_the_pipeline_carries_the_same_detectors(): void {
		$keys = \array_map( '\strval', $this->bootstrap()->pipeline()->detectorKeys() );

		self::assertSame(
			array( 'disposable_email', 'email_domain', 'honeypot', 'keywords', 'time_trap', 'tor_exit', 'rate_limit' ),
			$keys
		);
	}

	/**
	 * A throwaway address with spam text is escalated without any platform help.
	 *
	 * @return void
	 */
	public function test_a_spam_submission_is_escalated_without_wordpress(): void {
		$decision = $this->bootstrap()->pipeline()->process(
			$this->submission( 'BUY CHEAP PILLS NOW!!! Visit http://spam.example http://spam.example/pills http://spam.example/buy to win a prize', 'bot@mailinator.com' ),
			$this->context()
		);

		self::assertGreaterThanOrEqual( Action::Review->severity(), $decision->action()->severity() );
	}

	/**
	 * A normal comment stays allowed: portability must not mean false positives.
	 *
	 * @return void
	 */
	public function test_a_clean_submission_is_allowed(): void {
		$decision = $this->bootstrap()->pipeline()->process(
			$this->submission( 'Thanks for the write-up — the part about query budgets was the useful one for us.', 'human@example.com' ),
			$this->context()
		);

		self::assertSame( Action::Allow, $decision->action() );
	}

	/**
	 * A salt-less host is refused at wiring time, not silently hashing with an empty key.
	 *
	 * @return void
	 */
	public function test_the_bootstrap_refuses_an_empty_salt(): void {
		$this->expectException( InvalidArgumentException::class );

		StandaloneBootstrap::create( '   ', $this->settingsPath );
	}

	/**
	 * Defaults that protect the site owner: nothing counted, no network call for reputation.
	 *
	 * @return void
	 */
	public function test_telemetry_is_off_and_reputation_makes_no_call(): void {
		$container = $this->bootstrap()->container();

		$telemetry = $container->get( TelemetryInterface::class );
		$provider  = $container->get( ReputationProviderInterface::class );

		self::assertInstanceOf( TelemetryInterface::class, $telemetry );
		self::assertInstanceOf( ReputationProviderInterface::class, $provider );
		self::assertFalse( $telemetry->isEnabled() );
		self::assertSame( 'standalone', $provider->hashCode() );
		self::assertTrue(
			$provider->lookup( IpAddress::fromString( '203.0.113.9' ) )->isErr(),
			'An unconfigured provider must answer "not configured" instead of inventing a record.'
		);
	}

	/**
	 * Wired bootstrap over the test's settings file.
	 *
	 * @return StandaloneBootstrap
	 */
	private function bootstrap(): StandaloneBootstrap {
		return StandaloneBootstrap::create( 'standalone-test-salt', $this->settingsPath );
	}

	/**
	 * Submission shaped like a real comment, with a plausible form age.
	 *
	 * @param string $text Comment text.
	 * @param string $email Author address.
	 * @return Submission
	 */
	private function submission( string $text, string $email ): Submission {
		return new Submission(
			SubmissionId::fromString( 'standalone-1' ),
			SubmissionKind::Comment,
			IpAddress::fromString( '198.51.100.24' ),
			EmailAddress::fromString( $email ),
			UserAgent::fromString( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0' ),
			Content::fromString( $text ),
			array( 'form_age_seconds' => '42' ),
			new DateTimeImmutable( '2026-01-01T00:00:00+00:00' )
		);
	}

	/**
	 * Ambient facts for the submission.
	 *
	 * @return Context
	 */
	private function context(): Context {
		return new Context( 'site-hash', false, 'uk', 'standalone-1', new SystemClock() );
	}
}
