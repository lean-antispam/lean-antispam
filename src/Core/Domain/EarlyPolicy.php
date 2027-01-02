<?php
/**
 * The owner's early-layer policy: routes, addresses and bots, as validated data (ADR-108).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Support\Result;

/**
 * Paid tuning, never paid protection: without a licence this object is `disabled()` and the free
 * defaults of ADR-106/107 apply unchanged.
 *
 * Two properties are deliberate:
 *
 * 1. **Deny by default.** Unknown fields, wrong types and out-of-range numbers are refused, not
 *    skipped — a policy file that half-applies is how an agency takes a client's checkout down.
 * 2. **Preparation over parsing.** CIDR blocks are compiled once, when the policy is built, so a
 *    request matches with a handful of `substr` comparisons (0,34 µs for three rules) instead of
 *    re-parsing blocks per check.
 *
 * Precedence, in one place, and there is no "smart" merging (`docs/EARLY-LAYER.md` §12.2): signed list
 * → owner deny → owner allow → good bots. An allow rule exempts from the owner's rules and from the
 * counters, and never from the signed list.
 */
final class EarlyPolicy {

	/**
	 * Route rules a policy may carry.
	 */
	public const MAX_ROUTES = 50;

	/**
	 * Address blocks a policy may carry, per list.
	 */
	public const MAX_ADDRESSES = 200;

	/**
	 * Bot markers a policy may carry, per list.
	 */
	public const MAX_BOTS = 60;

	/**
	 * Longest route path, in characters.
	 */
	public const MAX_PATH = 191;

	/**
	 * Plan feature this policy belongs to.
	 */
	public const FEATURE = Feature::EarlyTuning;

	/**
	 * Use the named constructors.
	 *
	 * @param bool                                          $enabled Whether the policy applies at all.
	 * @param bool                                          $hardMode Whether a spent window also refuses safe methods.
	 * @param list<array{path:string,limit:int,window:int}> $routes Route rules.
	 * @param list<array{0:string,1:int,2:int,3:int}>       $deny Compiled deny blocks.
	 * @param list<array{0:string,1:int,2:int,3:int}>       $allow Compiled allow blocks.
	 * @param list<string>                                  $botDeny Markers to refuse.
	 * @param list<string>                                  $botAllow Markers to exempt from counters.
	 */
	private function __construct(
		private readonly bool $enabled,
		private readonly bool $hardMode,
		private readonly array $routes,
		private readonly array $deny,
		private readonly array $allow,
		private readonly array $botDeny,
		private readonly array $botAllow
	) {
	}

	/**
	 * No policy: the free defaults apply.
	 *
	 * @return self
	 */
	public static function disabled(): self {
		return new self( false, false, array(), array(), array(), array(), array() );
	}

	/**
	 * The policy that applies to this site, or `disabled()`.
	 *
	 * Two gates before any parsing: the licence must sell the feature, and something must be stored.
	 * Without a licence the JSON is never read — no cost, no surprises, and the free protection is
	 * exactly the same (ADR-062).
	 *
	 * @param SettingsRepositoryInterface $settings Settings store.
	 * @param PlanMatrix                  $matrix Plan rows.
	 * @param Entitlement                 $entitlement What the site bought.
	 * @return self
	 */
	public static function forSite(
		SettingsRepositoryInterface $settings,
		PlanMatrix $matrix,
		Entitlement $entitlement
	): self {
		if ( ! $matrix->allows( $entitlement, self::FEATURE ) ) {
			return self::disabled();
		}

		$raw = $settings->get( SettingKey::EarlyPolicy )->asString();

		if ( '' === \trim( $raw ) ) {
			return self::disabled();
		}

		$parsed = self::parse( $raw );

		// A policy that does not parse is not applied — the previous one already is not stored (ADR-108).
		return $parsed->isOk() ? $parsed->unwrap() : self::disabled();
	}

	/**
	 * Parses a stored policy.
	 *
	 * @param string $json Document.
	 * @return Result<EarlyPolicy>
	 */
	public static function parse( string $json ): Result {
		$data = \json_decode( $json, true );

		if ( ! \is_array( $data ) ) {
			return Result::err( new Failure( 'early_policy.invalid_json' ) );
		}

		return self::fromArray( $data );
	}

	/**
	 * Validates a decoded policy.
	 *
	 * @param array<mixed> $data Document.
	 * @return Result<EarlyPolicy>
	 */
	public static function fromArray( array $data ): Result {
		$known = array( 'enabled', 'hardMode', 'routes', 'ips', 'allowIps', 'bots' );

		foreach ( \array_keys( $data ) as $key ) {
			if ( ! \in_array( (string) $key, $known, true ) ) {
				return Result::err( new Failure( 'early_policy.unknown_key', (string) $key ) );
			}
		}

		$routes = self::cleanRoutes( $data['routes'] ?? array() );

		if ( $routes instanceof Failure ) {
			return Result::err( $routes );
		}

		$deny = self::cleanBlocks( $data['ips'] ?? array() );

		if ( $deny instanceof Failure ) {
			return Result::err( $deny );
		}

		$allow = self::cleanBlocks( $data['allowIps'] ?? array() );

		if ( $allow instanceof Failure ) {
			return Result::err( $allow );
		}

		$bots = $data['bots'] ?? array();

		if ( ! \is_array( $bots ) ) {
			return Result::err( new Failure( 'early_policy.bad_bots' ) );
		}

		$botDeny = self::cleanMarkers( $bots['deny'] ?? array() );

		if ( $botDeny instanceof Failure ) {
			return Result::err( $botDeny );
		}

		$botAllow = self::cleanMarkers( $bots['allow'] ?? array() );

		if ( $botAllow instanceof Failure ) {
			return Result::err( $botAllow );
		}

		return Result::ok(
			new self(
				self::boolValue( $data['enabled'] ?? true ),
				self::boolValue( $data['hardMode'] ?? false ),
				$routes,
				$deny,
				$allow,
				$botDeny,
				$botAllow
			)
		);
	}

	/**
	 * Whether the policy applies.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool {
		return $this->enabled;
	}

	/**
	 * Whether a spent window also refuses safe methods (never for a fresh address).
	 *
	 * @return bool
	 */
	public function isHardMode(): bool {
		return $this->hardMode;
	}

	/**
	 * The rule that applies to a path, if any.
	 *
	 * @param string $path Request URI, query string allowed.
	 * @return array{limit:int,window:int}|null
	 */
	public function routeFor( string $path ): ?array {
		$clean = \strtok( $path, '?' );
		$clean = false === $clean ? $path : $clean;

		foreach ( $this->routes as $route ) {
			if ( \str_ends_with( $route['path'], '*' ) ) {
				if ( \str_starts_with( $clean, \substr( $route['path'], 0, -1 ) ) ) {
					return array(
						'limit'  => $route['limit'],
						'window' => $route['window'],
					);
				}

				continue;
			}

			if ( \rtrim( $clean, '/' ) === \rtrim( $route['path'], '/' ) ) {
				return array(
					'limit'  => $route['limit'],
					'window' => $route['window'],
				);
			}
		}

		return null;
	}

	/**
	 * Whether the owner refuses this address.
	 *
	 * @param IpAddress $ip Address.
	 * @return bool
	 */
	public function deniesAddress( IpAddress $ip ): bool {
		return self::matches( $ip, $this->deny );
	}

	/**
	 * Whether the owner vouches for this address (exempt from owner rules and counters, not from the list).
	 *
	 * @param IpAddress $ip Address.
	 * @return bool
	 */
	public function allowsAddress( IpAddress $ip ): bool {
		return self::matches( $ip, $this->allow );
	}

	/**
	 * Which crawler marker the owner refuses, if any.
	 *
	 * @param UserAgent|null $userAgent Declared agent.
	 * @return string|null
	 */
	public function deniesBot( ?UserAgent $userAgent ): ?string {
		return self::markerIn( $userAgent, $this->botDeny );
	}

	/**
	 * Which crawler marker the owner exempts from counters, if any.
	 *
	 * @param UserAgent|null $userAgent Declared agent.
	 * @return string|null
	 */
	public function allowsBot( ?UserAgent $userAgent ): ?string {
		return self::markerIn( $userAgent, $this->botAllow );
	}

	/**
	 * Normalised form, for export and for the screen.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		$bots = array();

		if ( array() !== $this->botDeny ) {
			$bots['deny'] = $this->botDeny;
		}

		if ( array() !== $this->botAllow ) {
			$bots['allow'] = $this->botAllow;
		}

		return array(
			'enabled'  => $this->enabled,
			'hardMode' => $this->hardMode,
			'routes'   => $this->routes,
			'ips'      => $this->denySource(),
			'allowIps' => $this->allowSource(),
			'bots'     => $bots,
		);
	}

	/**
	 * Human-readable deny blocks.
	 *
	 * @return list<string>
	 */
	private function denySource(): array {
		return $this->compiledToStrings( $this->deny );
	}

	/**
	 * Human-readable allow blocks.
	 *
	 * @return list<string>
	 */
	private function allowSource(): array {
		return $this->compiledToStrings( $this->allow );
	}

	/**
	 * Turns compiled blocks back into their text form.
	 *
	 * @param list<array{0:string,1:int,2:int,3:int}> $rules Compiled rules.
	 * @return list<string>
	 */
	private function compiledToStrings( array $rules ): array {
		$out = array();

		foreach ( $rules as $rule ) {
			$text = \inet_ntop( $rule[0] );

			if ( ! \is_string( $text ) ) {
				continue;
			}

			$full = 4 === \strlen( $rule[0] ) ? 32 : 128;

			// A single address is written as an address, not as `/32`: the document people read and edit
			// must round-trip through the same text they typed.
			$out[] = $rule[3] === $full ? $text : $text . '/' . $rule[3];
		}

		return $out;
	}

	/**
	 * Matches an address against compiled blocks.
	 *
	 * @param IpAddress                               $ip Address.
	 * @param list<array{0:string,1:int,2:int,3:int}> $rules Compiled rules.
	 * @return bool
	 */
	private static function matches( IpAddress $ip, array $rules ): bool {
		if ( array() === $rules ) {
			return false;
		}

		$packed = \inet_pton( (string) $ip );

		if ( false === $packed ) {
			return false;
		}

		foreach ( $rules as $rule ) {
			[ $prefix, $full, $rest, $length ] = $rule;

			if ( \strlen( $packed ) !== \strlen( $prefix ) ) {
				continue;
			}

			if ( \substr( $packed, 0, $full ) !== \substr( $prefix, 0, $full ) ) {
				continue;
			}

			if ( 0 === $rest ) {
				return true;
			}

			if ( ( \ord( $packed[ $full ] ) >> ( 8 - $rest ) ) === ( \ord( $prefix[ $full ] ) >> ( 8 - $rest ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Which of the markers the agent claims.
	 *
	 * @param UserAgent|null $userAgent Declared agent.
	 * @param list<string>   $markers Markers.
	 * @return string|null
	 */
	private static function markerIn( ?UserAgent $userAgent, array $markers ): ?string {
		if ( null === $userAgent || array() === $markers || ! $userAgent->isBotLike() ) {
			return null;
		}

		$haystack = \strtolower( $userAgent->value() );

		foreach ( $markers as $marker ) {
			if ( \str_contains( $haystack, $marker ) ) {
				return $marker;
			}
		}

		return null;
	}

	/**
	 * Validates route rules.
	 *
	 * @param mixed $raw Candidate.
	 * @return list<array{path:string,limit:int,window:int}>|Failure
	 */
	private static function cleanRoutes( mixed $raw ): array|Failure {
		if ( ! \is_array( $raw ) ) {
			return new Failure( 'early_policy.bad_routes' );
		}

		if ( \count( $raw ) > self::MAX_ROUTES ) {
			return new Failure( 'early_policy.too_many_routes' );
		}

		$routes = array();

		foreach ( $raw as $entry ) {
			if ( ! \is_array( $entry ) ) {
				return new Failure( 'early_policy.bad_route' );
			}

			$path = $entry['path'] ?? null;

			if ( ! \is_string( $path ) || '' === $path || \strlen( $path ) > self::MAX_PATH || ! \str_starts_with( $path, '/' ) ) {
				return new Failure( 'early_policy.bad_route_path' );
			}

			$limit  = $entry['limit'] ?? null;
			$window = $entry['window'] ?? null;

			if ( ! \is_int( $limit ) || $limit < 1 || $limit > 1000 ) {
				return new Failure( 'early_policy.bad_route_limit' );
			}

			if ( ! \is_int( $window ) || $window < 1 || $window > 3600 ) {
				return new Failure( 'early_policy.bad_route_window' );
			}

			$routes[] = array(
				'path'   => $path,
				'limit'  => $limit,
				'window' => $window,
			);
		}

		return $routes;
	}

	/**
	 * Validates and compiles address blocks.
	 *
	 * @param mixed $raw Candidate.
	 * @return list<array{0:string,1:int,2:int,3:int}>|Failure
	 */
	private static function cleanBlocks( mixed $raw ): array|Failure {
		if ( ! \is_array( $raw ) ) {
			return new Failure( 'early_policy.bad_addresses' );
		}

		if ( \count( $raw ) > self::MAX_ADDRESSES ) {
			return new Failure( 'early_policy.too_many_addresses' );
		}

		$rules = array();

		foreach ( $raw as $entry ) {
			if ( ! \is_string( $entry ) ) {
				return new Failure( 'early_policy.bad_address' );
			}

			$entry = \trim( $entry );
			$block = $entry;

			if ( ! \str_contains( $entry, '/' ) ) {
				$packed = IpAddress::isValid( $entry ) ? \inet_pton( $entry ) : false;

				if ( false === $packed ) {
					return new Failure( 'early_policy.bad_address', $entry );
				}

				// A bare address is a /32 or a /128, never a guess about intent.
				$block = $entry . ( 16 === \strlen( $packed ) ? '/128' : '/32' );
			}

			if ( ! IpAddress::isCidr( $block ) ) {
				return new Failure( 'early_policy.bad_address', $entry );
			}

			[ $base, $bits ] = \explode( '/', $block );
			$prefix          = \inet_pton( \trim( $base ) );

			if ( false === $prefix ) {
				return new Failure( 'early_policy.bad_address', $entry );
			}

			$rules[] = array( $prefix, \intdiv( (int) $bits, 8 ), (int) $bits % 8, (int) $bits );
		}

		return $rules;
	}

	/**
	 * Validates bot markers.
	 *
	 * @param mixed $raw Candidate.
	 * @return list<string>|Failure
	 */
	private static function cleanMarkers( mixed $raw ): array|Failure {
		if ( ! \is_array( $raw ) ) {
			return new Failure( 'early_policy.bad_bots' );
		}

		if ( \count( $raw ) > self::MAX_BOTS ) {
			return new Failure( 'early_policy.too_many_bots' );
		}

		$markers = array();

		foreach ( $raw as $entry ) {
			if ( ! \is_string( $entry ) || 1 !== \preg_match( '/^[a-z0-9-]{2,32}$/', \strtolower( $entry ) ) ) {
				return new Failure( 'early_policy.bad_bot_marker' );
			}

			$markers[] = \strtolower( $entry );
		}

		return $markers;
	}

	/**
	 * Loose boolean from JSON.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	private static function boolValue( mixed $value ): bool {
		return true === $value || '1' === $value || 'true' === $value;
	}
}
