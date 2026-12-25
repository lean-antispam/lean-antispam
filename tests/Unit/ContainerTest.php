<?php
/**
 * Unit tests for the PSR-11 container (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Support\Container;
use AntiSpam\Core\Support\NullTranslator;
use AntiSpam\Core\Support\ServiceNotFound;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Wiring only: no Core code should reach into the container.
 */
final class ContainerTest extends TestCase {

	/**
	 * A factory id resolves and is re-created per call.
	 *
	 * @return void
	 */
	public function test_factory_creates_new_instance(): void {
		$container = new Container();
		$container->set( 'service', static fn (): stdClass => new stdClass() );

		self::assertTrue( $container->has( 'service' ) );
		self::assertTrue( $container->get( 'service' ) !== $container->get( 'service' ) );
	}

	/**
	 * A singleton id resolves to the same instance.
	 *
	 * @return void
	 */
	public function test_singleton_is_shared(): void {
		$container = new Container();
		$container->singleton( 'translator', static fn (): NullTranslator => new NullTranslator() );

		self::assertSame( $container->get( 'translator' ), $container->get( 'translator' ) );
	}

	/**
	 * Unknown ids fail loudly.
	 *
	 * @return void
	 */
	public function test_unknown_id_throws(): void {
		self::assertFalse( ( new Container() )->has( 'missing' ) );

		$threw = false;

		try {
			( new Container() )->get( 'missing' );
		} catch ( ServiceNotFound $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}
}
