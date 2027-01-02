<?php
/**
 * User-Agent value with a conservative bot heuristic.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * A UA that looks like a bot is a weak signal only — never a decision on its own.
 */
final class UserAgent {

	/**
	 * Hard cap so a hostile header cannot exhaust memory (docs/TESTING.md T9.16).
	 */
	private const MAX_LENGTH = 512;

	/**
	 * Substrings typical for scripted clients.
	 *
	 * @var list<string>
	 */
	private const BOT_MARKERS = array(
		'bot',
		'crawl',
		'spider',
		'slurp',
		'curl',
		'wget',
		'python-',
		'python/',
		'headless',
		'phantom',
		'scrapy',
		'libwww',
		'okhttp',
		'go-http-client',
		'java/',
		'httpclient',
		'postmanruntime',
	);

	/**
	 * Raw (capped) header value.
	 *
	 * @var string
	 */
	private readonly string $value;

	/**
	 * Use fromString().
	 *
	 * @param string $value Capped value.
	 */
	private function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * Normalises a possibly absent header.
	 *
	 * @param string|null $raw Raw header.
	 * @return self
	 */
	public static function fromString( ?string $raw ): self {
		$value = \trim( (string) $raw );

		return new self( \substr( $value, 0, self::MAX_LENGTH ) );
	}

	/**
	 * Capped value.
	 *
	 * @return string
	 */
	public function value(): string {
		return $this->value;
	}

	/**
	 * No header was sent.
	 *
	 * @return bool
	 */
	public function isEmpty(): bool {
		return '' === $this->value;
	}

	/**
	 * Contains a marker typical for scripted clients.
	 *
	 * @return bool
	 */
	public function isBotLike(): bool {
		$haystack = \strtolower( $this->value );

		foreach ( self::BOT_MARKERS as $marker ) {
			if ( \str_contains( $haystack, $marker ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stable short fingerprint for correlation without storing the header.
	 *
	 * @return string
	 */
	public function fingerprint(): string {
		return \substr( \hash( 'sha256', $this->value ), 0, 16 );
	}

	/**
	 * Equality.
	 *
	 * @param self $other Other agent.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->value === $other->value;
	}

	/**
	 * Capped value.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->value;
	}
}
