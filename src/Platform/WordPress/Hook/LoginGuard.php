<?php
/**
 * Login throttling: repeated failed logins from one address pause that address (F3).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use WP_Error;
use WP_User;

/**
 * `readme.txt` promised login protection and WordPress core has no lockout, so the promise is kept
 * here instead of being deleted from the description (docs/PLAN-FINDINGS.md F3).
 *
 * Why the limit is consumed on the attempt and not on `wp_login_failed`: `RateLimiterInterface` has
 * only `consume()` — there is no read-only "how many are there" call, and a read followed by a write
 * would reopen the race the adapter exists to close (ADR-056). Counting attempts makes the counter
 * itself the answer, so one atomic call decides. The cost is that a successful login also consumes
 * one unit, which is why `wp_login` clears the bucket.
 *
 * Why the key is the address and not the address plus the login: a key that carries the username
 * lets an attacker spray one password across a thousand usernames without ever filling a bucket.
 * The window is ten minutes, so a mistyping admin behind a shared address is never locked out
 * "forever" — only until the window rolls over, and a successful login clears it immediately.
 */
final class LoginGuard {

	/**
	 * Attempts allowed per window.
	 */
	public const LIMIT = 10;

	/**
	 * Window length in seconds.
	 */
	public const WINDOW = 600;

	/**
	 * Bucket action name; separate from the comment/registration limits on purpose.
	 */
	public const ACTION = 'login';

	/**
	 * Builds the guard.
	 *
	 * @param WpRateLimiter               $limiter Shared limiter (same storage as every other limit).
	 * @param WpRequestFactory            $requests Client address, honouring trusted proxies only.
	 * @param TranslatorInterface         $translator Translations.
	 * @param SettingsRepositoryInterface $settings Where the on/off switch lives.
	 */
	public function __construct(
		private readonly WpRateLimiter $limiter,
		private readonly WpRequestFactory $requests,
		private readonly TranslatorInterface $translator,
		private readonly SettingsRepositoryInterface $settings
	) {
	}

	/**
	 * Attaches the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// Priority 30: after core's username/email/application-password handlers (20), so a genuine
		// success is already a WP_User and is never turned into a failure by this guard.
		\add_filter( 'authenticate', array( $this, 'check' ), 30, 3 );
		\add_action( 'wp_login', array( $this, 'forget' ), 10, 2 );
	}

	/**
	 * Refuses the attempt when its address has used up the window.
	 *
	 * @param mixed $user User object or null (the shape core passes down the filter chain).
	 * @param mixed $username Submitted login.
	 * @param mixed $password Submitted password, never read.
	 * @return mixed
	 */
	public function check( $user, $username = '', $password = '' ) {
		unset( $password );

		if ( $user instanceof WP_User ) {
			// Someone earlier in the chain authenticated this request (cookie, application password):
			// a lockout must never touch an already-successful login.
			return $user;
		}

		if ( ! $this->enabled() ) {
			return $user;
		}

		if ( ! \is_string( $username ) || '' === \trim( $username ) ) {
			// No credentials submitted: nothing to protect, and empty attempts must not fill the bucket.
			return $user;
		}

		$key = $this->key();

		if ( null === $key ) {
			return $user;
		}

		$result = $this->limiter->consume( $key, $this->policy() );

		if ( $result->isAllowed() ) {
			return $user;
		}

		// One generic sentence on purpose: it must not reveal whether the login exists.
		return new WP_Error(
			'antispam_login_throttled',
			\esc_html( $this->translator->t( 'login.throttled' ) )
		);
	}

	/**
	 * Clears the bucket after a successful login, so one typo does not accumulate for ten minutes.
	 *
	 * @param mixed $login Submitted login.
	 * @param mixed $user Authenticated user.
	 * @return void
	 */
	public function forget( $login = '', $user = null ): void {
		unset( $login, $user );

		$key = $this->key();

		if ( null !== $key ) {
			$this->limiter->reset( $key, $this->policy() );
		}
	}

	/**
	 * Whether the site owner left login throttling on.
	 *
	 * @return bool
	 */
	private function enabled(): bool {
		return $this->settings->get( SettingKey::LoginGuard )->asBool();
	}

	/**
	 * Bucket key for the current request, or null when there is no address worth limiting.
	 *
	 * The address is hashed by `RateLimitKey` and again by the adapter, so no plain IP reaches
	 * storage (docs/PRICING.md §1 "privacy").
	 *
	 * @return RateLimitKey|null
	 */
	private function key(): ?RateLimitKey {
		$ip = $this->requests->clientIp();

		if ( null === $ip || $ip->isLoopback() ) {
			// WP-CLI, cron and a local proxy are "this machine": throttling them locks the site out
			// of its own tooling, exactly as RateLimitedPipeline decided (ADR-022).
			return null;
		}

		return RateLimitKey::fromSubject( Subject::fromIp( $ip ), self::ACTION );
	}

	/**
	 * Shape of the limit.
	 *
	 * @return RateLimitPolicy
	 */
	private function policy(): RateLimitPolicy {
		return new RateLimitPolicy( self::LIMIT, self::WINDOW );
	}
}
