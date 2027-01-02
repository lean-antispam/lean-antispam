<?php
/**
 * Raised by the recording output instead of exiting, so a test can assert on a refusal (ADR-099).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use RuntimeException;

/**
 * `WP_CLI::error()` halts the process; a unit test cannot be halted, so the fake output throws instead.
 * The message is the assertion surface — it is what an operator would read.
 */
final class CliFailureException extends RuntimeException {
}
