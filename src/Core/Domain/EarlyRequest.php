<?php
/**
 * One HTTP request as the early layer needs to see it — nothing more (P7.5, ADR-106).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Deliberately smaller than `Submission`: no body, no user agent, no email. A deny decision that runs
 * before the page is built may not depend on anything an attacker controls for free, and the user
 * agent is exactly that — it is read only for the good-bot exemption, which lives in the flood layer.
 */
final class EarlyRequest {

	/**
	 * Methods that cannot change state, and are therefore never denied.
	 *
	 * @var list<string>
	 */
	private const SAFE_METHODS = array( 'GET', 'HEAD', 'OPTIONS', 'TRACE' );

	/**
	 * Builds the request view.
	 *
	 * @param IpAddress|null $ip Client address, null when the server did not provide one.
	 * @param string         $method Upper-case HTTP method.
	 * @param bool           $loggedIn Whether WordPress knows the visitor.
	 * @param bool           $canModerate Whether that visitor moderates or administers the site.
	 * @param string         $path Request path, query string allowed.
	 * @param UserAgent|null $userAgent Claims made by the client, used only to exempt known crawlers.
	 */
	public function __construct(
		private readonly ?IpAddress $ip,
		private readonly string $method,
		private readonly bool $loggedIn,
		private readonly bool $canModerate,
		private readonly string $path = '',
		private readonly ?UserAgent $userAgent = null
	) {
	}

	/**
	 * Client address.
	 *
	 * @return IpAddress|null
	 */
	public function ip(): ?IpAddress {
		return $this->ip;
	}

	/**
	 * Upper-case method.
	 *
	 * @return string
	 */
	public function method(): string {
		return $this->method;
	}

	/**
	 * Whether the request can change state (POST, PUT, PATCH, DELETE).
	 *
	 * @return bool
	 */
	public function isUnsafeMethod(): bool {
		return ! \in_array( \strtoupper( $this->method ), self::SAFE_METHODS, true );
	}

	/**
	 * Whether the visitor is signed in.
	 *
	 * @return bool
	 */
	public function loggedIn(): bool {
		return $this->loggedIn;
	}

	/**
	 * Whether the visitor may moderate or administer the site — the trusted path of ADR-097.
	 *
	 * @return bool
	 */
	public function canModerate(): bool {
		return $this->canModerate;
	}

	/**
	 * Request path.
	 *
	 * @return string
	 */
	public function path(): string {
		return $this->path;
	}

	/**
	 * What the client claims to be.
	 *
	 * @return UserAgent|null
	 */
	public function userAgent(): ?UserAgent {
		return $this->userAgent;
	}

	/**
	 * Whether this is the login screen, which the early layer never touches (ADR-105).
	 *
	 * @return bool
	 */
	public function isLoginPath(): bool {
		return \str_contains( $this->path, 'wp-login.php' );
	}
}
