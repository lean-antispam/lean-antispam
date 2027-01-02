<?php
/**
 * The plan badge: the one answer to "which plan is this site on?" (docs/WP-UI-PLAN.md U1, ADR-248).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Shared\SystemClock;
use Psr\Clock\ClockInterface;

/**
 * Before this class the screen had nowhere to say "Pro": the title was the brand on every plan and the
 * only trace of a licence was a sentence under a password field two screens down. One badge, computed
 * from the same `Entitlement` every gate already reads, is now printed next to the heading of every
 * screen this product owns — and it is recomputed per request, so pasting a key changes it at once.
 */
final class PlanBadge {

	/**
	 * Tone of an install without any licence.
	 */
	public const TONE_NEUTRAL = 'neutral';

	/**
	 * Tone of a running trial.
	 */
	public const TONE_TRIAL = 'trial';

	/**
	 * Tone of a paid plan that is still valid.
	 */
	public const TONE_PAID = 'paid';

	/**
	 * Tone of a plan that no longer holds (expired, revoked, unverifiable).
	 */
	public const TONE_MUTED = 'muted';

	/**
	 * Length of the trial, in days — the same 14 `Pro\TrialPolicy` grants. Repeated, not imported: the
	 * free plugin must not depend on the add-on (ADR-084).
	 */
	private const TRIAL_DAYS = 14;

	/**
	 * Badge for one entitlement.
	 *
	 * @param Entitlement $entitlement   What the site may use right now.
	 * @param int         $trialDaysLeft Days left on the trial, from `trialDaysLeft()`.
	 * @return array{code:string,label_key:string,args:array<string,string|int>,tone:string}
	 */
	public static function of( Entitlement $entitlement, int $trialDaysLeft = 0 ): array {
		$plan = \ucfirst( $entitlement->plan()->value );
		$date = $entitlement->expiresAt()?->format( 'Y-m-d' );

		return match ( $entitlement->status() ) {
			LicenseStatus::Trial   => self::badge( 'trial', 'plan.badge.trial', array( 'days' => \max( 0, $trialDaysLeft ) ), self::TONE_TRIAL ),
			LicenseStatus::Active  => null === $date
				? self::badge( $entitlement->plan()->value, 'plan.badge.paid', array( 'plan' => $plan ), self::TONE_PAID )
				: self::badge(
					$entitlement->plan()->value, 'plan.badge.paid_until', array(
						'plan' => $plan,
						'date' => $date,
					), self::TONE_PAID
				),
			LicenseStatus::Expired => null === $date
				? self::badge( 'expired', 'plan.badge.expired', array( 'plan' => $plan ), self::TONE_MUTED )
				: self::badge(
					'expired', 'plan.badge.expired_on', array(
						'plan' => $plan,
						'date' => $date,
					), self::TONE_MUTED
				),
			LicenseStatus::Revoked => self::badge( 'revoked', 'plan.badge.revoked', array(), self::TONE_MUTED ),
			LicenseStatus::Invalid => self::badge( 'invalid', 'plan.badge.invalid', array(), self::TONE_MUTED ),
			LicenseStatus::Missing => self::badge( 'free', 'plan.badge.free', array(), self::TONE_NEUTRAL ),
		};
	}

	/**
	 * Badge for this install: the registry's entitlement, read once per screen.
	 *
	 * @return array{code:string,label_key:string,args:array<string,string|int>,tone:string}
	 */
	public static function current(): array {
		return self::of( EntitlementRegistry::provider()->entitlement(), self::trialDaysLeft() );
	}

	/**
	 * The badge as a sentence, in the current locale.
	 *
	 * @param array{code:string,label_key:string,args:array<string,string|int>,tone:string} $badge      Badge from `of()`/`current()`.
	 * @param TranslatorInterface                                                           $translator Translations.
	 * @return string
	 */
	public static function text( array $badge, TranslatorInterface $translator ): string {
		return $translator->t( $badge['label_key'], $badge['args'] );
	}

	/**
	 * The badge as escaped markup, for a heading.
	 *
	 * @param array{code:string,label_key:string,args:array<string,string|int>,tone:string} $badge      Badge from `of()`/`current()`.
	 * @param TranslatorInterface                                                           $translator Translations.
	 * @return string
	 */
	public static function html( array $badge, TranslatorInterface $translator ): string {
		return '<span class="las-badge las-badge--' . \esc_attr( $badge['tone'] ) . '">'
			. \esc_html( self::text( $badge, $translator ) ) . '</span>';
	}

	/**
	 * Prints the badge.
	 *
	 * @param array{code:string,label_key:string,args:array<string,string|int>,tone:string} $badge      Badge from `of()`/`current()`.
	 * @param TranslatorInterface                                                           $translator Translations.
	 * @return void
	 */
	public static function render( array $badge, TranslatorInterface $translator ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes both halves itself: esc_attr() on the tone class, esc_html() on the label.
		echo \wp_kses_post( self::html( $badge, $translator ) );
	}

	/**
	 * The little "Pro" chip printed beside a field that only a paid plan changes (docs/WP-UI-PLAN.md
	 * U4, F-13). One helper, one look: a row that appears and disappears with the plan has to say why.
	 *
	 * @param TranslatorInterface $translator Translations.
	 * @return string Escaped markup.
	 */
	public static function chip( TranslatorInterface $translator ): string {
		return '<span class="las-badge las-badge--pro">' . \esc_html( $translator->t( 'plan.chip' ) ) . '</span>';
	}

	/**
	 * Whole days left on the trial, 0 when it never started or already ended.
	 *
	 * Read from the option rather than from `Pro\TrialPolicy`, which lives in the add-on this plugin
	 * must not depend on (ADR-084).
	 *
	 * @param ClockInterface|null $clock Injected clock.
	 * @return int
	 */
	public static function trialDaysLeft( ?ClockInterface $clock = null ): int {
		$stored  = \get_option( LicenseOptions::TRIAL_STARTED, '' );
		$started = \is_scalar( $stored ) ? (int) $stored : 0;

		if ( $started <= 0 ) {
			return 0;
		}

		$ends      = $started + ( self::TRIAL_DAYS * \DAY_IN_SECONDS );
		$remaining = $ends - ( $clock ?? new SystemClock() )->now()->getTimestamp();

		return $remaining > 0 ? (int) \ceil( $remaining / \DAY_IN_SECONDS ) : 0;
	}

	/**
	 * One badge, in the shape every caller reads.
	 *
	 * @param string                   $code      State code (`free`, `trial`, `solo`, `studio`, `agency`, `expired`, `revoked`, `invalid`).
	 * @param string                   $labelKey  Translation key of the label.
	 * @param array<string,string|int> $args  Placeholder values.
	 * @param string                   $tone      Tone class.
	 * @return array{code:string,label_key:string,args:array<string,string|int>,tone:string}
	 */
	private static function badge( string $code, string $labelKey, array $args, string $tone ): array {
		return array(
			'code'      => $code,
			'label_key' => $labelKey,
			'args'      => $args,
			'tone'      => $tone,
		);
	}
}
