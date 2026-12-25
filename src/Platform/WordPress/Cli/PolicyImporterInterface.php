<?php
/**
 * Applies a validated policy document to this site (ADR-099, P7.2).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

use AntiSpam\Core\Support\PolicyDocument;
use AntiSpam\Core\Support\Result;

/**
 * One method, one job: write a document that has already been validated and merged. The command owns
 * reading, diffing and dry-run; the importer owns snapshot → write → verify → rollback, so the
 * dangerous half lives in one place and can be tested against a fake settings store.
 */
interface PolicyImporterInterface {

	/**
	 * Applies a document.
	 *
	 * @param PolicyDocument $document Fully validated, already merged document.
	 * @return Result<PolicyDocument> Successful value is the applied document; a failure means nothing was changed.
	 */
	public function apply( PolicyDocument $document ): Result;
}
