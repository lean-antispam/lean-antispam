<?php
/**
 * Port: cache, reused from PSR-16 instead of inventing a new shape (ADR-007).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use Psr\SimpleCache\CacheInterface as PsrCacheInterface;

/**
 * No own methods on purpose: PSR-16 already covers get/set/delete/TTL, and our port-size
 * rule (≤3 methods) counts only methods declared here.
 */
interface CacheInterface extends PsrCacheInterface {
}
