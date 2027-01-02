<?php
/**
 * Crawlers we must never rate-limit, whatever their address (P7.5, ADR-107).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Domain\UserAgent;

/**
 * A user agent is free to fake, so this list never *allows* anything outright: it exempts a request
 * from the flood counters, and it never overrides the signed address list. The worst case of a lie is
 * therefore "spam was counted less", not "a customer was blocked" — the only asymmetry that matters
 * for a list of this kind.
 *
 * The names are the documented crawlers of the model and search vendors: an SEO-driven site that
 * throttles them loses ranking, and a rate limiter that cannot tell a crawler from a script is a rate
 * limiter people uninstall.
 */
final class GoodBots {

	/**
	 * Lower-case markers of declared, documented crawlers.
	 *
	 * @var list<string>
	 */
	private const MARKERS = array(
		'gptbot',
		'oai-searchbot',
		'chatgpt-user',
		'claudebot',
		'claude-web',
		'anthropic-ai',
		'google-extended',
		'googlebot',
		'bingbot',
		'applebot',
		'perplexitybot',
		'ccbot',
	);

	/**
	 * The markers this list knows, for the report that shows which crawlers we let through.
	 *
	 * @return list<string>
	 */
	public static function markers(): array {
		return self::MARKERS;
	}

	/**
	 * Which known crawler the request claims to be.
	 *
	 * @param UserAgent|null $userAgent Declared agent.
	 * @return string|null Matched marker, null when it is not a known crawler.
	 */
	public static function claimed( ?UserAgent $userAgent ): ?string {
		if ( null === $userAgent ) {
			return null;
		}

		// Cheap gate first: 0,9 µs for an ordinary browser, before any marker is compared.
		if ( ! $userAgent->isBotLike() ) {
			return null;
		}

		$haystack = \strtolower( $userAgent->value() );

		foreach ( self::MARKERS as $marker ) {
			if ( \str_contains( $haystack, $marker ) ) {
				return $marker;
			}
		}

		return null;
	}
}
