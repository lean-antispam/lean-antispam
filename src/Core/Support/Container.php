<?php
/**
 * Minimal PSR-11 container used by platform bootstrap code.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use Psr\Container\ContainerInterface;

/**
 * Not a service locator for Core code: only bootstrap wiring asks for services (ADR-007).
 */
final class Container implements ContainerInterface {

	/**
	 * Factories creating a new instance per call.
	 *
	 * @var array<string, callable(self):object>
	 */
	private array $factories = array();

	/**
	 * Factories creating one shared instance.
	 *
	 * @var array<string, callable(self):object>
	 */
	private array $singletons = array();

	/**
	 * Already created shared instances.
	 *
	 * @var array<string, object>
	 */
	private array $instances = array();

	/**
	 * Registers a fresh-instance factory.
	 *
	 * @param string                $id Service id.
	 * @param callable(self):object $factory Factory.
	 * @return void
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
	}

	/**
	 * Registers a shared-instance factory.
	 *
	 * @param string                $id Service id.
	 * @param callable(self):object $factory Factory.
	 * @return void
	 */
	public function singleton( string $id, callable $factory ): void {
		$this->singletons[ $id ] = $factory;
	}

	/**
	 * Whether the id is known.
	 *
	 * @param string $id Service id.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] ) || isset( $this->singletons[ $id ] ) || isset( $this->instances[ $id ] );
	}

	/**
	 * Resolves a service.
	 *
	 * @param string $id Service id.
	 * @return object
	 *
	 * @throws ServiceNotFound When the argument is invalid.
	 */
	public function get( string $id ): object {
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		if ( isset( $this->singletons[ $id ] ) ) {
			$instance               = ( $this->singletons[ $id ] )( $this );
			$this->instances[ $id ] = $instance;

			return $instance;
		}

		if ( isset( $this->factories[ $id ] ) ) {
			return ( $this->factories[ $id ] )( $this );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed; adapters escape at render time.
		throw new ServiceNotFound( 'Service "' . $id . '" is not registered.' );
	}
}
