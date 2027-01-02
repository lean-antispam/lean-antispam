<?php
/**
 * Port: read-only access to bundled datasets (ADR-001).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\DatasetVersion;
use AntiSpam\Core\Domain\Subject;

/**
 * Implementations must be hash-verified at load time and never throw on corrupt data —
 * they degrade to the previous known-good version (T9.4, T9.5).
 */
interface DatasetProviderInterface {

	/**
	 * Version of the loaded dataset, used for cache invalidation.
	 *
	 * @param DatasetId $id Dataset.
	 * @return DatasetVersion
	 */
	public function version( DatasetId $id ): DatasetVersion;

	/**
	 * Membership test.
	 *
	 * @param DatasetId $id Dataset.
	 * @param Subject   $subject Subject.
	 * @return bool
	 */
	public function has( DatasetId $id, Subject $subject ): bool;

	/**
	 * All entries, for warm-up and diagnostics.
	 *
	 * @param DatasetId $id Dataset.
	 * @return iterable<string>
	 */
	public function entries( DatasetId $id ): iterable;
}
