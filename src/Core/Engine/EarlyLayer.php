<?php
/**
 * The stateless half of the early layer: a listed address is refused before the page is built.
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\DatasetProviderInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\EarlyRequest;
use AntiSpam\Core\Domain\EarlyVerdict;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\Subject;
use Throwable;

/**
 * Zero queries, one Bloom lookup: measured at ≈5 µs p50 for the whole decision (docs/EARLY-LAYER.md),
 * which is why this may run on `init` for every request while the flood counters may not.
 *
 * The rules, in order, and each one is a deliberate refusal to guess:
 *
 * - **safe methods are never denied.** A cached GET does not even reach PHP on most sites, and denying
 *   one on the sites where it does would make our protection dependent on somebody's cache config.
 * - **signed-in visitors are never denied**, and neither are moderators: the trusted path of ADR-097,
 *   and an agency editing its own shop through a VPN is the case that would otherwise generate a
 *   support ticket on day one.
 * - **`wp-login.php` is out of scope** (ADR-105): the event-level login guard already counts attempts
 *   there, and an early deny on the login screen is how people get locked out of their own site.
 * - **anything that goes wrong allows the request.** A list that cannot be read is a list we do not
 *   have, never a reason to refuse a customer.
 */
final class EarlyLayer {

	/**
	 * Dataset of known hostile exits, shipped with the plugin and refreshed by the opt-in channel.
	 */
	public const DATASET = 'tor-exit-nodes';

	/**
	 * Builds the layer.
	 *
	 * @param DatasetProviderInterface    $datasets Signed lists.
	 * @param SettingsRepositoryInterface $settings Site settings.
	 */
	public function __construct(
		private readonly DatasetProviderInterface $datasets,
		private readonly SettingsRepositoryInterface $settings
	) {
	}

	/**
	 * Decides one request.
	 *
	 * @param EarlyRequest     $request Request view.
	 * @param EarlyPolicy|null $policy The owner's rules, null when the licence does not sell them.
	 * @return EarlyVerdict
	 */
	public function assess( EarlyRequest $request, ?EarlyPolicy $policy = null ): EarlyVerdict {
		if ( ! $request->isUnsafeMethod() || $request->isLoginPath() ) {
			return EarlyVerdict::allow();
		}

		if ( $request->loggedIn() || $request->canModerate() ) {
			return EarlyVerdict::allow();
		}

		$ip = $request->ip();

		if ( null === $ip ) {
			return EarlyVerdict::allow();
		}

		// The signed list first: the owner's own rules may widen the deny, never narrow this one (ADR-108).
		if ( $this->isListed( $ip ) ) {
			return EarlyVerdict::deny(
				Reason::EarlyListed,
				$this->settings->get( SettingKey::EarlyListDeny )->asBool()
			);
		}

		if ( null === $policy || ! $policy->isEnabled() ) {
			return EarlyVerdict::allow();
		}

		// An explicit, licensed rule is applied as written: the site owner asked for it by name.
		if ( $policy->deniesAddress( $ip ) || null !== $policy->deniesBot( $request->userAgent() ) ) {
			return EarlyVerdict::deny( Reason::EarlyOwnerRule, true );
		}

		return EarlyVerdict::allow();
	}

	/**
	 * Whether the address is on the shipped list.
	 *
	 * @param IpAddress $ip Client address.
	 * @return bool
	 */
	private function isListed( IpAddress $ip ): bool {
		try {
			return $this->datasets->has( DatasetId::fromString( self::DATASET ), Subject::fromIp( $ip ) );
		} catch ( Throwable ) {
			// A missing or corrupt list is not evidence of spam (ADR-010).
			return false;
		}
	}
}
