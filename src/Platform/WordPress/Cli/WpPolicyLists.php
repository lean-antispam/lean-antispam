<?php
/**
 * Filter seam for the add-on's lists (ADR-099, ADR-078).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

use AntiSpam\Core\Support\PolicyDocument;

/**
 * The free build answers nothing and stores nothing: a policy file from a free site simply has an
 * empty `lists` section. That is deliberate — exporting an empty list is honest, while a failed
 * export because a paid feature is missing would be a bug report.
 */
final class WpPolicyLists implements PolicyListsInterface {

	/**
	 * Asks the add-on for the lists.
	 *
	 * @return array{allow:list<string>,deny:list<string>}
	 */
	public function read(): array {
		$lists = \apply_filters( 'antispam_policy_lists', array() );

		$allow = \is_array( $lists ) && isset( $lists['allow'] ) && \is_array( $lists['allow'] ) ? $lists['allow'] : array();
		$deny  = \is_array( $lists ) && isset( $lists['deny'] ) && \is_array( $lists['deny'] ) ? $lists['deny'] : array();

		return array(
			'allow' => $this->strings( $allow ),
			'deny'  => $this->strings( $deny ),
		);
	}

	/**
	 * Hands the lists to the add-on, capped like any document list.
	 *
	 * @param array{allow:list<string>,deny:list<string>} $lists Lists to store.
	 * @return void
	 */
	public function write( array $lists ): void {
		\do_action(
			'antispam_policy_lists_import',
			array(
				'allow' => \array_slice( $this->strings( $lists['allow'] ), 0, PolicyDocument::LIST_LIMIT ),
				'deny'  => \array_slice( $this->strings( $lists['deny'] ), 0, PolicyDocument::LIST_LIMIT ),
			)
		);
	}

	/**
	 * Keeps strings only — an add-on that answers with something else sells less, not more (ADR-084).
	 *
	 * @param array<mixed> $entries Raw entries.
	 * @return list<string>
	 */
	private function strings( array $entries ): array {
		$out = array();

		foreach ( $entries as $entry ) {
			if ( \is_string( $entry ) && '' !== $entry ) {
				$out[] = $entry;
			}
		}

		return $out;
	}
}
