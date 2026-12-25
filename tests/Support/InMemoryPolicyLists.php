<?php
/**
 * Test double: the add-on's list seam, in memory (ADR-099).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Platform\WordPress\Cli\PolicyListsInterface;

/**
 * Mirrors the contract: `read()` always returns both keys, `write()` replaces them. `$reverse` exists
 * to prove that an add-on storing lists in another order is not treated as a failed import.
 *
 * The constructor normalises the input: a caller passing only `allow` must get an empty `deny` back,
 * because a real add-on can answer with either half missing.
 */
final class InMemoryPolicyLists implements PolicyListsInterface {

	/**
	 * Writes performed.
	 *
	 * @var int
	 */
	public int $writes = 0;

	/**
	 * Current lists.
	 *
	 * @var array{allow:list<string>,deny:list<string>}
	 */
	private array $lists;

	/**
	 * Builds the double.
	 *
	 * @param array{allow?:list<string>,deny?:list<string>} $lists Initial lists.
	 * @param bool                                          $reverse Reverse on read.
	 */
	public function __construct( array $lists = array(), private readonly bool $reverse = false ) {
		$this->lists = array(
			'allow' => \array_values( $lists['allow'] ?? array() ),
			'deny'  => \array_values( $lists['deny'] ?? array() ),
		);
	}

	/**
	 * Current lists.
	 *
	 * @return array{allow:list<string>,deny:list<string>}
	 */
	public function read(): array {
		return $this->reverse
			? array(
				'allow' => \array_reverse( $this->lists['allow'] ),
				'deny'  => \array_reverse( $this->lists['deny'] ),
			)
			: $this->lists;
	}

	/**
	 * Replaces the lists.
	 *
	 * @param array{allow:list<string>,deny:list<string>} $lists Lists.
	 * @return void
	 */
	public function write( array $lists ): void {
		$this->lists = array(
			'allow' => \array_values( $lists['allow'] ),
			'deny'  => \array_values( $lists['deny'] ),
		);

		++$this->writes;
	}
}
