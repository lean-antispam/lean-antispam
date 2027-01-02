<?php
/**
 * Applying a policy: write, read back, and undo everything if the site disagrees (ADR-099, P7.2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\PolicyDocument;
use AntiSpam\Platform\WordPress\Cli\WpPolicyImporter;
use AntiSpam\Tests\Support\DroppingSettingsRepository;
use AntiSpam\Tests\Support\InMemoryPolicyLists;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * The contract under test is the failure path, because that is what protects a client's site: a store
 * that lies about a write must leave *nothing* changed, not "most of it applied".
 */
final class PolicyImporterTest extends TestCase {

	/**
	 * Settings and lists land where the document says.
	 *
	 * @return void
	 */
	public function test_applies_settings_and_lists(): void {
		$settings = new InMemorySettingsRepository();
		$lists    = new InMemoryPolicyLists( array( 'allow' => array( 'old@example.com' ) ) );

		$result = ( new WpPolicyImporter( $settings, $lists ) )->apply( $this->document() );

		self::assertTrue( $result->isOk() );
		self::assertSame( 55, $settings->get( SettingKey::ThresholdBlock )->asInt() );
		self::assertSame( 'fail_closed', $settings->get( SettingKey::FailMode )->asString() );
		self::assertSame( array( 'new.example' ), $lists->read()['allow'] );
		self::assertSame( 1, $lists->writes );
	}

	/**
	 * A write that silently does not take rolls everything back — settings *and* lists.
	 *
	 * @return void
	 */
	public function test_a_dropped_write_rolls_everything_back(): void {
		$inner    = new InMemorySettingsRepository();
		$settings = new DroppingSettingsRepository( $inner, SettingKey::ThresholdReview->value );
		$lists    = new InMemoryPolicyLists( array( 'allow' => array( 'old@example.com' ) ) );

		$result = ( new WpPolicyImporter( $settings, $lists ) )->apply( $this->document() );

		self::assertTrue( $result->isErr() );

		$failure = $result->failure();
		self::assertNotNull( $failure );
		self::assertSame( 'policy.verify', $failure->code() );
		self::assertStringContainsString( 'threshold_review', $failure->detail() );

		// Nothing applied: the keys that *did* take were put back, and the lists never kept the new value.
		self::assertSame( 70, $inner->get( SettingKey::ThresholdBlock )->asInt() );
		self::assertSame( 'fail_open', $inner->get( SettingKey::FailMode )->asString() );
		self::assertSame( array( 'old@example.com' ), $lists->read()['allow'] );
	}

	/**
	 * A document with no lists leaves the add-on's lists alone.
	 *
	 * @return void
	 */
	public function test_a_document_without_lists_touches_no_lists(): void {
		$lists = new InMemoryPolicyLists( array( 'deny' => array( 'spam.example' ) ) );

		$document = PolicyDocument::parse(
			(string) \json_encode(
				array(
					'schema'   => PolicyDocument::SCHEMA,
					'plugin'   => PolicyDocument::PLUGIN,
					'settings' => array( 'threshold_block' => 60 ),
				)
			)
		)->unwrap();

		self::assertInstanceOf( PolicyDocument::class, $document );

		$result = ( new WpPolicyImporter( new InMemorySettingsRepository(), $lists ) )->apply( $document );

		self::assertTrue( $result->isOk() );
		self::assertSame( 0, $lists->writes );
		self::assertSame( array( 'spam.example' ), $lists->read()['deny'] );
	}

	/**
	 * An add-on that stores lists in another order must not look like a failed import.
	 *
	 * @return void
	 */
	public function test_list_order_does_not_trigger_a_rollback(): void {
		$lists = new InMemoryPolicyLists(
			array(
				'allow' => array(
					'a@example.com',
					'b@example.com',
				),
			),
			true
		);

		$result = ( new WpPolicyImporter( new InMemorySettingsRepository(), $lists ) )->apply( $this->document( true ) );

		self::assertTrue( $result->isOk() );
	}

	/**
	 * The document used by most tests.
	 *
	 * @param bool $withLists Whether to include the lists section.
	 * @return PolicyDocument
	 */
	private function document( bool $withLists = true ): PolicyDocument {
		$payload = array(
			'schema'   => PolicyDocument::SCHEMA,
			'plugin'   => PolicyDocument::PLUGIN,
			'settings' => array(
				'threshold_block'  => 55,
				'threshold_review' => 45,
				'fail_mode'        => 'fail_closed',
			),
		);

		if ( $withLists ) {
			$payload['lists'] = array( 'allow' => array( 'new.example' ) );
		}

		$parsed = PolicyDocument::parse( (string) \json_encode( $payload ) );

		self::assertTrue( $parsed->isOk() );

		$document = $parsed->unwrap();
		self::assertInstanceOf( PolicyDocument::class, $document );

		return $document;
	}
}
