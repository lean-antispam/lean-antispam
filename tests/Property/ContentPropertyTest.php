<?php
/**
 * Property-based tests for Content bounding (docs/TESTING.md T3, T9.15).
 *
 * @package AntiSpam\Tests\Property
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Property;

use AntiSpam\Core\Domain\Content;
use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Truncation must always yield valid UTF-8 and never exceed the byte budget.
 */
final class ContentPropertyTest extends TestCase {

	use TestTrait;

	/**
	 * Truncated content stays valid UTF-8 and within budget.
	 *
	 * @return void
	 */
	public function test_truncation_keeps_valid_utf8(): void {
		$this->forAll(
			Generators::string(),
			Generators::choose( 1, 512 )
		)->then(
			function ( string $raw, int $budget ): void {
				$content = Content::fromString( $raw, $budget );

				self::assertTrue( $content->length() <= $budget );
				self::assertSame( 1, \preg_match( '//u', $content->text() ) );
			}
		);
	}

	/**
	 * Content shorter than the budget is preserved byte for byte.
	 *
	 * @return void
	 */
	public function test_short_content_is_untouched(): void {
		$this->forAll( Generators::string() )->then(
			function ( string $raw ): void {
				$content = Content::fromString( $raw, \strlen( $raw ) + 1 );

				self::assertSame( $raw, $content->text() );
			}
		);
	}

	/**
	 * Link counting never exceeds the number of "http" occurrences.
	 *
	 * @return void
	 */
	public function test_link_count_is_bounded(): void {
		$this->forAll( Generators::string() )->then(
			function ( string $raw ): void {
				$content = Content::fromString( $raw, 4096 );
				$http    = \substr_count( \strtolower( $content->text() ), 'http' );

				self::assertTrue( $content->linkCount() <= $http );
			}
		);
	}
}
