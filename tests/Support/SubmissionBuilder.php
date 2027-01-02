<?php
/**
 * Test double: fluent builder for submissions and contexts.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use DateTimeImmutable;

/**
 * Keeps detector tests short and readable: one place where a valid submission is assembled.
 */
final class SubmissionBuilder {

	/**
	 * Meta collected by the adapter.
	 *
	 * @var array<string,string>
	 */
	private array $meta = array();

	/**
	 * Builds a builder with safe defaults.
	 *
	 * @param SubmissionKind    $kind Entry point kind.
	 * @param string            $text Content text.
	 * @param IpAddress|null    $ip Client address, defaults to a public IPv4.
	 * @param EmailAddress|null $email Address, defaults to a clean example.com one.
	 * @param string            $userAgent Browser user agent.
	 */
	private function __construct(
		private readonly SubmissionKind $kind,
		private readonly string $text,
		private ?IpAddress $ip = null,
		private ?EmailAddress $email = null,
		private readonly string $userAgent = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0'
	) {
		$this->ip    = $ip ?? IpAddress::fromString( '198.51.100.24' );
		$this->email = $email ?? EmailAddress::fromString( 'human@example.com' );
	}

	/**
	 * A comment submission.
	 *
	 * @param string $text Content.
	 * @return self
	 */
	public static function comment( string $text = 'Thanks, very useful article!' ): self {
		return new self( SubmissionKind::Comment, $text );
	}

	/**
	 * A registration submission.
	 *
	 * @param string $text Unused extra text.
	 * @return self
	 */
	public static function registration( string $text = '' ): self {
		return new self( SubmissionKind::Registration, $text );
	}

	/**
	 * An API submission (no human-facing form).
	 *
	 * @param string $text Content.
	 * @return self
	 */
	public static function api( string $text = '' ): self {
		return new self( SubmissionKind::Api, $text );
	}

	/**
	 * Sets the client address.
	 *
	 * @param string $ip IPv4 or IPv6.
	 * @return self
	 */
	public function withIp( string $ip ): self {
		$this->ip = IpAddress::fromString( $ip );

		return $this;
	}

	/**
	 * Sets the email address.
	 *
	 * @param string $email Address.
	 * @return self
	 */
	public function withEmail( string $email ): self {
		$this->email = EmailAddress::fromString( $email );

		return $this;
	}

	/**
	 * Drops the client address (some platforms do not expose it).
	 *
	 * @return self
	 */
	public function withoutIp(): self {
		$clone     = clone $this;
		$clone->ip = null;

		return $clone;
	}

	/**
	 * Drops the email address.
	 *
	 * @return self
	 */
	public function withoutEmail(): self {
		$clone        = clone $this;
		$clone->email = null;

		return $clone;
	}

	/**
	 * Adds one meta fact.
	 *
	 * @param string $key Key.
	 * @param string $value Value.
	 * @return self
	 */
	public function withMeta( string $key, string $value ): self {
		$this->meta[ $key ] = $value;

		return $this;
	}

	/**
	 * Builds the submission.
	 *
	 * @return Submission
	 */
	public function build(): Submission {
		return new Submission(
			SubmissionId::fromString( 'req-1' ),
			$this->kind,
			$this->ip,
			$this->email,
			UserAgent::fromString( $this->userAgent ),
			Content::fromString( $this->text ),
			$this->meta,
			new DateTimeImmutable( '2026-01-01T00:00:00+00:00' )
		);
	}

	/**
	 * A context on a frozen clock.
	 *
	 * @return Context
	 */
	public static function context(): Context {
		return new Context( 'site-hash', false, 'uk', 'req-1', new FrozenClock() );
	}
}
