<?php
/**
 * ADR-246 — the hosted HTTP surface: signature, window, idempotency, quota, body limits, and the one
 * claim that makes it more than a second engine: the answer equals the local pipeline's on the same
 * input.
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Hosted\Gateway;
use AntiSpam\Hosted\KeyRing;
use AntiSpam\Hosted\Request;
use AntiSpam\Hosted\Response;
use AntiSpam\Hosted\Signature;
use AntiSpam\Platform\Standalone\StandaloneBootstrap;
use AntiSpam\Shared\InMemoryCache;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Shared\SystemClock;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

/**
 * One key, one batch limit, one clock: every refusal below is the contract a client can rely on.
 */
final class HostedApiTest extends TestCase {

	private const KEY_ID = 'test-key';
	private const SECRET = 'a-shared-secret-that-never-travels';

	/**
	 * Gateway under test.
	 *
	 * @var Gateway
	 */
	private ?Gateway $gateway = null;

	/**
	 * Cache the gateway answers idempotent calls from.
	 *
	 * @var InMemoryCache
	 */
	private ?CacheInterface $cache = null;

	/**
	 * Settings file shared by the bootstraps.
	 *
	 * @var string
	 */
	private ?string $settings = null;

	/**
	 * Datasets the health endpoint reports.
	 *
	 * @var JsonDatasetProvider
	 */
	private ?JsonDatasetProvider $datasets = null;

	/**
	 * Clock the gateway signs against.
	 *
	 * @var ClockInterface
	 */
	private ?ClockInterface $clock = null;

	/**
	 * Boots the standalone pipeline and the gateway over it.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->settings = (string) \tempnam( \sys_get_temp_dir(), 'antispam-hosted' );
		$this->clock    = new SystemClock();
		$this->cache    = new InMemoryCache( $this->clock );
		$this->datasets = new JsonDatasetProvider(
			array(
				'disposable-domains' => \dirname( __DIR__, 2 ) . '/datasets/disposable-domains.json',
				'tor-exit-nodes'     => \dirname( __DIR__, 2 ) . '/datasets/tor-exit-nodes.json',
			),
			\dirname( __DIR__, 2 ) . '/datasets/manifest.json'
		);

		$this->gateway = $this->gatewayWith( $this->bootstrap()->pipeline(), new KeyRing( array( self::KEY_ID => array( 'secret' => self::SECRET ) ) ) );
	}

	/**
	 * Removes the settings file.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( \is_file( $this->settings() ) ) {
			\unlink( $this->settings() );
		}

		parent::tearDown();
	}

	/**
	 * Health answers without credentials and names the datasets it loaded.
	 *
	 * @return void
	 */
	public function test_health_reports_the_datasets_it_loaded(): void {
		$response = $this->gateway()->handle( new Request( 'GET', '/v1/health', array(), '' ) );
		$payload  = $response->payload();

		self::assertSame( 200, $response->status() );
		self::assertSame( 'ok', $payload['status'] ?? null );
		self::assertIsArray( $payload['datasets'] ?? null );
		self::assertArrayHasKey( 'disposable-domains', $payload['datasets'] );
		self::assertNotSame( 'unavailable', $payload['datasets']['tor-exit-nodes'] );
	}

	/**
	 * Unknown routes are 404 and a wrong verb on a known route is 405 with `Allow`.
	 *
	 * @return void
	 */
	public function test_routing_refuses_unknown_paths_and_methods(): void {
		self::assertSame( 404, $this->gateway()->handle( new Request( 'GET', '/v1/nope', array(), '' ) )->status() );

		$wrong = $this->gateway()->handle( new Request( 'GET', '/v1/score', array(), '' ) );

		self::assertSame( 405, $wrong->status() );
		self::assertSame( 'POST', $wrong->header( 'Allow' ) );
	}

	/**
	 * Each way of getting the signature wrong has its own answer, and none of them is 200.
	 *
	 * @return void
	 */
	public function test_every_bad_signature_is_refused(): void {
		$body = $this->body();

		self::assertSame( 'missing_credentials', $this->post( $body, array() )->payload()['reason'] ?? null );

		$unknown = $this->post( $body, $this->signedHeaders( $body, 'no-such-key', self::SECRET ) );
		self::assertSame( 401, $unknown->status() );
		self::assertSame( 'unknown_key', $unknown->payload()['reason'] ?? null );

		$stale = $this->post( $body, $this->signedHeaders( $body, self::KEY_ID, self::SECRET, \time() - Signature::WINDOW - 5 ) );
		self::assertSame( 'stale_timestamp', $stale->payload()['reason'] ?? null );

		$forged = $this->post( $body, $this->signedHeaders( $body, self::KEY_ID, 'the-wrong-secret' ) );
		self::assertSame( 401, $forged->status() );
		self::assertSame( 'bad_signature', $forged->payload()['reason'] ?? null );

		$headers  = $this->signedHeaders( $body, self::KEY_ID, self::SECRET );
		$tampered = $body . ' ';
		self::assertSame( 'bad_signature', $this->post( $tampered, $headers )->payload()['reason'] ?? null );

		self::assertSame( 200, $this->post( $body, $this->signedHeaders( $body, self::KEY_ID, self::SECRET ) )->status() );
	}

	/**
	 * The transport rules: JSON only, a hard body ceiling, and malformed JSON is the client's fault.
	 *
	 * @return void
	 */
	public function test_the_body_contract_is_enforced(): void {
		$body = $this->body();

		$text = $this->post( $body, array_merge( $this->signedHeaders( $body, self::KEY_ID, self::SECRET ), array( 'Content-Type' => 'text/plain' ) ) );
		self::assertSame( 415, $text->status() );

		$huge = \str_repeat( 'a', Gateway::MAX_BODY + 1 );
		self::assertSame( 413, $this->post( $huge, array() )->status() );

		$broken = '{"items": [';
		self::assertSame( 400, $this->post( $broken, $this->signedHeaders( $broken, self::KEY_ID, self::SECRET ) )->status() );
	}

	/**
	 * Every malformed item is a 422 that names the field — the API never guesses.
	 *
	 * @return void
	 */
	public function test_a_malformed_batch_is_refused_field_by_field(): void {
		$cases = array(
			'unknown_field:x'        => array(
				'x'     => 1,
				'items' => array( array( 'id' => 'a' ) ),
			),
			'items'                  => array( 'items' => array() ),
			'batch_too_large'        => array( 'items' => \array_fill( 0, Gateway::MAX_ITEMS + 1, array( 'id' => 'a' ) ) ),
			'items[0].id'            => array( 'items' => array( array( 'content' => 'hi' ) ) ),
			'items[0].kind'          => array(
				'items' => array(
					array(
						'id'   => 'a',
						'kind' => 'nonsense',
					),
				),
			),
			'items[0].email'         => array(
				'items' => array(
					array(
						'id'    => 'a',
						'email' => 'not-an-address',
					),
				),
			),
			'items[0].ip'            => array(
				'items' => array(
					array(
						'id' => 'a',
						'ip' => '999.1.1.1',
					),
				),
			),
			'items[0].unknown_field' => array(
				'items' => array(
					array(
						'id'   => 'a',
						'nope' => 1,
					),
				),
			),
		);

		foreach ( $cases as $reason => $payload ) {
			$body     = (string) \json_encode( $payload );
			$response = $this->post( $body, $this->signedHeaders( $body, self::KEY_ID, self::SECRET ) );

			self::assertSame( 422, $response->status(), $reason );
			self::assertSame( $reason, $response->payload()['reason'] ?? null, $reason );
		}
	}

	/**
	 * The claim of the whole surface: the hosted answer is the local pipeline's answer, field by field.
	 *
	 * @return void
	 */
	public function test_the_answer_equals_the_local_pipeline_on_the_same_input(): void {
		$response = $this->post( $this->body(), $this->signedHeaders( $this->body(), self::KEY_ID, self::SECRET ) );

		self::assertSame( 200, $response->status() );

		$hosted = $response->payload()['results'][0] ?? array();
		$local  = $this->localDecision();

		self::assertSame( $local['score'], $hosted['score'] ?? null );
		self::assertSame( $local['action'], $hosted['action'] ?? null );
		self::assertSame( $local['reasons'], $hosted['reasons'] ?? null );
		self::assertSame( $local['detectors'], $hosted['detectors'] ?? null );
	}

	/**
	 * A batch answers in order, one row per item.
	 *
	 * @return void
	 */
	public function test_a_batch_answers_in_order(): void {
		$items = array();

		for ( $index = 0; $index < 5; $index++ ) {
			$items[] = array(
				'id'      => 'item-' . $index,
				'content' => 'hello there ' . $index,
			);
		}

		$body     = (string) \json_encode( array( 'items' => $items ) );
		$response = $this->post( $body, $this->signedHeaders( $body, self::KEY_ID, self::SECRET ) );

		self::assertSame( 200, $response->status() );

		$results = $response->payload()['results'] ?? array();

		self::assertCount( 5, $results );

		foreach ( $results as $index => $result ) {
			self::assertSame( 'item-' . $index, $result['id'] );
		}
	}

	/**
	 * The same idempotency key replays the stored answer instead of scoring again.
	 *
	 * @return void
	 */
	public function test_an_idempotency_key_replays_the_stored_answer(): void {
		$pipeline = new class( $this->bootstrap()->pipeline() ) implements PipelineInterface {
			/**
			 * How many times the gateway actually scored.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Wraps the real pipeline.
			 *
			 * @param PipelineInterface $inner Real pipeline.
			 */
			public function __construct( private readonly PipelineInterface $inner ) {
			}

			/**
			 * Scores and counts.
			 *
			 * @param Submission $submission Submission.
			 * @param Context    $context Context.
			 * @return \AntiSpam\Core\Domain\Decision
			 */
			public function process( Submission $submission, Context $context ): \AntiSpam\Core\Domain\Decision {
				++$this->calls;

				return $this->inner->process( $submission, $context );
			}

			/**
			 * Detector keys.
			 *
			 * @return list<\AntiSpam\Core\Domain\DetectorKey>
			 */
			public function detectorKeys(): array {
				return $this->inner->detectorKeys();
			}
		};

		$gateway = $this->gatewayWith( $pipeline, new KeyRing( array( self::KEY_ID => array( 'secret' => self::SECRET ) ) ) );
		$body    = $this->body();
		$headers = array_merge(
			$this->signedHeaders( $body, self::KEY_ID, self::SECRET ),
			array( Gateway::IDEMPOTENCY_HEADER => 'order-42' )
		);

		$headers['Content-Type'] = 'application/json';

		$first  = $gateway->handle( new Request( 'POST', '/v1/score', $headers, $body ) );
		$second = $gateway->handle( new Request( 'POST', '/v1/score', $headers, $body ) );

		self::assertSame( 200, $first->status() );
		self::assertSame( $first->body(), $second->body() );
		self::assertSame( '1', $second->header( 'X-Antispam-Replay' ) );
		self::assertSame( 1, $pipeline->calls, 'the replay must not score again' );
	}

	/**
	 * A key over its ceiling gets 429 and a `Retry-After`; the next window lets it through again.
	 *
	 * @return void
	 */
	public function test_a_key_over_its_quota_gets_429_with_retry_after(): void {
		$gateway = $this->gatewayWith(
			$this->bootstrap()->pipeline(),
			new KeyRing(
				array(
					self::KEY_ID => array(
						'secret'              => self::SECRET,
						'requests_per_minute' => 1,
					),
				)
			)
		);

		$body                    = $this->body();
		$headers                 = $this->signedHeaders( $body, self::KEY_ID, self::SECRET );
		$headers['Content-Type'] = 'application/json';

		self::assertSame( 200, $gateway->handle( new Request( 'POST', '/v1/score', $headers, $body ) )->status() );

		$limited = $gateway->handle( new Request( 'POST', '/v1/score', $headers, $body ) );

		self::assertSame( 429, $limited->status() );
		self::assertSame( 'rate_limited', $limited->payload()['error'] ?? null );
		self::assertGreaterThan( 0, (int) $limited->header( 'Retry-After' ) );
	}

	/**
	 * The OpenAPI document must describe the surface the gateway actually serves: both routes, and
	 * exactly the actions the Core enum can return (a renamed action would otherwise ship a lie).
	 *
	 * @return void
	 */
	public function test_the_openapi_document_matches_the_served_surface(): void {
		$spec = (string) \file_get_contents( \dirname( __DIR__, 2 ) . '/hosted/openapi.yaml' );

		self::assertStringContainsString( '/v1/score:', $spec );
		self::assertStringContainsString( '/v1/health:', $spec );

		\preg_match( '/action: \{ type: string, enum: \[([^\]]+)\] \}/', $spec, $match );

		self::assertNotEmpty( $match, 'the action enum must be declared in the spec' );

		$documented = \array_map( '\trim', \explode( ',', $match[1] ) );
		$actual     = \array_map( static fn ( \AntiSpam\Core\Domain\Action $action ): string => $action->value, \AntiSpam\Core\Domain\Action::cases() );

		self::assertSame( $actual, $documented );
	}

	/**
	 * A gateway over a given pipeline and key ring.
	 *
	 * @param PipelineInterface $pipeline Pipeline.
	 * @param KeyRing           $keys Keys.
	 * @return Gateway
	 */
	private function gatewayWith( PipelineInterface $pipeline, KeyRing $keys ): Gateway {
		$limiter = $this->bootstrap()->container()->get( \AntiSpam\Core\Contract\RateLimiterInterface::class );

		if ( ! $limiter instanceof \AntiSpam\Core\Contract\RateLimiterInterface ) {
			self::fail( 'the container has no rate limiter bound' );
		}

		return new Gateway(
			$pipeline,
			$keys,
			$limiter,
			$this->cache(),
			$this->clock(),
			$this->datasets(),
			'1.0.0-test'
		);
	}

	/**
	 * A fresh standalone host over its own cache, so quota counters of one test never leak into another.
	 *
	 * @return StandaloneBootstrap
	 */
	private function bootstrap(): StandaloneBootstrap {
		$clock = $this->clock();

		return StandaloneBootstrap::create(
			salt: 'hosted-test-salt',
			settingsPath: $this->settings(),
			cache: new InMemoryCache( $clock )
		);
	}

	/**
	 * The one item every happy-path test sends.
	 *
	 * @return string JSON body.
	 */
	private function body(): string {
		return (string) \json_encode(
			array(
				'items' => array(
					array(
						'id'         => 'c-1',
						'kind'       => 'comment',
						'content'    => 'buy cheap stuff http://spam.test',
						'email'      => 'someone@mailinator.com',
						'ip'         => '203.0.113.5',
						'user_agent' => 'Mozilla/5.0 (test)',
						'fields'     => array( 'antispam_ts' => '1700000000' ),
					),
				),
			)
		);
	}

	/**
	 * The same submission scored locally through the standalone pipeline.
	 *
	 * @return array<string,mixed>
	 */
	private function localDecision(): array {
		$bootstrap  = $this->bootstrap();
		$submission = new Submission(
			SubmissionId::fromString( 'c-1' ),
			SubmissionKind::Comment,
			IpAddress::fromString( '203.0.113.5' ),
			EmailAddress::fromString( 'someone@mailinator.com' ),
			UserAgent::fromString( 'Mozilla/5.0 (test)' ),
			Content::fromString( 'buy cheap stuff http://spam.test' ),
			array( 'antispam_ts' => '1700000000' ),
			$this->clock()->now()
		);
		$decision   = $bootstrap->pipeline()->process(
			$submission,
			new Context( 'local', false, 'en', 'req-local', $this->clock() )
		);

		$detectors = array();

		foreach ( $decision->score()->components() as $component ) {
			$detectors[] = array(
				'key'    => $component->key()->value(),
				'weight' => $component->weight(),
				'reason' => $component->reason()->value,
			);
		}

		return array(
			'score'     => $decision->score()->value(),
			'action'    => $decision->action()->value,
			'reasons'   => \array_map( static fn ( $reason ): string => $reason->value, $decision->reasons() ),
			'detectors' => $detectors,
		);
	}

	/**
	 * Sends a signed POST to `/v1/score`.
	 *
	 * @param string               $body Body.
	 * @param array<string,string> $headers Headers.
	 * @return Response
	 */
	private function post( string $body, array $headers ): Response {
		return $this->gateway()->handle(
			new Request( 'POST', '/v1/score', array_merge( array( 'Content-Type' => 'application/json' ), $headers ), $body )
		);
	}

	/**
	 * Builds the three signed headers for a body.
	 *
	 * @param string   $body Body to sign.
	 * @param string   $keyId Key id.
	 * @param string   $secret Secret to sign with.
	 * @param int|null $timestamp Unix time, defaults to now.
	 * @return array<string,string>
	 */
	private function signedHeaders( string $body, string $keyId, string $secret, ?int $timestamp = null ): array {
		$stamp = (string) ( $timestamp ?? \time() );

		return array(
			Signature::KEY_HEADER  => $keyId,
			Signature::TIME_HEADER => $stamp,
			Signature::MAC_HEADER  => Signature::sign( $secret, $stamp, 'POST', '/v1/score', $body ),
		);
	}

	/**
	 * Gateway under test.
	 *
	 * @return Gateway
	 */
	private function gateway(): Gateway {
		if ( null === $this->gateway ) {
			self::fail( 'the gateway is not booted' );
		}

		return $this->gateway;
	}

	/**
	 * Clock the gateway signs against.
	 *
	 * @return ClockInterface
	 */
	private function clock(): ClockInterface {
		if ( null === $this->clock ) {
			self::fail( 'the clock is not booted' );
		}

		return $this->clock;
	}

	/**
	 * Idempotency cache.
	 *
	 * @return CacheInterface
	 */
	private function cache(): CacheInterface {
		if ( null === $this->cache ) {
			self::fail( 'the cache is not booted' );
		}

		return $this->cache;
	}

	/**
	 * Datasets reported by /v1/health.
	 *
	 * @return JsonDatasetProvider
	 */
	private function datasets(): JsonDatasetProvider {
		if ( null === $this->datasets ) {
			self::fail( 'the datasets are not booted' );
		}

		return $this->datasets;
	}

	/**
	 * Settings file the bootstraps share.
	 *
	 * @return string
	 */
	private function settings(): string {
		if ( null === $this->settings ) {
			self::fail( 'the settings file is not booted' );
		}

		return $this->settings;
	}
}
