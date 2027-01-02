<?php
/**
 * Standalone lists against the shared contract (docs/TESTING.md T5, ADR-078).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Platform\Standalone\Adapter\StandaloneCustomList;
use PHPUnit\Framework\Attributes\Group;

/**
 * Entries come from the host configuration, so the double is just an array.
 */
#[Group( 'standalone' )]
final class StandaloneCustomListContractTest extends CustomListContract {

	/**
	 * List over the given entries.
	 *
	 * @param list<array{list:string,kind:string,pattern:string}> $entries Rows.
	 * @return CustomListInterface
	 */
	protected function lists( array $entries ): CustomListInterface {
		return new StandaloneCustomList( $entries );
	}
}
