<?php
/**
 * The matching rule shared by every platform: which values a pattern is compared with, and how.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Domain\Submission;

/**
 * Storage differs per platform (a table on WordPress, config in a standalone host), but "does this
 * submission match the site's pattern" must not: one implementation, two adapters (ADR-078).
 *
 * Values are derived, never stored: the email address, its domain, the address and the user agent.
 * Nothing a visitor submits is written to a list — the rows are patterns the owner typed.
 */
final class ListMatcher {

	/**
	 * Values a pattern can be compared with.
	 *
	 * @param Submission $submission Submission.
	 * @return array<string,string> Subject kind => value, empty entries removed.
	 */
	public static function values( Submission $submission ): array {
		$values = array();
		$email  = $submission->email();

		if ( null !== $email ) {
			$normalized       = $email->normalized();
			$values['email']  = $normalized;
			$at               = \strrpos( $normalized, '@' );
			$values['domain'] = false === $at ? $normalized : \substr( $normalized, $at + 1 );
		}

		$ip = $submission->ip();

		if ( null !== $ip ) {
			$values['ip'] = (string) $ip;
		}

		$values['user_agent'] = $submission->userAgent()->value();

		return \array_filter(
			$values,
			static fn ( string $value ): bool => '' !== $value
		);
	}

	/**
	 * Rows of one list that match the submission, in the order they were given.
	 *
	 * @param iterable<array{list_kind:string,subject_kind:string,pattern:string}> $rows Stored rows.
	 * @param string                                                               $listKind Allow or deny.
	 * @param Submission                                                           $submission Submission.
	 * @return list<array{list_kind:string,subject_kind:string,pattern:string}> Matched rows.
	 */
	public static function matching( iterable $rows, string $listKind, Submission $submission ): array {
		$values = self::values( $submission );

		if ( array() === $values ) {
			return array();
		}

		$matched = array();

		foreach ( $rows as $row ) {
			if ( $row['list_kind'] !== $listKind ) {
				continue;
			}

			$value = $values[ $row['subject_kind'] ] ?? '';

			if ( '' !== $value && GlobPattern::matches( $row['pattern'], $value ) ) {
				$matched[] = $row;
			}
		}

		return $matched;
	}
}
