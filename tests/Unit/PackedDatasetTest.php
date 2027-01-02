<?php
/**
 * ADR-090 — the compiled dataset format: exact answers, loud failures, deterministic bytes.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Shared\PackedDataset;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The format's whole promise is "no false negatives and no silent wrong answers", so every test here is
 * about a decision the product must never get wrong.
 */
final class PackedDatasetTest extends TestCase {

	/**
	 * Builds a filter from the given entries.
	 *
	 * @param list<string> $values Entries.
	 * @return PackedDataset
	 */
	private function packed( array $values ): PackedDataset {
		$artifacts = PackedDataset::compile( $values );

		return PackedDataset::open( $artifacts['bloom'], $artifacts['idx'] );
	}

	/**
	 * Every entry is found: a false negative here means a spam domain sails through.
	 *
	 * @return void
	 */
	public function test_every_entry_is_found(): void {
		$values = array();

		for ( $i = 0; $i < 500; $i++ ) {
			$values[] = 'domain-' . $i . '.example';
		}

		$packed = $this->packed( $values );

		self::assertSame( 500, $packed->count() );

		foreach ( $values as $value ) {
			self::assertTrue( $packed->contains( $value ), $value );
			self::assertTrue( $packed->mightContain( $value ), $value );
		}
	}

	/**
	 * An entry that is not in the set is never reported as present, even when the Bloom filter guesses
	 * "maybe" — the index is what makes the answer exact.
	 *
	 * @return void
	 */
	public function test_absent_entries_are_never_present(): void {
		$packed = $this->packed( array( 'spam.example', 'junk.example' ) );

		for ( $i = 0; $i < 2000; $i++ ) {
			self::assertFalse( $packed->contains( 'clean-' . $i . '.example' ) );
		}
	}

	/**
	 * The Bloom half really can say "maybe" about something that is not there — and the index corrects it.
	 *
	 * The artifacts are built from different sets on purpose: that is the only way to reach the branch
	 * a 1 % false-positive rate creates in production.
	 *
	 * @return void
	 */
	public function test_a_bloom_maybe_is_corrected_by_the_index(): void {
		$bloom = PackedDataset::compile( array( 'alpha.example', 'beta.example' ) )['bloom'];
		$index = PackedDataset::compile( array( 'alpha.example' ) )['idx'];

		$packed = PackedDataset::open( $bloom, $index );

		self::assertTrue( $packed->mightContain( 'beta.example' ), 'the Bloom filter was built with beta' );
		self::assertFalse( $packed->contains( 'beta.example' ), 'but the index was not, so the answer is no' );
	}

	/**
	 * Same input, same bytes: `release:check` proves the shipped artifact came from the shipped JSON.
	 *
	 * @return void
	 */
	public function test_compilation_is_deterministic(): void {
		$values = array( 'b.example', 'a.example', 'c.example' );

		$first  = PackedDataset::compile( $values );
		$second = PackedDataset::compile( array_reverse( $values ) );

		self::assertSame( $first['bloom'], $second['bloom'] );
		self::assertSame( $first['idx'], $second['idx'] );
	}

	/**
	 * An empty dataset is valid: no entries, no matches, no errors.
	 *
	 * @return void
	 */
	public function test_an_empty_dataset_is_valid(): void {
		$packed = $this->packed( array() );

		self::assertSame( 0, $packed->count() );
		self::assertFalse( $packed->contains( 'anything.example' ) );
	}

	/**
	 * A truncated or foreign artifact is an exception, not a quiet "not in the list": that answer is an
	 * allow, and an allow must never come from a broken file.
	 *
	 * @return void
	 */
	public function test_broken_artifacts_are_loud(): void {
		$artifacts = PackedDataset::compile( array( 'a.example' ) );

		$cases = array(
			'bloom too short'   => array( \substr( $artifacts['bloom'], 0, 8 ), $artifacts['idx'] ),
			'index too short'   => array( $artifacts['bloom'], \substr( $artifacts['idx'], 0, 20 ) ),
			'bloom head cut'    => array( \substr( $artifacts['bloom'], 0, -1 ), $artifacts['idx'] ),
			'index head cut'    => array( $artifacts['bloom'], \substr( $artifacts['idx'], 0, -8 ) ),
			'foreign bloom'     => array( 'XXXXXXXX' . \substr( $artifacts['bloom'], 8 ), $artifacts['idx'] ),
			'foreign index'     => array( $artifacts['bloom'], 'XXXXXXXX' . \substr( $artifacts['idx'], 8 ) ),
			'nothing at all'    => array( '', '' ),
			'swapped artifacts' => array( $artifacts['idx'], $artifacts['bloom'] ),
		);

		foreach ( $cases as $label => list( $bloom, $index ) ) {
			try {
				PackedDataset::open( $bloom, $index );
				self::fail( $label . ' must not open' );
			} catch ( InvalidArgumentException $error ) {
				self::assertNotSame( '', $error->getMessage(), $label );
			}
		}
	}

	/**
	 * Sizes follow the standard formulas, and the hash count stays inside the hard bound.
	 *
	 * @return void
	 */
	public function test_sizes_are_plausible(): void {
		$sizes = PackedDataset::sizes( 57702 );

		self::assertGreaterThan( 500000, $sizes['bits'] );
		self::assertLessThan( 600000, $sizes['bits'] );
		self::assertSame( 7, $sizes['hashes'], '1 % at 57 702 entries is 7 hash functions' );

		self::assertGreaterThanOrEqual( 1, PackedDataset::sizes( 1 )['hashes'], 'at least one hash function' );
		self::assertLessThanOrEqual( PackedDataset::MAX_HASHES, PackedDataset::sizes( 10 ** 6, 1.0E-9 )['hashes'] );
	}
}
