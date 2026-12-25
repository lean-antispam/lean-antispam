<?php
/**
 * The stateful half of the early layer: one window per subscriber, read before written (P7.5, ADR-107).
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\EarlyRequest;
use AntiSpam\Core\Domain\EarlyVerdict;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Support\GoodBots;
use Throwable;

/**
 * Why read-then-write and not just `consume()`: the WordPress limiter writes an option on every call,
 * so a thousand-request flood would be a thousand writes — the site would fall over from its own
 * protection. `peek()` costs one read, and once the window is spent the request is refused without a
 * single write. Writes are bounded to `limit + 1` per window per key.
 *
 * Counting is deliberately narrow: unsafe methods only, never signed-in visitors or moderators, never
 * the login screen, never a known crawler.
 */
final class EarlyFlood {

	/**
	 * Rate-limit action name; the bucket is the subscriber address, not the request.
	 */
	public const ACTION = 'early_flood';

	/**
	 * Builds the layer.
	 *
	 * @param RateLimiterInterface        $limiter Counters.
	 * @param SettingsRepositoryInterface $settings Thresholds and mode.
	 */
	public function __construct(
		private readonly RateLimiterInterface $limiter,
		private readonly SettingsRepositoryInterface $settings
	) {
	}

	/**
	 * Decides whether this request is over its window.
	 *
	 * @param EarlyRequest     $request Request view.
	 * @param EarlyPolicy|null $policy The owner's tuning, null when the licence does not sell it.
	 * @return EarlyVerdict
	 */
	public function assess( EarlyRequest $request, ?EarlyPolicy $policy = null ): EarlyVerdict {
		$tuning = null !== $policy && $policy->isEnabled() ? $policy : null;
		$hard   = null !== $tuning && $tuning->isHardMode();

		if ( $request->isLoginPath() ) {
			return EarlyVerdict::allow();
		}

		// Safe methods are only ever read, and only when the owner asked for the hard mode: a page view
		// from an address that already spent its window is refused, a page view from a fresh one never is
		// (ADR-108).
		if ( ! $request->isUnsafeMethod() && ! $hard ) {
			return EarlyVerdict::allow();
		}

		if ( $request->loggedIn() || $request->canModerate() ) {
			return EarlyVerdict::allow();
		}

		// A declared crawler never spends the budget: throttling Googlebot costs rankings, and any
		// script can claim the same user agent — so nothing is *allowed* by this, it simply is not counted.
		if ( null !== GoodBots::claimed( $request->userAgent() ) || null !== $tuning?->allowsBot( $request->userAgent() ) ) {
			return EarlyVerdict::allow();
		}

		$ip = $request->ip();

		if ( null === $ip ) {
			return EarlyVerdict::allow();
		}

		// The owner vouches for this address: it is exempt from the counters (never from the signed list,
		// which is checked before this layer runs).
		if ( null !== $tuning && $tuning->allowsAddress( $ip ) ) {
			return EarlyVerdict::allow();
		}

		try {
			return $this->count( $ip, $request, $tuning, $hard );
		} catch ( Throwable ) {
			// A limiter that fails must not refuse anybody (ADR-010).
			return EarlyVerdict::allow();
		}
	}

	/**
	 * Reads the window, spends from it only when there is room.
	 *
	 * @param IpAddress        $ip Client address.
	 * @param EarlyRequest     $request Request being counted.
	 * @param EarlyPolicy|null $tuning Owner tuning, null when absent.
	 * @param bool             $hard Whether safe methods are counted too.
	 * @return EarlyVerdict
	 */
	private function count( IpAddress $ip, EarlyRequest $request, ?EarlyPolicy $tuning, bool $hard ): EarlyVerdict {
		$route  = null === $tuning ? null : $tuning->routeFor( $request->path() );
		$policy = new RateLimitPolicy(
			\max( 1, $route['limit'] ?? $this->settings->get( SettingKey::EarlyFloodLimit )->asInt() ),
			\max( 1, $route['window'] ?? $this->settings->get( SettingKey::EarlyFloodWindow )->asInt() )
		);

		$key = RateLimitKey::fromSubject( Subject::fromIp( $ip->networkKey() ), self::ACTION );

		$result = $this->limiter->peek( $key, $policy );

		// A safe method is never spent from: the hard mode only asks whether the window is already gone.
		if ( $result->isAllowed() && $request->isUnsafeMethod() ) {
			$result = $this->limiter->consume( $key, $policy );
		}

		if ( $result->isAllowed() ) {
			return EarlyVerdict::allow();
		}

		$enforce = $hard || 'deny' === \strtolower( $this->settings->get( SettingKey::EarlyFloodMode )->asString() );

		return EarlyVerdict::deny(
			Reason::EarlyFlood,
			$enforce,
			429,
			\max( 1, $result->retryAfterSeconds() )
		);
	}
}
