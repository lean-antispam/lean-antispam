<?php
/**
 * ADR-090 — the acceptance condition: the compiled format answers exactly like the JSON it came from.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Shared\PackedDatasetProvider;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * If one subject changed its answer, the format is wrong and not the corpus — so this test compares the
 * two providers on the real shipped files, not on a fixture.
 */
final class PackedDatasetParityTest extends WordPressTestCase {

	/**
	 * Dataset under test.
	 *
	 * @return DatasetId
	 */
	private function id(): DatasetId {
		return DatasetId::fromString( 'disposable-domains' );
	}

	/**
	 * The JSON provider, which is the source of truth.
	 *
	 * @return JsonDatasetProvider
	 */
	private function json(): JsonDatasetProvider {
		return new JsonDatasetProvider(
			array( 'disposable-domains' => ANTISPAM_ROOT . '/datasets/disposable-domains.json' ),
			ANTISPAM_ROOT . '/datasets/manifest.json'
		);
	}

	/**
	 * The compiled provider over the real artifacts.
	 *
	 * @return PackedDatasetProvider
	 */
	private function packed(): PackedDatasetProvider {
		return new PackedDatasetProvider(
			array(
				'disposable-domains' => array(
					'bloom' => ANTISPAM_ROOT . '/datasets/disposable-domains.bloom',
					'idx'   => ANTISPAM_ROOT . '/datasets/disposable-domains.idx',
				),
			),
			$this->json(),
			ANTISPAM_ROOT . '/datasets/manifest.json'
		);
	}

	/**
	 * Every shipped entry is found by both providers — the 57 702 answers that must not change.
	 *
	 * @return void
	 */
	public function test_every_entry_answers_the_same(): void {
		$packed  = $this->packed();
		$checked = 0;
		$missing = array();

		foreach ( $this->json()->entries( $this->id() ) as $entry ) {
			++$checked;

			if ( ! $packed->has( $this->id(), Subject::fromDomain( $entry ) ) ) {
				$missing[] = $entry;
			}
		}

		self::assertGreaterThan( 50000, $checked, 'the real list is shipped, not a fixture' );
		self::assertSame( array(), $missing, 'a compiled list may never lose an entry' );
	}

	/**
	 * Domains that are not in the list are not found by either provider.
	 *
	 * @return void
	 */
	public function test_clean_domains_answer_the_same(): void {
		$packed = $this->packed();

		$samples = array(
			'example.com',
			'wordpress.org',
			'gmail.com',
			'my-own-shop.example',
			'reader.example.org',
			'spam.example',
			'test.invalid',
		);

		foreach ( $samples as $domain ) {
			$subject = Subject::fromDomain( $domain );

			self::assertSame(
				$this->json()->has( $this->id(), $subject ),
				$packed->has( $this->id(), $subject ),
				$domain
			);
		}
	}

	/**
	 * The compiled path is what the plugin actually uses, with no degradation on a clean checkout.
	 *
	 * @return void
	 */
	public function test_the_shipped_artifacts_are_trusted(): void {
		$packed = $this->packed();

		self::assertTrue( $packed->has( $this->id(), Subject::fromDomain( 'mailinator.com' ) ) );
		self::assertFalse( $packed->isDegraded() );
	}
}
