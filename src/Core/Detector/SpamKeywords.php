<?php
/**
 * Spam keyword corpus used by the keyword detector.
 *
 * @package AntiSpam\Core\Detector
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Detector;

/**
 * Deliberately short and multilingual: pure keyword lists age badly and produce false positives,
 * so this is one input among many and never a decision on its own.
 */
final class SpamKeywords {

	/**
	 * Lowercase keywords and phrases.
	 *
	 * @var list<string>
	 */
	public const WORDS = array(
		// English.
		'buy now',
		'cheap',
		'click here',
		'crypto',
		'free money',
		'guaranteed',
		'loan',
		'no prescription',
		'porn',
		'seo services',
		'viagra',
		'weight loss',
		'work from home',
		'casino',
		'bitcoin',
		'escort',
		// Ukrainian / Russian.
		'заробити',
		'займ',
		'кредит без',
		'купити дешево',
		'порно',
		'секс',
		'казино',
		'ставки',
		'биткоин',
		'заработок',
		'быстрый займ',
		// German / Spanish / Portuguese.
		'kredit ohne',
		'günstig kaufen',
		'schnell geld',
		'comprar barato',
		'dinero facil',
		'credito rapido',
		'comprar barato agora',
	);

	/**
	 * Maximum characters of content inspected; longer texts are truncated upstream.
	 */
	public const MAX_SCAN_CHARS = 4096;

	/**
	 * How many distinct keywords matched.
	 *
	 * @param string $text Lowercased text.
	 * @return list<string> Matched keywords.
	 */
	public static function matches( string $text ): array {
		$haystack = \strtolower( \substr( $text, 0, self::MAX_SCAN_CHARS ) );
		$found    = array();

		foreach ( self::WORDS as $word ) {
			if ( \str_contains( $haystack, $word ) ) {
				$found[] = $word;
			}
		}

		return $found;
	}
}
