<?php
/**
 * Standalone adapter for the site's lists: they come from the host configuration (ADR-078).
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Support\ListMatcher;

/**
 * A host that runs Core directly has no admin screen and no table: it passes the lists in, the same
 * way it passes settings. Matching is the shared {@see ListMatcher}, so an entry means the same thing
 * on every platform.
 */
final class StandaloneCustomList implements CustomListInterface {

	/**
	 * Rows, already normalised to `list_kind`/`subject_kind`/`pattern`.
	 *
	 * @var list<array{list_kind:string,subject_kind:string,pattern:string}>
	 */
	private readonly array $rows;

	/**
	 * Builds the list.
	 *
	 * @param iterable<array{list?:string,kind?:string,pattern?:string}> $entries Host configuration.
	 */
	public function __construct( iterable $entries = array() ) {
		$rows = array();

		foreach ( $entries as $entry ) {
			$kind    = isset( $entry['list'] ) ? \strtolower( \trim( $entry['list'] ) ) : '';
			$subject = isset( $entry['kind'] ) ? \strtolower( \trim( $entry['kind'] ) ) : '';
			$pattern = isset( $entry['pattern'] ) ? \strtolower( \trim( $entry['pattern'] ) ) : '';

			if ( ! \in_array( $kind, array( 'allow', 'deny' ), true ) || '' === $subject || '' === $pattern ) {
				continue;
			}

			$rows[] = array(
				'list_kind'    => $kind,
				'subject_kind' => $subject,
				'pattern'      => $pattern,
			);
		}

		$this->rows = $rows;
	}

	/**
	 * Whether the submission matches the allow list.
	 *
	 * @param Submission $submission Submission.
	 * @return bool
	 */
	public function allows( Submission $submission ): bool {
		return array() !== ListMatcher::matching( $this->rows, 'allow', $submission );
	}

	/**
	 * Deny patterns that match the submission.
	 *
	 * @param Submission $submission Submission.
	 * @return list<string>
	 */
	public function denies( Submission $submission ): array {
		$patterns = array();

		foreach ( ListMatcher::matching( $this->rows, 'deny', $submission ) as $row ) {
			$patterns[] = $row['pattern'];
		}

		return $patterns;
	}
}
