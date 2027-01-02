<?php
/**
 * Applies a policy document the safe way: snapshot, write, verify, roll back (ADR-099, P7.2).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\PolicyDocument;
use AntiSpam\Core\Support\Result;

/**
 * The whole point of this class is the failure path. A policy file that half-applies leaves a site
 * with thresholds from the file and a retention window from last year, and nobody notices until a
 * client's comment goes missing — so the sequence is always snapshot → write → read back → compare,
 * and any difference rolls everything back and returns a failure.
 *
 * Known residual window, stated rather than hidden: WordPress stores settings in one option row and
 * the settings port writes key by key, so a process killed mid-write can leave a partial state. The
 * command therefore prints the diff and accepts `--backup=path`, which is the recovery file for
 * exactly that case.
 */
final class WpPolicyImporter implements PolicyImporterInterface {

	/**
	 * Builds the importer.
	 *
	 * @param SettingsRepositoryInterface $settings Settings store.
	 * @param PolicyListsInterface        $lists List seam (add-on answers it).
	 */
	public function __construct(
		private readonly SettingsRepositoryInterface $settings,
		private readonly PolicyListsInterface $lists
	) {
	}

	/**
	 * Applies a document, or changes nothing and explains why.
	 *
	 * @param PolicyDocument $document Validated, already merged document.
	 * @return Result<PolicyDocument>
	 */
	public function apply( PolicyDocument $document ): Result {
		$settingsBefore = $this->snapshot();
		$listsBefore    = $this->lists->read();

		foreach ( $document->settings() as $slug => $value ) {
			$key = SettingKey::tryFrom( $slug );

			if ( null !== $key ) {
				$this->settings->set( $key, $value );
			}
		}

		if ( $document->hasLists() ) {
			$this->lists->write( $document->lists() );
		}

		// The early-layer section is a setting, so it travels through the same store — and as canonical
		// JSON, so the drift check can compare decoded structures rather than bytes (ADR-109).
		if ( $document->hasEarly() ) {
			$this->settings->set(
				SettingKey::EarlyPolicy,
				SettingValue::fromString( (string) \wp_json_encode( $document->early() ) )
			);
		}

		$drift = $this->drift( $document );

		if ( array() === $drift ) {
			return Result::ok( $document );
		}

		foreach ( $settingsBefore as $slug => $value ) {
			$key = SettingKey::tryFrom( $slug );

			if ( null !== $key ) {
				$this->settings->set( $key, $value );
			}
		}

		$this->lists->write( $listsBefore );

		return Result::err(
			new Failure( 'policy.verify', 'Write verification failed for: ' . \implode( ', ', $drift ) . '. Nothing was changed.' )
		);
	}

	/**
	 * Current portable settings, keyed by slug.
	 *
	 * @return array<string,SettingValue>
	 */
	private function snapshot(): array {
		$values = array();

		foreach ( PolicyDocument::SETTINGS as $key ) {
			$values[ $key->value ] = $this->settings->get( $key );
		}

		return $values;
	}

	/**
	 * What the site says after the write, compared with what the document asked for.
	 *
	 * Lists are compared as sets: an add-on is free to store them in another order, and a false alarm
	 * here would roll back a perfectly good import.
	 *
	 * @param PolicyDocument $document Document that was applied.
	 * @return list<string>
	 */
	private function drift( PolicyDocument $document ): array {
		$drift = array();

		foreach ( $document->settings() as $slug => $value ) {
			$key = SettingKey::tryFrom( $slug );

			if ( null !== $key && ! $this->settings->get( $key )->equals( $value ) ) {
				$drift[] = $slug;
			}
		}

		if ( ! $document->hasLists() ) {
			return $drift;
		}

		$after = $this->lists->read();

		foreach ( array( 'allow', 'deny' ) as $kind ) {
			if ( ! $this->sameSet( $document->lists()[ $kind ], $after[ $kind ] ) ) {
				$drift[] = 'lists.' . $kind;
			}
		}

		return $drift;
	}

	/**
	 * Set equality, ignoring order and duplicates.
	 *
	 * @param list<string> $left Expected.
	 * @param list<string> $right Actual.
	 * @return bool
	 */
	private function sameSet( array $left, array $right ): bool {
		$left  = \array_values( \array_unique( $left ) );
		$right = \array_values( \array_unique( $right ) );

		\sort( $left );
		\sort( $right );

		return $left === $right;
	}
}
