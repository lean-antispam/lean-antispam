<?php
/**
 * The optional `early` section of a policy document (P7.5 C2, ADR-109).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\PolicyDocument;
use PHPUnit\Framework\TestCase;

/**
 * One document, two halves: settings and lists as they always were, plus an optional owner policy that
 * is validated by the same rules the screen uses.
 */
final class PolicyDocumentEarlyTest extends TestCase {

	/**
	 * A document without the section reads exactly as before — schema stays 1.
	 *
	 * @return void
	 */
	public function test_the_section_is_optional(): void {
		$document = $this->document();

		self::assertFalse( $document->hasEarly() );
		self::assertArrayNotHasKey( PolicyDocument::EARLY, $document->toArray() );

		$parsed = PolicyDocument::parse( $document->toJson() );

		self::assertTrue( $parsed->isOk() );
		self::assertFalse( $parsed->unwrap()->hasEarly() );
	}

	/**
	 * The section survives export and import unchanged.
	 *
	 * @return void
	 */
	public function test_the_section_round_trips(): void {
		$early    = $this->early();
		$document = $this->document( $early );

		self::assertTrue( $document->hasEarly() );

		$parsed = PolicyDocument::parse( $document->toJson() );

		self::assertTrue( $parsed->isOk(), (string) $parsed->failure()?->code() );
		self::assertSame( $early, $parsed->unwrap()->early() );
	}

	/**
	 * The section is validated by `EarlyPolicy`, not by a second set of rules written here.
	 *
	 * @return void
	 */
	public function test_an_invalid_section_is_refused(): void {
		$raw                          = $this->document()->toArray();
		$raw[ PolicyDocument::EARLY ] = array( 'ips' => array( 'not-an-address' ) );

		$parsed = PolicyDocument::parse( (string) \json_encode( $raw ) );

		self::assertTrue( $parsed->isErr() );
		self::assertSame( 'policy.early', $parsed->failure()?->code() );
	}

	/**
	 * `diff` names what changed instead of saying "the section changed".
	 *
	 * @return void
	 */
	public function test_the_diff_names_routes_and_lists(): void {
		$current = $this->document( $this->early() );
		$target  = $this->document(
			array(
				'enabled'  => true,
				'hardMode' => true,
				'routes'   => array(
					array(
						'path'   => '/checkout',
						'limit'  => 10,
						'window' => 60,
					),
				),
				'ips'      => array( '203.0.113.0/24', '198.51.100.0/24' ),
				'bots'     => array( 'deny' => array( 'bytespider' ) ),
			)
		);

		$keys = \array_column( $current->diff( $target ), 'key' );

		self::assertContains( 'early.hardMode', $keys );
		self::assertContains( 'early.ips', $keys );
		self::assertContains( 'early.routes[/checkout]', $keys );
	}

	/**
	 * Merging unions lists and takes the incoming rule for the same path.
	 *
	 * @return void
	 */
	public function test_merge_unions_lists_and_overrides_routes_by_path(): void {
		$current  = $this->document( $this->early() );
		$incoming = $this->document(
			array(
				'enabled' => true,
				'routes'  => array(
					array(
						'path'   => '/checkout',
						'limit'  => 10,
						'window' => 60,
					),
				),
				'ips'     => array( '198.51.100.0/24' ),
				'bots'    => array( 'deny' => array( 'bytespider' ) ),
			)
		);

		$merged = $current->merge( $incoming, PolicyDocument::MODE_MERGE )->early();

		self::assertSame( 10, $merged['routes'][0]['limit'], 'the incoming rule wins for the same path' );
		self::assertContains( '203.0.113.0/24', $merged['ips'] );
		self::assertContains( '198.51.100.0/24', $merged['ips'] );
	}

	/**
	 * `replace` swaps the section whole, and `merge-lists` leaves it alone.
	 *
	 * @return void
	 */
	public function test_replace_and_merge_lists_behave_as_documented(): void {
		$current  = $this->document( $this->early() );
		$incoming = $this->document( array( 'enabled' => false ) );

		self::assertSame( array( 'enabled' => false ), $current->merge( $incoming, PolicyDocument::MODE_REPLACE )->early() );
		self::assertSame( $this->early(), $current->merge( $incoming, PolicyDocument::MODE_MERGE_LISTS )->early() );
	}

	/**
	 * A document with the section can be built from a site's stored setting.
	 *
	 * @return void
	 */
	public function test_a_site_policy_travels_into_the_document(): void {
		$values = array( SettingKey::ThresholdBlock->value => SettingValue::fromInt( 70 ) );

		$document = PolicyDocument::fromSite( $values, array(), 'now', $this->early() );

		self::assertTrue( $document->hasEarly() );
		self::assertSame( 'now', $document->toArray()['generated_at'] );
	}

	/**
	 * A representative owner policy.
	 *
	 * @return array<string,mixed>
	 */
	private function early(): array {
		return array(
			'enabled'  => true,
			'hardMode' => false,
			'routes'   => array(
				array(
					'path'   => '/checkout',
					'limit'  => 5,
					'window' => 60,
				),
			),
			'ips'      => array( '203.0.113.0/24' ),
			'allowIps' => array( '192.0.2.7' ),
			'bots'     => array( 'deny' => array( 'bytespider' ) ),
		);
	}

	/**
	 * Builds a document carrying the section.
	 *
	 * @param array<string,mixed> $early Section.
	 * @return PolicyDocument
	 */
	private function document( array $early = array() ): PolicyDocument {
		return PolicyDocument::fromSite(
			array( SettingKey::ThresholdBlock->value => SettingValue::fromInt( 70 ) ),
			array(),
			'2026-12-11T12:00:00+00:00',
			$early
		);
	}
}
