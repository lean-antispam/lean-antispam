<?php
/**
 * The early request guard: a stateless deny on `init`, before WordPress builds a page (P7.5).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Contract\EventDispatcherInterface;
use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\EarlyRequest;
use AntiSpam\Core\Domain\EarlyVerdict;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\EarlyFlood;
use AntiSpam\Core\Engine\EarlyLayer;
use AntiSpam\Core\Support\GoodBots;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Cli\EarlyStatsInterface;

/**
 * Three design points that are all about not breaking the site:
 *
 * - `init`, priority 1, and nothing else: the expensive part of a request is the page, not this file.
 * - the address comes from `REMOTE_ADDR` **only**. A forwarded header is worth nothing here — an
 *   attacker controls it, so a deny based on it would be a way to block somebody else's site visitors.
 *   A site behind a proxy therefore matches nothing, which is the safe direction.
 * - the refusal happens through `terminate()`, a plain 403 with no theme, no template and no cookies —
 *   a `Set-Cookie` or a `Vary` would stop the page cache from caching, and the plugin would cost more
 *   than it saves (ADR-106).
 */
final class EarlyRequestGuard {

	/**
	 * Builds the guard.
	 *
	 * @param EarlyLayer               $layer Stateless list decision (ADR-106).
	 * @param EventDispatcherInterface $events Telemetry, so a refusal is visible without a log write.
	 * @param EarlyFlood|null          $flood Stateful window; null disables flood counting.
	 * @param WpRequestReader          $reader The only place request state is read from.
	 * @param \Closure|null            $policyFactory Builds the owner policy on first use; the licence is
	 *                                                verified only when an unsafe request arrives, never on
	 *                                                a page view (ADR-108).
	 * @param EarlyStatsInterface|null $stats Counter of refusals, null on a host without one.
	 */
	public function __construct(
		private readonly EarlyLayer $layer,
		private readonly EventDispatcherInterface $events,
		private readonly ?EarlyFlood $flood = null,
		private readonly WpRequestReader $reader = new WpRequestReader(),
		private readonly ?\Closure $policyFactory = null,
		private readonly ?EarlyStatsInterface $stats = null
	) {
	}

	/**
	 * Request being decided, kept so the counter can name the claimed crawler.
	 *
	 * @var EarlyRequest|null
	 */
	private ?EarlyRequest $lastRequest = null;

	/**
	 * Resolved owner policy, if it was asked for.
	 *
	 * @var EarlyPolicy|null
	 */
	private ?EarlyPolicy $policy = null;

	/**
	 * Whether the factory already ran; it must run at most once per request.
	 *
	 * @var bool
	 */
	private bool $policyResolved = false;

	/**
	 * Hooks the guard.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'init', array( $this, 'run' ), 1, 0 );
	}

	/**
	 * Runs the decision on the request WordPress is serving.
	 *
	 * @return void
	 */
	public function run(): void {
		$verdict = $this->handle();

		if ( null === $verdict ) {
			return;
		}

		// One event, no row: a refused flood must not turn the decision log into a second flood target.
		$this->events->dispatch(
			'early.denied',
			array(
				'reason'   => $verdict->reason()?->value ?? '',
				'enforced' => $verdict->isEnforced(),
			)
		);

		$this->count( $verdict );

		if ( $verdict->isEnforced() ) {
			$this->terminate( $verdict );
		}
	}

	/**
	 * Decides what to do, without doing it — the whole testable part of the guard.
	 *
	 * @return EarlyVerdict|null Null when there is nothing to report.
	 */
	public function handle(): ?EarlyVerdict {
		if ( ! $this->applies() ) {
			return null;
		}

		$request = $this->request();

		if ( null === $request ) {
			return null;
		}

		$policy            = $this->policy();
		$this->lastRequest = $request;

		$verdict = $this->layer->assess( $request, $policy );

		if ( $verdict->isDenied() ) {
			return $verdict;
		}

		if ( null === $this->flood ) {
			return null;
		}

		// The list is free, the window costs a read: only a request that passed the list is counted.
		$flood = $this->flood->assess( $request, $policy );

		return $flood->isDenied() ? $flood : null;
	}

	/**
	 * The request as the layer sees it.
	 *
	 * @return EarlyRequest|null Null when the request has no usable address.
	 */
	public function request(): ?EarlyRequest {
		$raw = $this->reader->remoteAddress();

		if ( ! IpAddress::isValid( $raw ) ) {
			return null;
		}

		$method = $this->reader->method();
		$path   = $this->reader->requestUri();

		$loggedIn = \function_exists( 'is_user_logged_in' ) && \is_user_logged_in();
		$trusted  = $loggedIn
			&& \function_exists( 'current_user_can' )
			&& ( \current_user_can( 'manage_options' ) || \current_user_can( 'moderate_comments' ) );

		$agent = $this->reader->userAgent();

		return new EarlyRequest(
			IpAddress::fromString( $raw ),
			$method,
			$loggedIn,
			$trusted,
			$path,
			UserAgent::fromString( '' === $agent ? null : $agent )
		);
	}

	/**
	 * Records the refusal in the report, with the crawler the client claimed (if any).
	 *
	 * @param EarlyVerdict $verdict Refusal being reported.
	 * @return void
	 */
	private function count( EarlyVerdict $verdict ): void {
		if ( null === $this->stats || null === $verdict->reason() ) {
			return;
		}

		$bucket = match ( $verdict->reason() ) {
			Reason::EarlyListed    => 'list',
			Reason::EarlyFlood     => 'flood',
			Reason::EarlyOwnerRule => 'tuning',
			default                => 'tuning',
		};

		// "Would have" is its own counter: it is the number that makes the log-only mode worth switching on.
		if ( ! $verdict->isEnforced() ) {
			$bucket = 'would';
		}

		$this->stats->record( $bucket, GoodBots::claimed( $this->lastRequest?->userAgent() ) );
	}

	/**
	 * The owner's policy, built at most once and only when a request actually needs it.
	 *
	 * @return EarlyPolicy
	 */
	private function policy(): EarlyPolicy {
		if ( $this->policyResolved ) {
			return $this->policy ?? EarlyPolicy::disabled();
		}

		$this->policyResolved = true;

		$built = null === $this->policyFactory ? null : ( $this->policyFactory )();

		$this->policy = $built instanceof EarlyPolicy ? $built : EarlyPolicy::disabled();

		return $this->policy;
	}

	/**
	 * Requests the layer has nothing to say about, checked before any address is parsed.
	 *
	 * @return bool
	 */
	private function applies(): bool {
		if ( \defined( 'WP_CLI' ) && \WP_CLI ) {
			return false;
		}

		if ( \function_exists( 'wp_doing_cron' ) && \wp_doing_cron() ) {
			return false;
		}

		if ( \function_exists( 'wp_doing_ajax' ) && \wp_doing_ajax() ) {
			return false;
		}

		if ( \defined( 'REST_REQUEST' ) && \REST_REQUEST ) {
			return false;
		}

		if ( \function_exists( 'is_admin' ) && \is_admin() ) {
			return false;
		}

		return ! \in_array( $this->reader->method(), array( 'GET', 'HEAD', 'OPTIONS', 'TRACE' ), true );
	}

	/**
	 * Sends the refusal and stops the request through WordPress itself.
	 *
	 * `wp_die()` and not `exit`: process termination is forbidden in `src/` (T1.5), and the platform's
	 * own handler is what a plugin is supposed to use — no theme, no template, no cookies, no cache
	 * headers that would poison a page cache.
	 *
	 * @param EarlyVerdict $verdict Verdict being enforced.
	 * @return void
	 */
	private function terminate( EarlyVerdict $verdict ): void {
		if ( $verdict->retryAfterSeconds() > 0 && ! \headers_sent() ) {
			\header( 'Retry-After: ' . $verdict->retryAfterSeconds() );
		}

		\wp_die(
			\esc_html__( 'This request was blocked.', 'lean-antispam' ),
			'',
			array( 'response' => \absint( $verdict->httpStatus() ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- absint() yields an integer HTTP status, not markup.
		);
	}
}
