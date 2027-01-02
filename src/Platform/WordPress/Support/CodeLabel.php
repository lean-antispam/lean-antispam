<?php
/**
 * Human wording for the codes the log stores: reasons, actions and entry points.
 *
 * `Reason`, `Action` and `SubmissionKind` values are part of the public API and of the stored log
 * (ADR-009), so they stay machine words in the database and in the exported CSV. The screens that
 * show them to a site owner print these labels instead, falling back to the raw code for a value
 * this version does not know.
 *
 * The action label is the Status screen's own wording (`status.action.*`, ADR-076/UI-plan U5): two
 * renderings of one decision would eventually disagree.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

use AntiSpam\Core\Contract\TranslatorInterface;

/**
 * One home for the code → translation-key rules, shared by the free and the paid screen.
 */
final class CodeLabel {

	/**
	 * Translation key of a stored reason code.
	 *
	 * @param string $code Stored reason code, e.g. `rate_limited`.
	 * @return string
	 */
	public static function reasonKey( string $code ): string {
		return 'reason.' . $code;
	}

	/**
	 * Translated label for one reason code, or the code itself when it has no label.
	 *
	 * @param string              $code Stored reason code.
	 * @param TranslatorInterface $translator Translations.
	 * @return string
	 */
	public static function reason( string $code, TranslatorInterface $translator ): string {
		return self::translate( self::reasonKey( $code ), $code, $translator );
	}

	/**
	 * A comma-separated `reasons` column as readable labels.
	 *
	 * @param string              $raw Stored reasons, e.g. `honeypot,rate_limited`.
	 * @param TranslatorInterface $translator Translations.
	 * @return string
	 */
	public static function reasons( string $raw, TranslatorInterface $translator ): string {
		$labels = array();

		foreach ( \explode( ',', $raw ) as $code ) {
			$code = \trim( $code );

			if ( '' !== $code ) {
				$labels[] = self::reason( $code, $translator );
			}
		}

		return \implode( ', ', $labels );
	}

	/**
	 * Translated label for an action (`allow`, `challenge`, `review`, `block`).
	 *
	 * @param string              $action Stored action.
	 * @param TranslatorInterface $translator Translations.
	 * @return string
	 */
	public static function action( string $action, TranslatorInterface $translator ): string {
		return self::translate( 'status.action.' . $action, $action, $translator );
	}

	/**
	 * Translation key of an entry-point kind (`comment`, `contact_form`, `user`, `order`, …).
	 *
	 * @param string $kind Stored kind.
	 * @return string
	 */
	public static function kindKey( string $kind ): string {
		return 'kind.' . $kind;
	}

	/**
	 * Translated label for an entry-point kind.
	 *
	 * @param string              $kind Stored kind.
	 * @param TranslatorInterface $translator Translations.
	 * @return string
	 */
	public static function kind( string $kind, TranslatorInterface $translator ): string {
		return self::translate( self::kindKey( $kind ), $kind, $translator );
	}

	/**
	 * One key lookup, with the code itself as the fallback for a value this build does not know.
	 *
	 * @param string              $key Translation key.
	 * @param string              $code Raw code.
	 * @param TranslatorInterface $translator Translations.
	 * @return string
	 */
	private static function translate( string $key, string $code, TranslatorInterface $translator ): string {
		$label = $translator->t( $key );

		return $key === $label ? $code : $label;
	}
}
