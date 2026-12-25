<?php
/**
 * Extractable list of translation keys.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

/**
 * The translator port takes dynamic keys, which `wp i18n make-pot` cannot discover on its own.
 * This method holds every key as a literal `__()` call so extraction stays reliable, and tests
 * can assert that a key used in code exists here.
 */
final class TranslationKeys {

	/**
	 * Cached key => English map, so the fallback path does not call `__()` sixteen times per label.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $defaults = null;

	/**
	 * English text for one key, used when no translation is installed for the current locale.
	 *
	 * Without this the settings screen renders raw keys (`settings.title`) on a site with no
	 * `.mo` file — `__()` returns its first argument unchanged.
	 *
	 * @param string $key Translation key.
	 * @return string English text, or the key itself when it is not in the list.
	 */
	public static function default( string $key ): string {
		self::$defaults ??= self::all();

		return self::$defaults[ $key ] ?? $key;
	}

	/**
	 * Every user-facing string, as extractable literals.
	 *
	 * @return array<string,string> Key => translated string.
	 */
	public static function all(): array {
		return array(
			'settings.title'                     => \__( 'Anti-Spam', 'lean-antispam' ),
			'settings.menu'                      => \__( 'Anti-Spam', 'lean-antispam' ),
			'settings.intro'                     => \__( 'Local-first spam protection. No data leaves this site.', 'lean-antispam' ),
			'settings.fail_mode'                 => \__( 'When the remote service is unavailable', 'lean-antispam' ),
			'settings.fail_mode.open'            => \__( 'Let submissions through (recommended)', 'lean-antispam' ),
			'settings.fail_mode.closed'          => \__( 'Hold submissions for review', 'lean-antispam' ),
			'settings.threshold.block'           => \__( 'Block threshold', 'lean-antispam' ),
			'settings.threshold.order_hold'      => \__( 'Hold orders scoring at least', 'lean-antispam' ),
			'settings.threshold.review'          => \__( 'Review threshold', 'lean-antispam' ),
			'settings.threshold.challenge'       => \__( 'Challenge threshold', 'lean-antispam' ),
			'settings.remote_timeout'            => \__( 'Remote lookup timeout (ms)', 'lean-antispam' ),
			'settings.reputation_ttl'            => \__( 'Reputation cache lifetime (s)', 'lean-antispam' ),
			'settings.reputation_key'            => \__( 'Reputation API key (optional)', 'lean-antispam' ),
			'settings.telemetry.heading'         => \__( 'Usage counters', 'lean-antispam' ),
			'settings.telemetry.what'            => \__( 'Opt-in, local only: this version sends nothing anywhere. Counted: the events listed below — no IP address, email address, comment text, user agent or site URL is ever stored with them. Switching the option off deletes them.', 'lean-antispam' ),
			'settings.telemetry.enabled'         => \__( 'Record anonymous usage counters on this site', 'lean-antispam' ),
			'settings.telemetry.activation'      => \__( 'activation — that the plugin was switched on, counted once per activation', 'lean-antispam' ),
			'settings.telemetry.trial_start'     => \__( 'trial start — that the 14-day trial was begun, counted once, with the plan it unlocks', 'lean-antispam' ),
			'settings.telemetry.plan_changed'    => \__( 'plan change — that the plan in force changed (for example free to paid, or paid to free), with the two plan names and no account detail', 'lean-antispam' ),
			'settings.telemetry.licence_invalid' => \__( 'licence rejected — that a key did not verify, or that the public key file on this site is not the one this build was published with, counted once per request', 'lean-antispam' ),
			'settings.login_guard'               => \__( 'Pause logins from one address after 10 failed attempts in 10 minutes', 'lean-antispam' ),
			'settings.retention_days'            => \__( 'Keep the decision log for (days)', 'lean-antispam' ),
			'status.early_blocked_30d'           => \__( 'Refused before the page (30 days)', 'lean-antispam' ),
			'status.early_would_block'           => \__( 'Would have been refused (30 days)', 'lean-antispam' ),
			'status.early_bots'                  => \__( 'Crawlers refused', 'lean-antispam' ),
			'status.early_bytes'                 => \__( 'Estimated bytes never sent', 'lean-antispam' ),
			'status.early_source'                => \__( 'Counting', 'lean-antispam' ),
			'status.exact'                       => \__( 'exact (object cache)', 'lean-antispam' ),
			'status.sampled'                     => \__( 'sampled (no object cache)', 'lean-antispam' ),
			'early.policy.title'                 => \__( 'Early layer policy (Studio and Agency)', 'lean-antispam' ),
			'early.policy.what'                  => \__( 'One JSON document: per-route request windows, addresses and networks you always refuse, addresses you always trust, and the crawlers you want to keep out. Leave it empty to keep the defaults. The same document travels through wp antispam policy export and import, so one site can configure the rest.', 'lean-antispam' ),
			'early.policy.example'               => \__( 'Example: {"hardMode":false,"routes":[{"path":"/checkout","limit":5,"window":60}],"ips":["203.0.113.0/24"],"allowIps":["198.51.100.7"],"bots":{"deny":["bytespider"]}}', 'lean-antispam' ),
			'early.policy.invalid'               => \__( 'That policy was not applied: the previous one is still in force. Reason', 'lean-antispam' ),
			'settings.early_flood_deny'          => \__( 'Also refuse a client that sends too many requests (deny instead of only logging)', 'lean-antispam' ),
			'settings.early_flood_deny.what'     => \__( 'Counts requests that change something — a comment, a registration, a checkout — per address, and refuses the ones over the limit with a 429 and a Retry-After. Off by default: a shared address (an office, a phone network, a school) can look like a flood. While it is off, the count is still written to the log, so you can see what would have happened.', 'lean-antispam' ),
			'settings.early_flood_limit'         => \__( 'Requests allowed per window', 'lean-antispam' ),
			'settings.early_flood_window'        => \__( 'Window length in seconds', 'lean-antispam' ),
			'settings.early_list_deny'           => \__( 'Refuse known hostile addresses before the page is built', 'lean-antispam' ),
			'settings.early_list_deny.what'      => \__( 'Requests that change something — a comment, a registration, a checkout — are refused with a 403 when the address is on the signed list. Normal page views, signed-in visitors and the login screen are never touched. Turn this off if a real customer is caught: the decision is still recorded, nothing is blocked.', 'lean-antispam' ),
			'settings.dry_run'                   => \__( 'Dry run: record what would have happened, block nothing', 'lean-antispam' ),
			'settings.dry_run.what'              => \__( 'Every decision is still scored and logged, and the log shows what the thresholds wanted. Nothing is blocked, held or challenged while this is on — useful for a first week, or before tightening the thresholds.', 'lean-antispam' ),
			'log.dry'                            => \__( 'dry run — would have been %action%', 'lean-antispam' ),
			'lists.menu'                         => \__( 'Anti-Spam lists', 'lean-antispam' ),
			'lists.title'                        => \__( 'Your own allow and deny lists', 'lean-antispam' ),
			'lists.what'                         => \__( 'Patterns you write yourself, checked before the heuristics: an allow match is never scored again, a deny match blocks on its own. Use * for any run of characters and ? for one.', 'lean-antispam' ),
			// translators: %used% is how many patterns are stored.
			'lists.capacity'                     => \__( '%used% patterns stored.', 'lean-antispam' ),
			// translators: %used% is how many patterns are stored, %limit% how many the plan allows.
			'lists.capacity.limited'             => \__( '%used% of %limit% patterns stored.', 'lean-antispam' ),
			'lists.col.list'                     => \__( 'List', 'lean-antispam' ),
			'lists.col.kind'                     => \__( 'Matches', 'lean-antispam' ),
			'lists.col.pattern'                  => \__( 'Pattern', 'lean-antispam' ),
			'lists.col.remove'                   => \__( 'Remove', 'lean-antispam' ),
			'lists.deny'                         => \__( 'Deny (block)', 'lean-antispam' ),
			'lists.allow'                        => \__( 'Allow (never touch)', 'lean-antispam' ),
			'lists.kind.email'                   => \__( 'Email address', 'lean-antispam' ),
			'lists.kind.domain'                  => \__( 'Email domain', 'lean-antispam' ),
			'lists.kind.ip'                      => \__( 'IP address', 'lean-antispam' ),
			'lists.kind.user_agent'              => \__( 'User agent', 'lean-antispam' ),
			'lists.add.heading'                  => \__( 'Add a pattern', 'lean-antispam' ),
			'lists.add'                          => \__( 'Add', 'lean-antispam' ),
			'lists.import.heading'               => \__( 'Import CSV', 'lean-antispam' ),
			'lists.import.what'                  => \__( 'One entry per line: list,kind,pattern — for example deny,email,*@spam.example. Lines starting with # are ignored, and an entry that already exists is skipped.', 'lean-antispam' ),
			'lists.import'                       => \__( 'Import', 'lean-antispam' ),
			'lists.empty'                        => \__( 'No patterns yet.', 'lean-antispam' ),
			'lists.added'                        => \__( 'Pattern added.', 'lean-antispam' ),
			'lists.removed'                      => \__( 'Pattern removed.', 'lean-antispam' ),
			'lists.skipped'                      => \__( 'Nothing was changed: the pattern was invalid or already in the list.', 'lean-antispam' ),
			'lists.imported'                     => \__( 'Import finished.', 'lean-antispam' ),
			'lists.over'                         => \__( 'The list is full for this plan. Nothing was lost; remove a pattern or move to a plan without a limit.', 'lean-antispam' ),
			'lists.forbidden'                    => \__( 'You are not allowed to change these lists.', 'lean-antispam' ),
			'lists.locked'                       => \__( 'Your own allow and deny lists are part of the paid plans. Nothing was changed.', 'lean-antispam' ),
			'log.menu'                           => \__( 'Anti-Spam log', 'lean-antispam' ),
			'log.title'                          => \__( 'Decision log', 'lean-antispam' ),
			'log.what'                           => \__( 'Every submission with its score and the reasons behind the chosen action. Subjects are stored as salted hashes — no comment text, email address or IP is kept.', 'lean-antispam' ),
			'log.empty'                          => \__( 'No decisions recorded yet.', 'lean-antispam' ),
			'log.col.when'                       => \__( 'When', 'lean-antispam' ),
			'log.col.kind'                       => \__( 'Entry point', 'lean-antispam' ),
			'log.col.action'                     => \__( 'Action', 'lean-antispam' ),
			'log.col.score'                      => \__( 'Score', 'lean-antispam' ),
			'log.col.reasons'                    => \__( 'Reasons', 'lean-antispam' ),
			'log.col.allow'                      => \__( 'Allow list', 'lean-antispam' ),
			'log.suppress'                       => \__( 'Never touch this client', 'lean-antispam' ),
			'log.suppress.what'                  => \__( 'One click adds the hashed subject to the allow list, so it is never scored again.', 'lean-antispam' ),
			'log.suppressed'                     => \__( 'Client added to the allow list.', 'lean-antispam' ),
			'log.analytics.heading'              => \__( 'What the log adds up to', 'lean-antispam' ),
			// translators: %days% is how many days the log covers.
			'log.analytics.what'                 => \__( 'Aggregates over the last %days% days: no extra storage, the same decisions counted a second way.', 'lean-antispam' ),
			'log.analytics.actions'              => \__( 'Actions', 'lean-antispam' ),
			'log.analytics.reasons'              => \__( 'Top reasons', 'lean-antispam' ),
			'log.analytics.daily'                => \__( 'Per day', 'lean-antispam' ),
			'log.analytics.empty'                => \__( 'Nothing recorded in this period.', 'lean-antispam' ),
			'suppress.forbidden'                 => \__( 'You are not allowed to change the allow list.', 'lean-antispam' ),
			'suppress.locked'                    => \__( 'The one-click allow list is part of the suppression workflow plan. Nothing was changed.', 'lean-antispam' ),
			'settings.export.heading'            => \__( 'Decision log export', 'lean-antispam' ),
			'settings.export'                    => \__( 'Download the decision log (CSV)', 'lean-antispam' ),
			'settings.export.hint'               => \__( 'Timestamps, entry points, actions, scores, reasons and hashed subjects — never comment text, email addresses or IP addresses.', 'lean-antispam' ),
			'settings.dataset_updates'           => \__( 'Download fresher spam lists when they are published', 'lean-antispam' ),
			'settings.dataset_updates.what'      => \__( 'Opt-in: the site fetches the published list and sends nothing but the plugin version. Every file is checked against its published sha256 before it replaces the bundled one, and a failed check keeps the list you already have.', 'lean-antispam' ),
			'settings.license.heading'           => \__( 'Plan and licence', 'lean-antispam' ),
			'settings.license.what'              => \__( 'A licence key unlocks optional extras. It is verified on this site — nothing is sent anywhere, and spam protection works without a key.', 'lean-antispam' ),
			'settings.license.key'               => \__( 'Licence key', 'lean-antispam' ),
			'settings.license.none'              => \__( 'No licence installed — the Free plan.', 'lean-antispam' ),
			'settings.license.invalid'           => \__( 'That key is not valid. Check that you pasted all of it; the previous key, if any, was kept.', 'lean-antispam' ),
			'settings.license.tampered'          => \__( 'The licence public key on this site is not the one this build was published with, so no key can be checked. Reinstall the plugin from the official archive.', 'lean-antispam' ),
			'settings.license.active'            => \__( 'Active: %plan% plan.', 'lean-antispam' ),
			// translators: %plan% is the plan name (Solo, Studio, Agency); %days% is how many days the trial has left.
			'settings.license.trial'             => \__( 'Trial: %plan% plan, %days% days left.', 'lean-antispam' ),
			'settings.license.trial_over'        => \__( 'The 14-day trial has ended — the Free plan. Spam protection is unchanged.', 'lean-antispam' ),
			'settings.license.start_trial'       => \__( 'Start the 14-day trial (no card, every extra included)', 'lean-antispam' ),
			'settings.license.expired'           => \__( 'Expired: the %plan% plan is no longer active. Extras are off, spam protection is unchanged.', 'lean-antispam' ),
			'settings.license.revoked'           => \__( 'This key was refunded or revoked. Extras are off, spam protection is unchanged. If you bought it again, paste the new key.', 'lean-antispam' ),
			'settings.license.priority'          => \__( 'Dataset refresh: %recurrence%.', 'lean-antispam' ),
			// translators: %used% is how many sites this install can see, %limit% how many the licence covers.
			'settings.license.sites'             => \__( 'Sites: %used% of %limit%.', 'lean-antispam' ),
			// translators: %used% is how many sites this install can see, %limit% how many the licence covers.
			'settings.license.sites_over'        => \__( 'Sites: %used% of %limit% — this network is over the licence budget. Extras stay on; nothing was switched off, because only the vendor can count your other installs.', 'lean-antispam' ),
			'settings.telemetry.counts'          => \__( 'Recorded so far', 'lean-antispam' ),
			'settings.telemetry.empty'           => \__( 'Nothing recorded yet.', 'lean-antispam' ),
			'settings.save'                      => \__( 'Save changes', 'lean-antispam' ),
			'settings.forbidden'                 => \__( 'You are not allowed to change these settings.', 'lean-antispam' ),
			'guard.blocked'                      => \__( 'Your submission was blocked as spam.', 'lean-antispam' ),
			'guard.checkout_blocked'             => \__( 'We could not verify this order. Please try again or contact us.', 'lean-antispam' ),
			'rest.forbidden'                     => \__( 'You are not allowed to do that.', 'lean-antispam' ),
			'rest.invalid_email'                 => \__( 'That email address is not valid.', 'lean-antispam' ),
			'rest.rate_limited'                  => \__( 'Too many requests. Please try again in a minute.', 'lean-antispam' ),
			'login.throttled'                    => \__( 'Too many login attempts from your address. Please wait a few minutes and try again.', 'lean-antispam' ),
			// translators: %score% is the risk score of the order.
			'order.held'                         => \__( 'Held for review by Anti-Spam: score %score%. The reasons are in the decision log; approve or cancel the order as usual.', 'lean-antispam' ),
			'export.forbidden'                   => \__( 'You are not allowed to download the decision log.', 'lean-antispam' ),
			'export.locked'                      => \__( 'The CSV export is part of the extended retention plan. Nothing was lost: the log is still kept for the days shown on this screen.', 'lean-antispam' ),
			'history.title'                      => \__( 'Existing spam', 'lean-antispam' ),
			'history.menu'                       => \__( 'Anti-Spam cleanup', 'lean-antispam' ),
			'history.intro'                      => \__( 'Check what was on this site before the plugin was installed. Nothing is changed here: this screen only lists what looks like spam and why.', 'lean-antispam' ),
			// translators: %scanned% rows read so far.
			'history.progress'                   => \__( 'Scanned %scanned%.', 'lean-antispam' ),
			// translators: %total% is a rough count of rows in this history.
			'history.total'                      => \__( 'About %total% rows in this history.', 'lean-antispam' ),
			// translators: %blocked% how many rows look like spam.
			'history.blocked'                    => \__( '%blocked% look like spam.', 'lean-antispam' ),
			'history.scan'                       => \__( 'Scan the next 100', 'lean-antispam' ),
			'history.restart'                    => \__( 'Start over', 'lean-antispam' ),
			'history.empty'                      => \__( 'Nothing scanned yet. Press the button above to read the first hundred rows.', 'lean-antispam' ),
			'history.col.object'                 => \__( 'Object', 'lean-antispam' ),
			'history.col.kind'                   => \__( 'Kind', 'lean-antispam' ),
			'history.col.action'                 => \__( 'Action', 'lean-antispam' ),
			'history.col.score'                  => \__( 'Score', 'lean-antispam' ),
			'history.col.reasons'                => \__( 'Reasons', 'lean-antispam' ),
			'cleanup.title'                      => \__( 'Clean up what the scan found', 'lean-antispam' ),
			// translators: %count% rows waiting for a decision.
			'cleanup.waiting'                    => \__( '%count% rows are waiting for a decision.', 'lean-antispam' ),
			'cleanup.note'                       => \__( 'Spam and trash are reversible: spam can be undone from the comments screen, trash waits in the WordPress trash. Delete is permanent.', 'lean-antispam' ),
			'cleanup.spam'                       => \__( 'Mark as spam', 'lean-antispam' ),
			'cleanup.trash'                      => \__( 'Move to trash', 'lean-antispam' ),
			'cleanup.delete'                     => \__( 'Delete permanently', 'lean-antispam' ),
			'cleanup.locked'                     => \__( 'Bulk cleanup is part of the Solo, Studio and Agency plans. Nothing was changed.', 'lean-antispam' ),
			'status.title'                       => \__( 'What this site is doing', 'lean-antispam' ),
			'status.what'                        => \__( 'One glance: the version that is running, the datasets it has, and what the engine decided in the last thirty days. The same numbers `wp antispam status` prints.', 'lean-antispam' ),
			'status.col.field'                   => \__( 'Field', 'lean-antispam' ),
			'status.col.value'                   => \__( 'Value', 'lean-antispam' ),
			'status.plugin_version'              => \__( 'Plugin version', 'lean-antispam' ),
			'status.schema_version'              => \__( 'Database schema', 'lean-antispam' ),
			'status.datasets'                    => \__( 'Dataset files', 'lean-antispam' ),
			'status.mode'                        => \__( 'Mode', 'lean-antispam' ),
			'status.fail_mode'                   => \__( 'On provider failure', 'lean-antispam' ),
			'status.retention'                   => \__( 'Log kept for (days)', 'lean-antispam' ),
			'status.decisions_30d'               => \__( 'Decisions in 30 days', 'lean-antispam' ),
			'status.fail_open_30d'               => \__( 'Fail-open events in 30 days', 'lean-antispam' ),
			'status.last_decision'               => \__( 'Last decision', 'lean-antispam' ),
			'status.enforce'                     => \__( 'Enforce', 'lean-antispam' ),
			'status.observe'                     => \__( 'Observe only (dry run)', 'lean-antispam' ),
			'status.none'                        => \__( 'Nothing yet', 'lean-antispam' ),
		);
	}

	/**
	 * Key list used by wiring and tests.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return \array_keys( self::all() );
	}
}
