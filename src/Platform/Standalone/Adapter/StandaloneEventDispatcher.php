<?php
/**
 * Events for a host that has no hook system: a bounded in-process log plus an optional PSR-3 sink.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/**
 * A long-running host (queue worker, daemon) cannot keep every event forever, so the buffer is
 * capped: it exists for diagnostics and tests, not as storage. Bind a real collector — queue,
 * metrics, log shipper — in production.
 */
final class StandaloneEventDispatcher implements EventDispatcherInterface {

	/**
	 * How many events the buffer keeps.
	 */
	public const BUFFER = 100;

	/**
	 * Recent events, oldest first.
	 *
	 * @var list<array{event:string,payload:array<string,mixed>}>
	 */
	private array $buffered = array();

	/**
	 * Builds the dispatcher.
	 *
	 * @param LoggerInterface|null $logger Optional sink.
	 */
	public function __construct( private readonly ?LoggerInterface $logger = null ) {
	}

	/**
	 * Records an event and forwards it to the logger when one is bound.
	 *
	 * @param string              $event Event name.
	 * @param array<string,mixed> $payload Event facts.
	 * @return void
	 */
	public function dispatch( string $event, array $payload = array() ): void {
		$this->buffered[] = array(
			'event'   => $event,
			'payload' => $payload,
		);

		if ( \count( $this->buffered ) > self::BUFFER ) {
			$this->buffered = \array_slice( $this->buffered, -self::BUFFER );
		}

		$this->logger?->debug( 'antispam event: ' . $event, $payload );
	}

	/**
	 * Recent events.
	 *
	 * @return list<array{event:string,payload:array<string,mixed>}>
	 */
	public function buffered(): array {
		return $this->buffered;
	}

	/**
	 * Names of the recent events, in order.
	 *
	 * @return list<string>
	 */
	public function names(): array {
		return \array_map( static fn( array $entry ): string => $entry['event'], $this->buffered );
	}
}
