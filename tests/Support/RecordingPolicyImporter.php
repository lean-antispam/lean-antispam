<?php
/**
 * Test double: a policy importer that records and never writes (ADR-099).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Support\PolicyDocument;
use AntiSpam\Core\Support\Result;
use AntiSpam\Platform\WordPress\Cli\PolicyImporterInterface;

/**
 * Exists so the command tests can prove *whether* a write happened: `--dry-run` and a missing `--yes`
 * must leave `$documents` empty, and a real import must hand over exactly one document.
 */
final class RecordingPolicyImporter implements PolicyImporterInterface {

	/**
	 * Documents that reached the importer.
	 *
	 * @var list<PolicyDocument>
	 */
	public array $documents = array();

	/**
	 * Records the document.
	 *
	 * @param PolicyDocument $document Document.
	 * @return Result<PolicyDocument>
	 */
	public function apply( PolicyDocument $document ): Result {
		$this->documents[] = $document;

		return Result::ok( $document );
	}
}
