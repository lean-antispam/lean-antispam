<?php
/**
 * Names of the usage events the plugin may count. Adapters store them; Core only names them.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Opt-in only (ADR-040, ADR-059): a case may only be added together with the sentence that
 * discloses it on the settings screen, and `settings.telemetry.<case>` is that sentence's key —
 * `TelemetryTest` fails when the pair is incomplete, so nothing can be counted silently.
 */
enum TelemetryName: string {

	case Activation = 'activation';

	/*
	 * Growth signals S8 asks for, counted on the site and never sent anywhere: a trial that started,
	 * and a change of the effective plan (free → paid, trial → paid, paid → free, which is the churn
	 * count). The plan slugs travel as properties — they are product names, not personal data
	 * (ADR-092).
	 */
	case TrialStart  = 'trial_start';
	case PlanChanged = 'plan_changed';

	/*
	 * A key that did not verify, or a build whose public key file is not the published one (ADR-114).
	 * The count is what makes a replaced file visible without a network call: the owner sees it on the
	 * settings screen, and nothing about the site leaves it.
	 */
	case LicenceInvalid = 'licence_invalid';
}
