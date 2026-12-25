<?php
/**
 * Thrown when a container id is unknown (PSR-11 NotFoundExceptionInterface).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

/**
 * The message never contains personal data; ids are class names or slugs.
 */
final class ServiceNotFound extends RuntimeException implements NotFoundExceptionInterface {
}
