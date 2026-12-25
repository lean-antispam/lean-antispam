<?php
/**
 * Policy documents: schema 1, whitelist only, three merge modes (ADR-099, P7.2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\PolicyDocument;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The rules this file protects: a file that half-applies must not apply at all, a secret must never
 * leave the site, and merging lists must never silently wipe a client's allow list.
 */
final class PolicyDocumentTest extends TestCase {

	/**
	 * A document built from a site survives a round trip through JSON unchanged.
	 *
	 * @return void
	 */
	public function test_round_trip_preserves_settings_and_lists(): void {
		$site = PolicyDocument::fromSite(
			array(
				SettingKey::ThresholdBlock->value => SettingValue::fromInt( 65 ),
				SettingKey::FailMode->value       => SettingValue::fromString( FailMode::FailClosed->value ),
				SettingKey::DryRun->value         => SettingValue::fromBool( true ),
			),
			array(
				'allow' => array( 'client@example.com' ),
				'deny'  => array( 'spam.example' ),
			),
			'2026-12-10T12:00:00+00:00'
		);

		$parsed = PolicyDocument::parse( $site->toJson() );

		self::assertTrue( $parsed->isOk(), (string) $parsed->failure()?->code() );

		$document = $parsed->unwrap();
		self::assertInstanceOf( PolicyDocument::class, $document );
		self::assertSame( 65, $document->settings()[ SettingKey::ThresholdBlock->value ]->asInt() );
		self::assertSame( FailMode::FailClosed->value, $document->settings()[ SettingKey::FailMode->value ]->asString() );
		self::assertTrue( $document->settings()[ SettingKey::DryRun->value ]->asBool() );
		self::assertSame( array( 'client@example.com' ), $document->lists()['allow'] );
		self::assertSame( array( 'spam.example' ), $document->lists()['deny'] );
		self::assertSame( PolicyDocument::SCHEMA, $document->toArray()['schema'] );
		self::assertSame( PolicyDocument::PLUGIN, $document->toArray()['plugin'] );
	}

	/**
	 * A secret is never portable, even if a caller hands it over.
	 *
	 * @return void
	 */
	public function test_secrets_never_reach_the_document(): void {
		$document = PolicyDocument::fromSite(
			array(
				SettingKey::ReputationApiKey->value => SettingValue::fromString( 'abcdefghijklmnop' ),
				SettingKey::ThresholdBlock->value   => SettingValue::fromInt( 70 ),
			)
		);

		$json = $document->toJson();

		self::assertStringNotContainsString( SettingKey::ReputationApiKey->value, $json );
		self::assertStringNotContainsString( 'abcdefghijklmnop', $json );
	}

	/**
	 * An unknown or non-portable key is refused by name, not skipped.
	 *
	 * @return void
	 */
	public function test_unknown_key_is_refused(): void {
		$result = PolicyDocument::parse(
			$this->json(
				array(
					'threshold_block'    => 70,
					'reputation_api_key' => 'x',
				)
			)
		);

		$failure = $result->failure();

		self::assertNotNull( $failure );
		self::assertSame( 'policy.unknown_key', $failure->code() );
		self::assertStringContainsString( 'reputation_api_key', $failure->detail() );
	}

	/**
	 * A schema mismatch is refused instead of guessed at.
	 *
	 * @return void
	 */
	public function test_foreign_schema_and_plugin_are_refused(): void {
		$schema = PolicyDocument::parse(
			(string) \json_encode(
				array(
					'schema' => 2,
					'plugin' => PolicyDocument::PLUGIN,
				)
			)
		);
		$plugin = PolicyDocument::parse(
			(string) \json_encode(
				array(
					'schema' => PolicyDocument::SCHEMA,
					'plugin' => 'other',
				)
			)
		);

		self::assertSame( 'policy.schema', $schema->failure()?->code() );
		self::assertSame( 'policy.plugin', $plugin->failure()?->code() );
	}

	/**
	 * Garbage is a refusal, never an empty policy.
	 *
	 * @return void
	 */
	public function test_invalid_json_is_refused(): void {
		$result = PolicyDocument::parse( 'not json at all' );

		self::assertSame( 'policy.invalid_json', $result->failure()?->code() );
	}

	/**
	 * Types and ranges are enforced on import, because the scorer trusts its settings.
	 *
	 * @return void
	 */
	public function test_types_and_ranges_are_enforced(): void {
		self::assertSame(
			'policy.type',
			PolicyDocument::parse( $this->json( array( 'threshold_block' => '70' ) ) )->failure()?->code()
		);
		self::assertSame(
			'policy.type',
			PolicyDocument::parse( $this->json( array( 'dry_run' => 1 ) ) )->failure()?->code()
		);
		self::assertSame(
			'policy.range',
			PolicyDocument::parse( $this->json( array( 'threshold_block' => 101 ) ) )->failure()?->code()
		);
		self::assertSame(
			'policy.range',
			PolicyDocument::parse( $this->json( array( 'retention_days' => 0 ) ) )->failure()?->code()
		);
		self::assertSame(
			'policy.range',
			PolicyDocument::parse( $this->json( array( 'fail_mode' => 'sometimes' ) ) )->failure()?->code()
		);
	}

	/**
	 * Thresholds that cannot be satisfied by the scorer are refused with the numbers.
	 *
	 * @return void
	 */
	public function test_threshold_ordering_is_refused(): void {
		$result = PolicyDocument::parse(
			$this->json(
				array(
					'threshold_block'  => 40,
					'threshold_review' => 50,
				)
			)
		);

		$failure = $result->failure();

		self::assertNotNull( $failure );
		self::assertSame( 'policy.order', $failure->code() );
		self::assertStringContainsString( '40', $failure->detail() );
	}

	/**
	 * `replace` takes both halves from the file.
	 *
	 * @return void
	 */
	public function test_replace_mode_takes_settings_and_lists(): void {
		$merged = $this->current()->merge( $this->incoming(), PolicyDocument::MODE_REPLACE );

		self::assertSame( 55, $merged->settings()[ SettingKey::ThresholdBlock->value ]->asInt() );
		self::assertSame( array( 'new.example' ), $merged->lists()['allow'] );
	}

	/**
	 * `merge` keeps settings from the file and unions the lists.
	 *
	 * @return void
	 */
	public function test_merge_mode_unions_lists(): void {
		$merged = $this->current()->merge( $this->incoming(), PolicyDocument::MODE_MERGE );

		self::assertSame( 55, $merged->settings()[ SettingKey::ThresholdBlock->value ]->asInt() );
		self::assertSame( array( 'client@example.com', 'new.example' ), $merged->lists()['allow'] );
		self::assertSame( array( 'spam.example', 'worse.example' ), $merged->lists()['deny'] );
	}

	/**
	 * `merge-lists` is the "do not touch my thresholds" mode agencies need for a shared denylist.
	 *
	 * @return void
	 */
	public function test_merge_lists_mode_leaves_settings_alone(): void {
		$merged = $this->current()->merge( $this->incoming(), PolicyDocument::MODE_MERGE_LISTS );

		self::assertSame( 70, $merged->settings()[ SettingKey::ThresholdBlock->value ]->asInt() );
		self::assertSame( array( 'client@example.com', 'new.example' ), $merged->lists()['allow'] );
	}

	/**
	 * An unknown mode is a programming error, not a silent default.
	 *
	 * @return void
	 */
	public function test_unknown_mode_throws(): void {
		$this->expectException( InvalidArgumentException::class );

		$this->current()->merge( $this->incoming(), 'smart' );
	}

	/**
	 * The diff names one row per change and nothing when nothing changed.
	 *
	 * @return void
	 */
	public function test_diff_lists_changes(): void {
		$current = $this->current();
		$rows    = $current->diff( $this->incoming() );

		self::assertSame(
			array(
				array(
					'key'  => SettingKey::ThresholdBlock->value,
					'from' => '70',
					'to'   => '55',
				),
				array(
					'key'  => 'lists.allow',
					'from' => '1 entries',
					'to'   => '1 entries',
				),
				array(
					'key'  => 'lists.deny',
					'from' => '1 entries',
					'to'   => '1 entries',
				),
			),
			$rows
		);
		self::assertSame( array(), $current->diff( $current ), 'a document must not differ from itself' );
	}

	/**
	 * Lists are cleaned on the way in: duplicates, blanks, control characters and oversize entries go.
	 *
	 * @return void
	 */
	public function test_list_entries_are_cleaned(): void {
		$document = PolicyDocument::fromSite(
			array(),
			array(
				'allow' => array( 'a@example.com', ' a@example.com ', '', "bad\x01entry", \str_repeat( 'x', 200 ) ),
			)
		);

		self::assertSame( array( 'a@example.com' ), $document->lists()['allow'] );
		self::assertTrue( $document->hasLists() );
		self::assertFalse( PolicyDocument::fromSite( array() )->hasLists() );
	}

	/**
	 * A list entry that is not a string is refused rather than dropped silently.
	 *
	 * @return void
	 */
	public function test_non_string_list_entry_is_refused(): void {
		$json   = (string) \json_encode(
			array(
				'schema' => PolicyDocument::SCHEMA,
				'plugin' => PolicyDocument::PLUGIN,
				'lists'  => array( 'deny' => array( 42 ) ),
			)
		);
		$result = PolicyDocument::parse( $json );

		self::assertSame( 'policy.lists', $result->failure()?->code() );
	}

	/**
	 * Current site state used by the merge tests.
	 *
	 * @return PolicyDocument
	 */
	private function current(): PolicyDocument {
		return PolicyDocument::fromSite(
			array( SettingKey::ThresholdBlock->value => SettingValue::fromInt( 70 ) ),
			array(
				'allow' => array( 'client@example.com' ),
				'deny'  => array( 'spam.example' ),
			)
		);
	}

	/**
	 * Incoming file used by the merge tests.
	 *
	 * @return PolicyDocument
	 */
	private function incoming(): PolicyDocument {
		$parsed = PolicyDocument::parse(
			(string) \json_encode(
				array(
					'schema'   => PolicyDocument::SCHEMA,
					'plugin'   => PolicyDocument::PLUGIN,
					'settings' => array( 'threshold_block' => 55 ),
					'lists'    => array(
						'allow' => array( 'new.example' ),
						'deny'  => array( 'worse.example' ),
					),
				)
			)
		);

		self::assertTrue( $parsed->isOk() );

		return $parsed->unwrap();
	}

	/**
	 * A document with the given settings and no lists.
	 *
	 * @param array<string,mixed> $settings Settings payload.
	 * @return string
	 */
	private function json( array $settings ): string {
		return (string) \json_encode(
			array(
				'schema'   => PolicyDocument::SCHEMA,
				'plugin'   => PolicyDocument::PLUGIN,
				'settings' => $settings,
			)
		);
	}
}
