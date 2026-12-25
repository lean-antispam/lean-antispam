<?php
/**
 * Token-based scanner used by the architecture suite (docs/TESTING.md T1).
 *
 * Uses PHP's own tokenizer instead of regexes so that strings, comments and heredocs can
 * never produce false positives. Pure functions, no I/O beyond reading files.
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch\Support;

/**
 * Minimal source introspection helper for the architecture rules.
 */
final class SourceScanner {

	/**
	 * Repository root (tests/Arch/Support → project root).
	 *
	 * @return string
	 */
	public static function projectRoot(): string {
		return \dirname( __DIR__, 3 );
	}

	/**
	 * All PHP files below a workspace-relative directory, sorted for stable output.
	 *
	 * @param string $relativeDir Directory relative to the project root, e.g. "src/Core".
	 * @return list<string> Absolute file paths.
	 */
	public static function phpFiles( string $relativeDir ): array {
		$root = self::projectRoot() . '/' . \trim( $relativeDir, '/' );

		if ( ! \is_dir( $root ) ) {
			return array();
		}

		$files    = array();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			if ( ! $file instanceof \SplFileInfo || ! $file->isFile() ) {
				continue;
			}

			if ( 'php' !== \strtolower( $file->getExtension() ) ) {
				continue;
			}

			$files[] = $file->getPathname();
		}

		\sort( $files );

		return $files;
	}

	/**
	 * File contents, or an empty string when unreadable.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function read( string $path ): string {
		$contents = \file_get_contents( $path );

		return false === $contents ? '' : $contents;
	}

	/**
	 * Path relative to the project root, for readable assertion messages.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function relativePath( string $path ): string {
		return \str_replace( self::projectRoot() . '/', '', $path );
	}

	/**
	 * Tokens without whitespace and comments; line numbers are preserved for messages.
	 *
	 * @param string $code PHP source.
	 * @return list<array{id:int,text:string,line:int}>
	 */
	public static function significantTokens( string $code ): array {
		$tokens = array();

		foreach ( \token_get_all( $code ) as $token ) {
			if ( \is_array( $token ) ) {
				if ( \T_COMMENT === $token[0] || \T_DOC_COMMENT === $token[0] || \T_WHITESPACE === $token[0] ) {
					continue;
				}

				$tokens[] = array(
					'id'   => $token[0],
					'text' => $token[1],
					'line' => $token[2],
				);

				continue;
			}

			$tokens[] = array(
				'id'   => 0,
				'text' => $token,
				'line' => 0,
			);
		}

		return $tokens;
	}

	/**
	 * Concatenated code with comments removed (strings are preserved verbatim).
	 *
	 * @param string $code PHP source.
	 * @return string
	 */
	public static function codeWithoutComments( string $code ): string {
		$buffer = '';

		foreach ( \token_get_all( $code ) as $token ) {
			if ( \is_array( $token ) ) {
				if ( \T_COMMENT === $token[0] || \T_DOC_COMMENT === $token[0] ) {
					continue;
				}

				$buffer .= $token[1];
				continue;
			}

			$buffer .= $token;
		}

		return $buffer;
	}

	/**
	 * Imported names (top-level `use` statements only; closure `use (...)` is ignored).
	 *
	 * @param string $code PHP source.
	 * @return list<string>
	 */
	public static function useStatements( string $code ): array {
		$tokens = self::significantTokens( $code );
		$count  = \count( $tokens );
		$uses   = array();

		for ( $index = 0; $index < $count; $index++ ) {
			if ( \T_USE !== $tokens[ $index ]['id'] ) {
				continue;
			}

			$next = $tokens[ $index + 1 ] ?? null;

			if ( null !== $next && '(' === $next['text'] ) {
				continue; // Closure `use ($var)`.
			}

			$name = '';

			for ( $cursor = $index + 1; $cursor < $count; $cursor++ ) {
				$token = $tokens[ $cursor ];

				if ( ';' === $token['text'] || '{' === $token['text'] ) {
					break;
				}

				if ( \T_STRING === $token['id'] || \T_NAME_QUALIFIED === $token['id'] || \T_NAME_FULLY_QUALIFIED === $token['id'] || \T_NS_SEPARATOR === $token['id'] ) {
					$name .= $token['text'];
					continue;
				}

				if ( \T_AS === $token['id'] ) {
					break;
				}
			}

			$name = \rtrim( \ltrim( $name, '\\' ), '\\' );

			if ( '' !== $name ) {
				$uses[] = $name;
			}
		}

		return $uses;
	}

	/**
	 * Class-like declarations with their modifiers and preceding docblock.
	 *
	 * @param string $code PHP source.
	 * @return list<array{name:string,kind:string,isFinal:bool,isAbstract:bool,doc:string,line:int}>
	 */
	public static function classDeclarations( string $code ): array {
		$tokens       = \token_get_all( $code );
		$count        = \count( $tokens );
		$declarations = array();
		$doc          = '';
		$isFinal      = false;
		$isAbstract   = false;

		for ( $index = 0; $index < $count; $index++ ) {
			$token = $tokens[ $index ];

			if ( ! \is_array( $token ) ) {
				$doc        = '';
				$isFinal    = false;
				$isAbstract = false;
				continue;
			}

			if ( \T_DOC_COMMENT === $token[0] ) {
				$doc        = $token[1];
				$isFinal    = false;
				$isAbstract = false;
				continue;
			}

			if ( \T_WHITESPACE === $token[0] || \T_COMMENT === $token[0] ) {
				continue;
			}

			if ( \T_FINAL === $token[0] ) {
				$isFinal = true;
				continue;
			}

			if ( \T_ABSTRACT === $token[0] ) {
				$isAbstract = true;
				continue;
			}

			$kinds = array(
				\T_CLASS     => 'class',
				\T_INTERFACE => 'interface',
				\T_TRAIT     => 'trait',
				\T_ENUM      => 'enum',
			);

			if ( ! isset( $kinds[ $token[0] ] ) ) {
				$doc        = '';
				$isFinal    = false;
				$isAbstract = false;
				continue;
			}

			$previous = $tokens[ $index - 1 ] ?? null;

			if ( \is_array( $previous ) && \T_DOUBLE_COLON === $previous[0] ) {
				continue; // Foo::class.
			}

			$name = '';

			for ( $cursor = $index + 1; $cursor < $count; $cursor++ ) {
				$next = $tokens[ $cursor ];

				if ( \is_array( $next ) && \T_STRING === $next[0] ) {
					$name = $next[1];
					break;
				}

				if ( ! \is_array( $next ) && '{' === $next ) {
					break;
				}
			}

			if ( 'class' === $kinds[ $token[0] ] && '' === $name ) {
				continue; // Anonymous class.
			}

			$declarations[] = array(
				'name'       => $name,
				'kind'       => $kinds[ $token[0] ],
				'isFinal'    => $isFinal,
				'isAbstract' => $isAbstract,
				'doc'        => $doc,
				'line'       => $token[2],
			);

			$doc        = '';
			$isFinal    = false;
			$isAbstract = false;
		}

		return $declarations;
	}

	/**
	 * Normalised method declarations of a file (used for interfaces and snapshots).
	 *
	 * @param string $code PHP source.
	 * @return list<string>
	 */
	public static function methodSignatures( string $code ): array {
		$tokens     = self::significantTokens( $code );
		$count      = \count( $tokens );
		$signatures = array();

		for ( $index = 0; $index < $count; $index++ ) {
			if ( \T_FUNCTION !== $tokens[ $index ]['id'] ) {
				continue;
			}

			$signature = '';

			for ( $cursor = $index + 1; $cursor < $count; $cursor++ ) {
				$text = $tokens[ $cursor ]['text'];

				if ( ';' === $text || '{' === $text ) {
					break;
				}

				$signature .= $text;
			}

			$signature = \preg_replace( '/\s+/', ' ', \trim( $signature ) );

			if ( \is_string( $signature ) && '' !== $signature ) {
				$signatures[] = $signature;
			}
		}

		return $signatures;
	}

	/**
	 * Short class name declared in a file, or an empty string.
	 *
	 * @param string $code PHP source.
	 * @return string
	 */
	public static function primaryClassName( string $code ): string {
		foreach ( self::classDeclarations( $code ) as $declaration ) {
			if ( 'class' === $declaration['kind'] || 'interface' === $declaration['kind'] ) {
				return $declaration['name'];
			}
		}

		return '';
	}
}
