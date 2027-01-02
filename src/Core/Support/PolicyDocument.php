<?php
/**
 * A site's policy as a portable document: schema 1, whitelist only, no secrets (ADR-099, P7.2).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use InvalidArgumentException;

/**
 * Why this is a Core object and not a CLI detail: "take this site's rules to that site" is a policy
 * question, not a WordPress one, and the portable half must be identical for the CLI, a future export
 * button and the Node host.
 *
 * Two decisions worth stating out loud:
 *
 * 1. **Deny by default.** Only the keys in `SETTINGS` may appear in a document. `reputation_api_key`
 *    is never exported (it is a secret), and an unknown key in an incoming file is an error rather
 *    than a silent skip — a policy file that half-applies is worse than one that refuses.
 * 2. **Three explicit merge modes**, never "smart" merging: `replace`, `merge` (lists union) and
 *    `merge-lists` (settings untouched). Ambiguity here is how an agency wipes a client's allow list.
 */
final class PolicyDocument {

	/**
	 * Document schema version. A file with any other number is refused, not guessed at.
	 */
	public const SCHEMA = 1;

	/**
	 * Producer tag; a file from a different plugin is refused.
	 */
	public const PLUGIN = 'lean-antispam';

	/**
	 * Replace both settings and lists.
	 */
	public const MODE_REPLACE = 'replace';

	/**
	 * Replace settings, union the lists.
	 */
	public const MODE_MERGE = 'merge';

	/**
	 * Leave settings alone, union the lists.
	 */
	public const MODE_MERGE_LISTS = 'merge-lists';

	/**
	 * Hard cap on one list, so a pasted file cannot become a denial of service.
	 */
	public const LIST_LIMIT = 1000;

	/**
	 * Longest single list entry; matches the width the stores use.
	 */
	public const ENTRY_LIMIT = 191;

	/**
	 * Optional section carrying the owner's early-layer policy (ADR-109).
	 */
	public const EARLY = 'early';

	/**
	 * Keys a document may carry, in export order. Everything else is not portable.
	 *
	 * @var list<SettingKey>
	 */
	public const SETTINGS = array(
		SettingKey::ThresholdBlock,
		SettingKey::ThresholdReview,
		SettingKey::ThresholdChallenge,
		SettingKey::FailMode,
		SettingKey::RetentionDays,
		SettingKey::LoginGuard,
		SettingKey::DryRun,
	);

	/**
	 * Builds a document.
	 *
	 * @param array<string,SettingValue>                  $settings Portable settings, keyed by setting slug.
	 * @param array{allow:list<string>,deny:list<string>} $lists Lists, already validated.
	 * @param string                                      $generatedAt ISO-8601 stamp, informational only.
	 * @param array<string,mixed>                         $early Early-layer policy, already validated.
	 */
	private function __construct(
		private readonly array $settings,
		private readonly array $lists,
		private readonly string $generatedAt,
		private readonly array $early = array()
	) {
	}

	/**
	 * Builds a document from values a site already holds.
	 *
	 * @param array<string,SettingValue> $settings Current settings, keyed by slug.
	 * @param array<string,mixed>        $lists Current lists: `allow` and `deny` arrays of strings.
	 * @param string                     $generatedAt ISO-8601 timestamp.
	 * @param array<string,mixed>        $early Early-layer policy, empty when the site has none.
	 * @return self
	 */
	public static function fromSite( array $settings, array $lists = array(), string $generatedAt = '', array $early = array() ): self {
		$portable = array();

		foreach ( self::SETTINGS as $key ) {
			$portable[ $key->value ] = $settings[ $key->value ] ?? $key->defaultValue();
		}

		return new self( $portable, self::normaliseLists( $lists ), $generatedAt, $early );
	}

	/**
	 * Reads a document from JSON.
	 *
	 * @param string $json Raw file contents.
	 * @return Result<self> Successful value is the document.
	 */
	public static function parse( string $json ): Result {
		$decoded = \json_decode( $json, true );

		if ( ! \is_array( $decoded ) ) {
			return Result::err( new Failure( 'policy.invalid_json', 'The file is not a JSON object.' ) );
		}

		$schema = $decoded['schema'] ?? null;

		if ( self::SCHEMA !== $schema ) {
			return Result::err(
				new Failure( 'policy.schema', 'Unsupported schema: ' . ( \is_scalar( $schema ) ? (string) $schema : 'missing' ) . '.' )
			);
		}

		if ( self::PLUGIN !== ( $decoded['plugin'] ?? null ) ) {
			return Result::err( new Failure( 'policy.plugin', 'This file was not produced by ' . self::PLUGIN . '.' ) );
		}

		$settings = $decoded['settings'] ?? array();

		if ( ! \is_array( $settings ) ) {
			return Result::err( new Failure( 'policy.settings', '`settings` must be an object.' ) );
		}

		$values = array();

		foreach ( $settings as $slug => $raw ) {
			$key = \is_string( $slug ) ? SettingKey::tryFrom( $slug ) : null;

			if ( null === $key || ! \in_array( $key, self::SETTINGS, true ) ) {
				// Deny by default: an unknown key means the file was written for another version or
				// another plugin, and guessing which is not this class's job.
				return Result::err( new Failure( 'policy.unknown_key', 'Unknown or non-portable setting: ' . (string) $slug . '.' ) );
			}

			$value = self::valueOf( $key, $raw );

			if ( $value instanceof Failure ) {
				return Result::err( $value );
			}

			$values[ $key->value ] = $value;
		}

		$ordered = self::withDefaults( $values );

		$inconsistent = self::orderProblem( $ordered );

		if ( null !== $inconsistent ) {
			return Result::err( new Failure( 'policy.order', $inconsistent ) );
		}

		$lists = $decoded['lists'] ?? array();

		if ( ! \is_array( $lists ) ) {
			return Result::err( new Failure( 'policy.lists', '`lists` must be an object.' ) );
		}

		$normalised = self::normaliseLists( $lists );

		if ( \count( $normalised['allow'] ) !== \count( $lists['allow'] ?? array() ) && isset( $lists['allow'] ) ) {
			return Result::err( new Failure( 'policy.lists', 'Every `lists.allow` entry must be a non-empty string of at most ' . self::ENTRY_LIMIT . ' characters.' ) );
		}

		if ( \count( $normalised['deny'] ) !== \count( $lists['deny'] ?? array() ) && isset( $lists['deny'] ) ) {
			return Result::err( new Failure( 'policy.lists', 'Every `lists.deny` entry must be a non-empty string of at most ' . self::ENTRY_LIMIT . ' characters.' ) );
		}

		$early = $decoded[ self::EARLY ] ?? array();

		if ( ! \is_array( $early ) ) {
			return Result::err( new Failure( 'policy.early', '`early` must be an object.' ) );
		}

		if ( array() !== $early ) {
			$validated = EarlyPolicy::fromArray( $early );

			if ( $validated->isErr() ) {
				return Result::err( new Failure( 'policy.early', (string) $validated->failure()?->code() ) );
			}

			$early = $validated->unwrap()->toArray();
		}

		$generated = $decoded['generated_at'] ?? '';

		return Result::ok(
			new self( $ordered, $normalised, \is_string( $generated ) ? $generated : '', $early )
		);
	}

	/**
	 * Portable settings, keyed by slug.
	 *
	 * @return array<string,SettingValue>
	 */
	public function settings(): array {
		return $this->settings;
	}

	/**
	 * Early-layer policy, or an empty array when the document carries none.
	 *
	 * @return array<string,mixed>
	 */
	public function early(): array {
		return $this->early;
	}

	/**
	 * Whether the document carries an early-layer policy.
	 *
	 * @return bool
	 */
	public function hasEarly(): bool {
		return array() !== $this->early;
	}

	/**
	 * Lists carried by the document.
	 *
	 * @return array{allow:list<string>,deny:list<string>}
	 */
	public function lists(): array {
		return $this->lists;
	}

	/**
	 * Whether the document carries any list entries at all.
	 *
	 * @return bool
	 */
	public function hasLists(): bool {
		return array() !== $this->lists['allow'] || array() !== $this->lists['deny'];
	}

	/**
	 * Settings as native JSON types (int/bool/string), so a diff in Git reads like the UI.
	 *
	 * @return array<string,int|bool|string>
	 */
	public function exportedSettings(): array {
		$out = array();

		foreach ( $this->settings as $slug => $value ) {
			$out[ $slug ] = match ( $value->kind() ) {
				'int'    => $value->asInt(),
				'bool'   => $value->asBool(),
				default  => $value->asString(),
			};
		}

		return $out;
	}

	/**
	 * The wire form of the document.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		$document = array(
			'schema'       => self::SCHEMA,
			'plugin'       => self::PLUGIN,
			'generated_at' => $this->generatedAt,
			'settings'     => $this->exportedSettings(),
			'lists'        => array(
				'allow' => $this->lists['allow'],
				'deny'  => $this->lists['deny'],
			),
		);

		// Omitted when empty: a site without the paid tuning produces exactly the file it always did.
		if ( $this->hasEarly() ) {
			$document[ self::EARLY ] = $this->early;
		}

		return $document;
	}

	/**
	 * Pretty JSON with a trailing newline, ready to be committed.
	 *
	 * @return string
	 */
	public function toJson(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Core is platform-agnostic: wp_json_encode() does not exist here (ARCHITECTURE §3).
		return (string) \json_encode( $this->toArray(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/**
	 * Combines this document (current site state) with an incoming one.
	 *
	 * @param self   $incoming Document read from a file.
	 * @param string $mode One of the MODE_* constants.
	 * @return self
	 *
	 * @throws InvalidArgumentException When the mode is unknown.
	 */
	public function merge( self $incoming, string $mode = self::MODE_REPLACE ): self {
		$modes = array( self::MODE_REPLACE, self::MODE_MERGE, self::MODE_MERGE_LISTS );

		if ( ! \in_array( $mode, $modes, true ) ) {
			// No value in the message: Plugin Check flags dynamic exception text in Core, and Core
			// cannot call WordPress escaping helpers (T1.1/T1.2).
			throw new InvalidArgumentException( 'Unknown policy merge mode.' );
		}

		$settings = self::MODE_MERGE_LISTS === $mode ? $this->settings : $incoming->settings;

		$lists = self::MODE_REPLACE === $mode
			? $incoming->lists
			: array(
				'allow' => self::union( $this->lists['allow'], $incoming->lists['allow'] ),
				'deny'  => self::union( $this->lists['deny'], $incoming->lists['deny'] ),
			);

		$early = match ( $mode ) {
			self::MODE_REPLACE        => $incoming->early,
			self::MODE_MERGE_LISTS    => $this->early,
			default                   => self::mergeEarly( $this->early, $incoming->early ),
		};

		$merged = new self( self::withDefaults( $settings ), $lists, $incoming->generatedAt, $early );

		if ( null !== self::orderProblem( $merged->settings ) ) {
			throw new InvalidArgumentException( 'Thresholds must satisfy challenge <= review <= block.' );
		}

		return $merged;
	}

	/**
	 * What applying `$target` would change, one row per difference.
	 *
	 * @param self $target Document to compare against.
	 * @return list<array{key:string,from:string,to:string}>
	 */
	public function diff( self $target ): array {
		$rows = array();

		foreach ( $target->settings as $slug => $value ) {
			$current = $this->settings[ $slug ] ?? null;

			if ( null !== $current && $current->equals( $value ) ) {
				continue;
			}

			$rows[] = array(
				'key'  => $slug,
				'from' => self::printable( $current ),
				'to'   => self::printable( $value ),
			);
		}

		foreach ( $this->earlyDiff( $target->early ) as $row ) {
			$rows[] = $row;
		}

		foreach ( array( 'allow', 'deny' ) as $kind ) {
			$current = $this->lists[ $kind ];
			$next    = $target->lists[ $kind ];

			if ( $current === $next ) {
				continue;
			}

			$rows[] = array(
				'key'  => 'lists.' . $kind,
				'from' => \count( $current ) . ' entries',
				'to'   => \count( $next ) . ' entries',
			);
		}

		return $rows;
	}

	/**
	 * Union two early-layer policies: lists as sets, routes by path (the incoming rule wins).
	 *
	 * @param array<string,mixed> $current Current policy.
	 * @param array<string,mixed> $incoming Incoming policy.
	 * @return array<string,mixed>
	 */
	private static function mergeEarly( array $current, array $incoming ): array {
		if ( array() === $current || array() === $incoming ) {
			return array() === $incoming ? $current : $incoming;
		}

		$routes = array();

		foreach ( (array) ( $current['routes'] ?? array() ) as $route ) {
			$routes[ (string) ( $route['path'] ?? '' ) ] = $route;
		}

		foreach ( (array) ( $incoming['routes'] ?? array() ) as $route ) {
			$routes[ (string) ( $route['path'] ?? '' ) ] = $route;
		}

		return array(
			'enabled'  => (bool) ( $incoming['enabled'] ?? $current['enabled'] ?? true ),
			'hardMode' => (bool) ( $incoming['hardMode'] ?? $current['hardMode'] ?? false ),
			'routes'   => \array_values( $routes ),
			'ips'      => self::union( (array) ( $current['ips'] ?? array() ), (array) ( $incoming['ips'] ?? array() ) ),
			'allowIps' => self::union( (array) ( $current['allowIps'] ?? array() ), (array) ( $incoming['allowIps'] ?? array() ) ),
			'bots'     => array(
				'deny'  => self::union( (array) ( $current['bots']['deny'] ?? array() ), (array) ( $incoming['bots']['deny'] ?? array() ) ),
				'allow' => self::union( (array) ( $current['bots']['allow'] ?? array() ), (array) ( $incoming['bots']['allow'] ?? array() ) ),
			),
		);
	}

	/**
	 * Differences inside the early-layer section, named one by one.
	 *
	 * @param array<string,mixed> $target Incoming policy.
	 * @return list<array{key:string,from:string,to:string}>
	 */
	private function earlyDiff( array $target ): array {
		if ( $target === $this->early ) {
			return array();
		}

		if ( ! $this->hasEarly() ) {
			return array(
				array(
					'key'  => self::EARLY,
					'from' => 'absent',
					'to'   => 'present',
				),
			);
		}

		$rows = array();

		foreach ( array( 'enabled', 'hardMode' ) as $flag ) {
			$from = (bool) ( $this->early[ $flag ] ?? false );
			$to   = (bool) ( $target[ $flag ] ?? false );

			if ( $from !== $to ) {
				$rows[] = array(
					'key'  => self::EARLY . '.' . $flag,
					'from' => $from ? 'true' : 'false',
					'to'   => $to ? 'true' : 'false',
				);
			}
		}

		foreach ( array( 'ips', 'allowIps' ) as $list ) {
			$from = (array) ( $this->early[ $list ] ?? array() );
			$to   = (array) ( $target[ $list ] ?? array() );

			if ( $from !== $to ) {
				$rows[] = array(
					'key'  => self::EARLY . '.' . $list,
					'from' => \count( $from ) . ' entries',
					'to'   => \count( $to ) . ' entries',
				);
			}
		}

		$routes = array();

		foreach ( (array) ( $this->early['routes'] ?? array() ) as $route ) {
			$routes[ (string) ( $route['path'] ?? '' ) ] = $route;
		}

		foreach ( (array) ( $target['routes'] ?? array() ) as $route ) {
			$path = (string) ( $route['path'] ?? '' );
			$was  = $routes[ $path ] ?? null;

			if ( $was === $route ) {
				continue;
			}

			$rows[] = array(
				'key'  => self::EARLY . '.routes[' . $path . ']',
				'from' => null === $was ? 'absent' : (string) ( $was['limit'] ?? '' ) . '/' . (string) ( $was['window'] ?? '' ),
				'to'   => (string) ( $route['limit'] ?? '' ) . '/' . (string) ( $route['window'] ?? '' ),
			);
		}

		$botsFrom = (array) ( $this->early['bots'] ?? array() );
		$botsTo   = (array) ( $target['bots'] ?? array() );

		if ( $botsFrom !== $botsTo ) {
			$rows[] = array(
				'key'  => self::EARLY . '.bots',
				'from' => (string) \count( (array) ( $botsFrom['deny'] ?? array() ) ) . ' denied',
				'to'   => (string) \count( (array) ( $botsTo['deny'] ?? array() ) ) . ' denied',
			);
		}

		return $rows;
	}

	/**
	 * Renders a value for a diff line.
	 *
	 * @param SettingValue|null $value Value or null when absent.
	 * @return string
	 */
	private static function printable( ?SettingValue $value ): string {
		if ( null === $value ) {
			return '—';
		}

		return match ( $value->kind() ) {
			'int'  => (string) $value->asInt(),
			'bool' => $value->asBool() ? 'true' : 'false',
			default => $value->asString(),
		};
	}

	/**
	 * Validates one incoming setting and converts it to a `SettingValue`.
	 *
	 * @param SettingKey $key Setting.
	 * @param mixed      $raw Raw JSON value.
	 * @return SettingValue|Failure
	 */
	private static function valueOf( SettingKey $key, mixed $raw ): SettingValue|Failure {
		$kind = $key->defaultValue()->kind();

		if ( ( 'int' === $kind && ! \is_int( $raw ) ) || ( 'bool' === $kind && ! \is_bool( $raw ) ) || ( 'string' === $kind && ! \is_string( $raw ) ) ) {
			return new Failure( 'policy.type', '`' . $key->value . '` must be of type ' . $kind . '.' );
		}

		if ( 'string' === $kind ) {
			$allowed = SettingKey::FailMode === $key ? \array_map( static fn ( FailMode $mode ): string => $mode->value, FailMode::cases() ) : array();

			if ( array() !== $allowed && ! \in_array( $raw, $allowed, true ) ) {
				return new Failure( 'policy.range', '`' . $key->value . '` must be one of: ' . \implode( ', ', $allowed ) . '.' );
			}

			return SettingValue::fromString( (string) $raw );
		}

		if ( 'bool' === $kind ) {
			return SettingValue::fromBool( (bool) $raw );
		}

		$range = self::rangeOf( $key );
		$int   = (int) $raw;

		if ( $int < $range[0] || $int > $range[1] ) {
			return new Failure(
				'policy.range',
				'`' . $key->value . '` must be between ' . $range[0] . ' and ' . $range[1] . '.'
			);
		}

		return SettingValue::fromInt( $int );
	}

	/**
	 * Accepted numeric range for one setting.
	 *
	 * @param SettingKey $key Setting.
	 * @return array{int,int}
	 */
	private static function rangeOf( SettingKey $key ): array {
		return match ( $key ) {
			SettingKey::RetentionDays => array( 1, 3650 ),
			default                  => array( 1, 100 ),
		};
	}

	/**
	 * Fills the gaps with defaults, so a partial document still describes a whole policy.
	 *
	 * @param array<string,SettingValue> $settings Values present in the document.
	 * @return array<string,SettingValue>
	 */
	private static function withDefaults( array $settings ): array {
		$out = array();

		foreach ( self::SETTINGS as $key ) {
			$out[ $key->value ] = $settings[ $key->value ] ?? $key->defaultValue();
		}

		return $out;
	}

	/**
	 * Threshold ordering is refused here rather than at scoring time.
	 *
	 * @param array<string,SettingValue> $settings Settings.
	 * @return string|null Problem, or null when consistent.
	 */
	private static function orderProblem( array $settings ): ?string {
		$block     = $settings[ SettingKey::ThresholdBlock->value ]->asInt();
		$review    = $settings[ SettingKey::ThresholdReview->value ]->asInt();
		$challenge = $settings[ SettingKey::ThresholdChallenge->value ]->asInt();

		if ( $challenge > $review || $review > $block ) {
			return 'Thresholds must satisfy challenge <= review <= block (got '
				. $challenge . ' / ' . $review . ' / ' . $block . ').';
		}

		return null;
	}

	/**
	 * Cleans list input: unique, trimmed, non-empty, within limits.
	 *
	 * @param array<string,mixed> $lists Raw lists.
	 * @return array{allow:list<string>,deny:list<string>}
	 */
	private static function normaliseLists( array $lists ): array {
		return array(
			'allow' => self::cleanEntries( $lists['allow'] ?? array() ),
			'deny'  => self::cleanEntries( $lists['deny'] ?? array() ),
		);
	}

	/**
	 * One list, cleaned.
	 *
	 * @param mixed $entries Raw entries.
	 * @return list<string>
	 */
	private static function cleanEntries( mixed $entries ): array {
		if ( ! \is_array( $entries ) ) {
			return array();
		}

		$clean = array();

		foreach ( $entries as $entry ) {
			if ( ! \is_string( $entry ) ) {
				continue;
			}

			$entry = \trim( $entry );

			if ( '' === $entry || \strlen( $entry ) > self::ENTRY_LIMIT ) {
				continue;
			}

			if ( 1 === \preg_match( '/[\x00-\x1f]/', $entry ) ) {
				continue;
			}

			if ( ! \in_array( $entry, $clean, true ) ) {
				$clean[] = $entry;
			}

			if ( \count( $clean ) >= self::LIST_LIMIT ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * Union that keeps the current order and appends what is new.
	 *
	 * @param list<string> $current Current entries.
	 * @param list<string> $incoming Incoming entries.
	 * @return list<string>
	 */
	private static function union( array $current, array $incoming ): array {
		$out = $current;

		foreach ( $incoming as $entry ) {
			if ( ! \in_array( $entry, $out, true ) ) {
				$out[] = $entry;
			}
		}

		return \array_slice( $out, 0, self::LIST_LIMIT );
	}
}
