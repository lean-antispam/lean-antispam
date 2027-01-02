<?php
/**
 * Function calls in a source file, with PHP 8 name tokens handled (architecture suite helper).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch\Support;

/**
 * Why this exists: PHP 8 lexes `\wp_remote_get(...)` as a single `T_NAME_FULLY_QUALIFIED` token, so a
 * gate that looks only for `T_STRING` sees nothing and passes — a false green. Both the outbound-HTTP
 * and the no-front-end-assets gates need the same answer, so they get it from one place.
 */
final class FunctionCalls {

	/**
	 * Calls made in one file, in source order.
	 *
	 * A name counts only when the next significant token opens an argument list, so a function used
	 * as a value (`array_map( 'wp_remote_get', … )`) or mentioned in a docblock is not a call.
	 *
	 * @param string $path Absolute path.
	 * @return list<array{name:string,line:int}>
	 */
	public static function in( string $path ): array {
		$tokens = SourceScanner::significantTokens( SourceScanner::read( $path ) );
		$calls  = array();

		foreach ( $tokens as $index => $token ) {
			$name = self::nameOf( $token );

			if ( null === $name ) {
				continue;
			}

			$next = $tokens[ $index + 1 ] ?? null;

			if ( null === $next || '(' !== $next['text'] ) {
				continue;
			}

			$calls[] = array(
				'name' => $name,
				'line' => $token['line'],
			);
		}

		return $calls;
	}

	/**
	 * Lowercased names of the calls in one file.
	 *
	 * @param string $path Absolute path.
	 * @return list<string>
	 */
	public static function namesIn( string $path ): array {
		return \array_map(
			static fn ( array $call ): string => $call['name'],
			self::in( $path )
		);
	}

	/**
	 * Lowercased name of a token, or null when the token is not a name.
	 *
	 * @param array{id:int,text:string,line:int} $token Scanner token.
	 * @return string|null
	 */
	private static function nameOf( array $token ): ?string {
		if ( \T_STRING === $token['id'] ) {
			return \strtolower( $token['text'] );
		}

		if ( \defined( 'T_NAME_FULLY_QUALIFIED' ) && \T_NAME_FULLY_QUALIFIED === $token['id'] ) {
			return \strtolower( \ltrim( $token['text'], '\\' ) );
		}

		if ( \defined( 'T_NAME_QUALIFIED' ) && \T_NAME_QUALIFIED === $token['id'] ) {
			return \strtolower( $token['text'] );
		}

		return null;
	}
}
