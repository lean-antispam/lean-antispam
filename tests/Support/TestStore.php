<?php
/**
 * Test double: option/transient store shared with the WordPress function stubs.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

/**
 * An object (not a by-reference array) so closures can capture it without type juggling.
 */
final class TestStore {

	/**
	 * Stored values.
	 *
	 * @var array<string,mixed>
	 */
	private array $values = array();

	/**
	 * Reads a value.
	 *
	 * @param string $name Key.
	 * @param mixed  $fallback Fallback when unset.
	 * @return mixed
	 */
	public function get( string $name, mixed $fallback = false ): mixed {
		return $this->values[ $name ] ?? $fallback;
	}

	/**
	 * Writes a value.
	 *
	 * @param string $name Key.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public function set( string $name, mixed $value ): bool {
		$this->values[ $name ] = $value;

		return true;
	}

	/**
	 * Writes only when the key is free (mirrors add_option semantics).
	 *
	 * @param string $name Key.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public function add( string $name, mixed $value ): bool {
		if ( \array_key_exists( $name, $this->values ) ) {
			return false;
		}

		$this->values[ $name ] = $value;

		return true;
	}

	/**
	 * Deletes a value.
	 *
	 * @param string $name Key.
	 * @return bool
	 */
	public function delete( string $name ): bool {
		unset( $this->values[ $name ] );

		return true;
	}

	/**
	 * Whether the key exists.
	 *
	 * @param string $name Key.
	 * @return bool
	 */
	public function has( string $name ): bool {
		return \array_key_exists( $name, $this->values );
	}

	/**
	 * All values.
	 *
	 * @return array<string,mixed>
	 */
	public function all(): array {
		return $this->values;
	}

	/**
	 * Empties the store.
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->values = array();
	}
}
