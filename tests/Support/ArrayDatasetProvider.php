<?php
/**
 * Test double: dataset provider backed by arrays.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\DatasetProviderInterface;
use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\DatasetVersion;
use AntiSpam\Core\Domain\Subject;

/**
 * Keeps detector tests free of file I/O while exercising the real port contract.
 */
final class ArrayDatasetProvider implements DatasetProviderInterface {

	/**
	 * Builds the provider.
	 *
	 * @param array<string, array<string, list<string>>> $data Dataset id => kind => values.
	 * @param string                                     $version Reported version.
	 */
	public function __construct(
		private readonly array $data = array(),
		private readonly string $version = 'test-1'
	) {
	}

	/**
	 * Reported version.
	 *
	 * @param DatasetId $id Dataset.
	 * @return DatasetVersion
	 */
	public function version( DatasetId $id ): DatasetVersion {
		unset( $id );

		return DatasetVersion::fromString( $this->version );
	}

	/**
	 * Membership test.
	 *
	 * @param DatasetId $id Dataset.
	 * @param Subject   $subject Subject.
	 * @return bool
	 */
	public function has( DatasetId $id, Subject $subject ): bool {
		$values = $this->data[ $id->value() ][ $subject->kind() ] ?? array();

		return \in_array( $subject->value(), $values, true );
	}

	/**
	 * All values of a dataset.
	 *
	 * @param DatasetId $id Dataset.
	 * @return iterable<string>
	 */
	public function entries( DatasetId $id ): iterable {
		foreach ( $this->data[ $id->value() ] ?? array() as $values ) {
			foreach ( $values as $value ) {
				yield $value;
			}
		}
	}
}
