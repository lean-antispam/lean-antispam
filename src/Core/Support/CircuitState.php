<?php
/**
 * Circuit breaker states (docs/ARCHITECTURE.md §7).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

/**
 * Closed → Open after repeated failures → HalfOpen after cooldown.
 */
enum CircuitState: string {

	case Closed   = 'closed';
	case Open     = 'open';
	case HalfOpen = 'half_open';
}
