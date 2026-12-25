<?php
/**
 * Shared expectations for `CustomListInterface` (docs/TESTING.md T5, ADR-078).
 *
 * A pattern must mean the same thing on every platform: this is where that is written down.
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Tests\Support\SubmissionBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Subclasses provide a store with the entries described in each test.
 */
abstract class CustomListContract extends TestCase {

	/**
	 * A list with the given entries.
	 *
	 * @param list<array{list:string,kind:string,pattern:string}> $entries Rows.
	 * @return CustomListInterface
	 */
	abstract protected function lists( array $entries ): CustomListInterface;

	/**
	 * A pattern without wildcards matches the same value.
	 *
	 * @return void
	 */
	public function test_an_exact_pattern_matches_its_value(): void {
		$lists = $this->lists(
			array(
				array(
					'list'    => 'deny',
					'kind'    => 'email',
					'pattern' => 'bot@spam.example',
				),
			)
		);

		self::assertSame( array( 'bot@spam.example' ), $lists->denies( SubmissionBuilder::comment()->withEmail( 'bot@spam.example' )->build() ) );
		self::assertSame( array(), $lists->denies( SubmissionBuilder::comment()->withEmail( 'bot@spam.example.evil' )->build() ) );
	}

	/**
	 * A domain pattern is compared with the domain part of the address.
	 *
	 * @return void
	 */
	public function test_a_domain_pattern_matches_the_domain_part(): void {
		$lists = $this->lists(
			array(
				array(
					'list'    => 'deny',
					'kind'    => 'domain',
					'pattern' => '*.spam.example',
				),
			)
		);

		self::assertSame( array( '*.spam.example' ), $lists->denies( SubmissionBuilder::comment()->withEmail( 'anyone@mail.spam.example' )->build() ) );
		self::assertSame( array(), $lists->denies( SubmissionBuilder::comment()->withEmail( 'anyone@spam.example' )->build() ) );
	}

	/**
	 * The allow list is separate from the deny list, and case does not matter.
	 *
	 * @return void
	 */
	public function test_the_allow_list_is_independent_and_case_insensitive(): void {
		$lists = $this->lists(
			array(
				array(
					'list'    => 'allow',
					'kind'    => 'domain',
					'pattern' => 'VIP.Example',
				),
			)
		);

		self::assertTrue( $lists->allows( SubmissionBuilder::comment()->withEmail( 'boss@vip.example' )->build() ) );
		self::assertSame( array(), $lists->denies( SubmissionBuilder::comment()->withEmail( 'boss@vip.example' )->build() ) );
	}

	/**
	 * An empty list matches nothing at all.
	 *
	 * @return void
	 */
	public function test_empty_lists_match_nothing(): void {
		$lists = $this->lists( array() );

		self::assertFalse( $lists->allows( SubmissionBuilder::comment()->withEmail( 'anyone@example.com' )->build() ) );
		self::assertSame( array(), $lists->denies( SubmissionBuilder::comment()->withEmail( 'anyone@example.com' )->build() ) );
	}
}
