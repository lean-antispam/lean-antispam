<?php
/**
 * One thing a visitor tried to submit.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Immutable: adapters build it once from request data and never mutate it (ADR-008).
 */
final class Submission {

	/**
	 * Extra scalar facts collected by the adapter (form id, honey pot value, timing).
	 *
	 * @var array<string,string>
	 */
	private readonly array $meta;

	/**
	 * Builds a submission.
	 *
	 * @param SubmissionId         $id Identifier.
	 * @param SubmissionKind       $kind Entry point.
	 * @param IpAddress|null       $ip Client address, if available.
	 * @param EmailAddress|null    $email Submitted address, if any.
	 * @param UserAgent            $userAgent Client agent.
	 * @param Content              $content Bounded text.
	 * @param array<string,string> $meta Extra scalar facts.
	 * @param DateTimeImmutable    $receivedAt When the platform received it.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		private readonly SubmissionId $id,
		private readonly SubmissionKind $kind,
		private readonly ?IpAddress $ip,
		private readonly ?EmailAddress $email,
		private readonly UserAgent $userAgent,
		private readonly Content $content,
		array $meta,
		private readonly DateTimeImmutable $receivedAt
	) {
		$this->meta = $meta;
	}

	/**
	 * Identifier.
	 *
	 * @return SubmissionId
	 */
	public function id(): SubmissionId {
		return $this->id;
	}

	/**
	 * Entry point kind.
	 *
	 * @return SubmissionKind
	 */
	public function kind(): SubmissionKind {
		return $this->kind;
	}

	/**
	 * Client address, if the platform provided one.
	 *
	 * @return IpAddress|null
	 */
	public function ip(): ?IpAddress {
		return $this->ip;
	}

	/**
	 * Submitted email, if any.
	 *
	 * @return EmailAddress|null
	 */
	public function email(): ?EmailAddress {
		return $this->email;
	}

	/**
	 * Client agent.
	 *
	 * @return UserAgent
	 */
	public function userAgent(): UserAgent {
		return $this->userAgent;
	}

	/**
	 * Bounded text.
	 *
	 * @return Content
	 */
	public function content(): Content {
		return $this->content;
	}

	/**
	 * When the platform received the submission.
	 *
	 * @return DateTimeImmutable
	 */
	public function receivedAt(): DateTimeImmutable {
		return $this->receivedAt;
	}

	/**
	 * Meta lookup.
	 *
	 * @param string $key Key.
	 * @return string|null
	 */
	public function meta( string $key ): ?string {
		return $this->meta[ $key ] ?? null;
	}

	/**
	 * Meta presence.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public function hasMeta( string $key ): bool {
		return isset( $this->meta[ $key ] );
	}

	/**
	 * Copy with one extra fact (adapters enrich before scoring).
	 *
	 * @param string $key Key.
	 * @param string $value Value.
	 * @return self
	 */
	public function withMeta( string $key, string $value ): self {
		$meta         = $this->meta;
		$meta[ $key ] = $value;

		return new self( $this->id, $this->kind, $this->ip, $this->email, $this->userAgent, $this->content, $meta, $this->receivedAt );
	}
}
