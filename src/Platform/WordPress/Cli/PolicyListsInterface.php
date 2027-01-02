<?php
/**
 * The add-on's allow/deny lists, as a policy document sees them (ADR-099).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

/**
 * Why a filter seam rather than a dependency: the lists belong to the paid half (ADR-078), Core must
 * not grow a paid concept, and a free install must export a document with an empty `lists` section
 * instead of failing. The add-on answers `antispam_policy_lists` and listens on
 * `antispam_policy_lists_import`; without it both calls are harmless no-ops.
 */
interface PolicyListsInterface {

	/**
	 * Current lists: `allow` and `deny`, each a list of strings.
	 *
	 * @return array{allow:list<string>,deny:list<string>}
	 */
	public function read(): array;

	/**
	 * Replaces the lists.
	 *
	 * @param array{allow:list<string>,deny:list<string>} $lists Lists to store.
	 * @return void
	 */
	public function write( array $lists ): void;
}
