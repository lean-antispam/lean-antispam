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
			'settings.title'                            => \__( 'Lean-AntiSpam', 'lean-antispam' ),
			'settings.menu'                             => \__( 'Lean-AntiSpam', 'lean-antispam' ),
			'settings.submenu'                          => \__( 'Settings', 'lean-antispam' ),
			'settings.intro'                            => \__( 'Local-first spam protection. No data leaves this site.', 'lean-antispam' ),
			'settings.fail_mode'                        => \__( 'When the remote service is unavailable', 'lean-antispam' ),
			'settings.fail_mode.open'                   => \__( 'Let submissions through (recommended)', 'lean-antispam' ),
			'settings.fail_mode.closed'                 => \__( 'Hold submissions for review', 'lean-antispam' ),
			'settings.threshold.block'                  => \__( 'Block threshold', 'lean-antispam' ),
			'settings.threshold.order_hold'             => \__( 'Hold orders scoring at least', 'lean-antispam' ),
			'settings.threshold.review'                 => \__( 'Review threshold', 'lean-antispam' ),
			'settings.threshold.challenge'              => \__( 'Challenge threshold', 'lean-antispam' ),
			'settings.remote_timeout'                   => \__( 'Remote lookup timeout (ms)', 'lean-antispam' ),
			'settings.reputation_ttl'                   => \__( 'Reputation cache lifetime (s)', 'lean-antispam' ),
			'settings.reputation_key'                   => \__( 'Reputation API key (optional)', 'lean-antispam' ),
			'settings.telemetry.heading'                => \__( 'Usage counters', 'lean-antispam' ),
			'settings.telemetry.what'                   => \__( 'Opt-in, local only: this version sends nothing anywhere. Counted: the events listed below — no IP address, email address, comment text, user agent or site URL is ever stored with them. Switching the option off deletes them.', 'lean-antispam' ),
			'settings.telemetry.enabled'                => \__( 'Record anonymous usage counters on this site', 'lean-antispam' ),
			'settings.telemetry.activation'             => \__( 'activation — that the plugin was switched on, counted once per activation', 'lean-antispam' ),
			'settings.telemetry.trial_start'            => \__( 'trial start — that the 14-day trial was begun, counted once, with the plan it unlocks', 'lean-antispam' ),
			'settings.telemetry.plan_changed'           => \__( 'plan change — that the plan in force changed (for example free to paid, or paid to free), with the two plan names and no account detail', 'lean-antispam' ),
			'settings.telemetry.licence_invalid'        => \__( 'licence rejected — that a key did not verify, or that the public key file on this site is not the one this build was published with, counted once per request', 'lean-antispam' ),
			'settings.login_guard'                      => \__( 'Pause logins from one address after 10 failed attempts in 10 minutes', 'lean-antispam' ),
			'settings.retention_days'                   => \__( 'Keep the decision log for (days)', 'lean-antispam' ),
			'early.policy.title'                        => \__( 'Rules for blocking before the page loads (Studio and Agency)', 'lean-antispam' ),
			'early.policy.what'                         => \__( 'Limits per route, addresses you always refuse or always trust, and crawlers you keep out — applied before the page is built. Leave everything empty to use the plugin defaults; the same document travels through wp antispam policy export and import.', 'lean-antispam' ),
			'early.policy.invalid'                      => \__( 'That policy was not applied: the previous one is still in force.', 'lean-antispam' ),
			'early.policy.missing'                      => \__( 'Nothing to add: the field is empty.', 'lean-antispam' ),
			'early.state.heading'                       => \__( 'State', 'lean-antispam' ),
			'early.state.enabled'                       => \__( 'The policy applies', 'lean-antispam' ),
			'early.state.enabled.help'                  => \__( 'Off — blocking before the page loads runs on the plugin defaults only.', 'lean-antispam' ),
			'early.state.hard'                          => \__( 'Hard mode', 'lean-antispam' ),
			'early.state.hard.help'                     => \__( 'A spent window also refuses safe methods (GET and HEAD). A fresh address is never touched.', 'lean-antispam' ),
			'early.on'                                  => \__( 'On', 'lean-antispam' ),
			'early.off'                                 => \__( 'Off', 'lean-antispam' ),
			'early.routes.heading'                      => \__( 'Request limits per route (max %max%)', 'lean-antispam' ),
			'early.routes.new'                          => \__( 'New route', 'lean-antispam' ),
			'early.routes.col.path'                     => \__( 'Path', 'lean-antispam' ),
			'early.routes.col.limit'                    => \__( 'Requests', 'lean-antispam' ),
			'early.routes.col.window'                   => \__( 'Seconds', 'lean-antispam' ),
			'early.routes.col.action'                   => \__( 'Action', 'lean-antispam' ),
			'early.routes.path'                         => \__( 'Path, for example /checkout', 'lean-antispam' ),
			'early.routes.limit'                        => \__( 'Requests allowed per window', 'lean-antispam' ),
			'early.routes.window'                       => \__( 'Window length in seconds', 'lean-antispam' ),
			'early.routes.requests'                     => \__( 'requests', 'lean-antispam' ),
			'early.routes.seconds'                      => \__( 's', 'lean-antispam' ),
			'early.routes.help'                         => \__( 'Fill in the new route and press + to add it.', 'lean-antispam' ),
			'early.routes.example'                      => \__( 'A trailing * matches a prefix: /checkout* also covers /checkout-thanks.', 'lean-antispam' ),
			'early.rule.name'                           => \__( 'Rule %n%', 'lean-antispam' ),
			'early.rule.error'                          => \__( 'Rule %n% needs a path, requests and seconds — or clear the whole row.', 'lean-antispam' ),
			'early.empty.routes'                        => \__( 'No route rules yet — the plugin defaults apply.', 'lean-antispam' ),
			'early.empty.list'                          => \__( 'The list is empty.', 'lean-antispam' ),
			'early.reset.summary'                       => \__( 'Reset to the plugin defaults…', 'lean-antispam' ),
			// translators: %routes% route rules, %ips% addresses and %bots% bot markers the reset removes.
			'early.reset.what'                          => \__( 'Removes route rules: %routes%, addresses: %ips%, bot markers: %bots%. The plugin defaults apply afterwards; git or wp antispam policy import can bring the document back.', 'lean-antispam' ),
			'early.reset.confirm'                       => \__( 'Yes, reset', 'lean-antispam' ),
			'early.reset.done'                          => \__( 'Reset: the plugin defaults are in effect now.', 'lean-antispam' ),
			'early.add'                                 => \__( 'Add', 'lean-antispam' ),
			'early.add.route'                           => \__( 'Add route', 'lean-antispam' ),
			'early.add.address'                         => \__( 'Add address or CIDR', 'lean-antispam' ),
			'early.add.bot'                             => \__( 'Add marker', 'lean-antispam' ),
			'early.addresses.deny'                      => \__( 'Addresses we always refuse (max %max%)', 'lean-antispam' ),
			'early.addresses.allow'                     => \__( 'Addresses we always trust (max %max%)', 'lean-antispam' ),
			'early.addresses.allow.help'                => \__( 'A trusted address is exempt from the counters and from your own rules — never from the signed list. Press + after typing; several addresses may be pasted at once, separated by a comma.', 'lean-antispam' ),
			'early.bots.heading'                        => \__( 'Bots (max %max% per list)', 'lean-antispam' ),
			'early.bots.deny'                           => \__( 'Refuse', 'lean-antispam' ),
			'early.bots.allow'                          => \__( 'Exempt from counters', 'lean-antispam' ),
			'early.remove'                              => \__( 'Remove and save', 'lean-antispam' ),
			'early.remove.named'                        => \__( 'Remove %name%', 'lean-antispam' ),
			'early.reason.invalid_json'                 => \__( 'The advanced document is not valid JSON.', 'lean-antispam' ),
			'early.reason.unknown_key'                  => \__( 'The advanced document has a field this version does not know.', 'lean-antispam' ),
			'early.reason.bad_routes'                   => \__( 'The routes are not a list of rules.', 'lean-antispam' ),
			'early.reason.too_many_routes'              => \__( 'There are too many route rules.', 'lean-antispam' ),
			'early.reason.bad_route'                    => \__( 'A route is not a rule with a path, requests and seconds.', 'lean-antispam' ),
			'early.reason.bad_route_path'               => \__( 'A route path must start with / and be at most 191 characters.', 'lean-antispam' ),
			'early.reason.bad_route_limit'              => \__( 'The number of requests must be between 1 and 1000.', 'lean-antispam' ),
			'early.reason.bad_route_window'             => \__( 'The window must be between 1 and 3600 seconds.', 'lean-antispam' ),
			'early.reason.bad_addresses'                => \__( 'The addresses are not a list.', 'lean-antispam' ),
			'early.reason.too_many_addresses'           => \__( 'There are too many addresses.', 'lean-antispam' ),
			'early.reason.bad_address'                  => \__( 'An address must be an IP address or a CIDR block, for example 203.0.113.0/24.', 'lean-antispam' ),
			'early.reason.bad_bots'                     => \__( 'The bot lists are not lists.', 'lean-antispam' ),
			'early.reason.too_many_bots'                => \__( 'There are too many bot markers.', 'lean-antispam' ),
			'early.reason.bad_bot_marker'               => \__( 'A bot marker is 2 to 32 lowercase letters, digits or hyphens.', 'lean-antispam' ),
			'early.reason.other'                        => \__( 'The policy could not be parsed.', 'lean-antispam' ),
			'early.advanced'                            => \__( 'Advanced: JSON document', 'lean-antispam' ),
			'early.advanced.help'                       => \__( 'The same document the command line and git carry. An edit here wins over the fields above, and unknown fields are refused.', 'lean-antispam' ),
			'settings.early_flood_deny'                 => \__( 'Also refuse a client that sends too many requests (deny instead of only logging)', 'lean-antispam' ),
			'settings.early_flood_deny.what'            => \__( 'Counts requests that change something — a comment, a registration, a checkout — per address, and refuses the ones over the limit with a 429 and a Retry-After. Off by default: a shared address (an office, a phone network, a school) can look like a flood. While it is off, the count is still written to the log, so you can see what would have happened.', 'lean-antispam' ),
			'settings.early_flood_limit'                => \__( 'Requests allowed per window', 'lean-antispam' ),
			'settings.early_flood_window'               => \__( 'Window length in seconds', 'lean-antispam' ),
			'settings.early_list_deny'                  => \__( 'Refuse known hostile addresses before the page is built', 'lean-antispam' ),
			'settings.early_list_deny.what'             => \__( 'Requests that change something — a comment, a registration, a checkout — are refused with a 403 when the address is on the signed list. Normal page views, signed-in visitors and the login screen are never touched. Turn this off if a real customer is caught: the decision is still recorded, nothing is blocked.', 'lean-antispam' ),
			'settings.dry_run'                          => \__( 'Dry run: record what would have happened, block nothing', 'lean-antispam' ),
			'settings.dry_run.what'                     => \__( 'Every decision is still scored and logged, and the log shows what the thresholds wanted. Nothing is blocked, held or challenged while this is on — useful for a first week, or before tightening the thresholds.', 'lean-antispam' ),
			'log.dry'                                   => \__( 'dry run — would have been %action%', 'lean-antispam' ),
			'lists.menu'                                => \__( 'Lists', 'lean-antispam' ),
			'lists.title'                               => \__( 'Your own allow and deny lists', 'lean-antispam' ),
			'lists.what'                                => \__( 'Patterns you write yourself, checked before the heuristics: an allow match is never scored again, a deny match blocks on its own. Use * for any run of characters and ? for one.', 'lean-antispam' ),
			// translators: %used% is how many patterns are stored.
			'lists.capacity'                            => \__( '%used% patterns stored.', 'lean-antispam' ),
			// translators: %used% is how many patterns are stored, %limit% how many the plan allows.
			'lists.capacity.limited'                    => \__( '%used% of %limit% patterns stored.', 'lean-antispam' ),
			'lists.col.list'                            => \__( 'List', 'lean-antispam' ),
			'lists.col.kind'                            => \__( 'Matches', 'lean-antispam' ),
			'lists.col.pattern'                         => \__( 'Pattern', 'lean-antispam' ),
			'lists.col.remove'                          => \__( 'Remove', 'lean-antispam' ),
			'lists.deny'                                => \__( 'Deny (block)', 'lean-antispam' ),
			'lists.allow'                               => \__( 'Allow (never touch)', 'lean-antispam' ),
			'lists.kind.email'                          => \__( 'Email address', 'lean-antispam' ),
			'lists.kind.domain'                         => \__( 'Email domain', 'lean-antispam' ),
			'lists.kind.ip'                             => \__( 'IP address', 'lean-antispam' ),
			'lists.kind.user_agent'                     => \__( 'User agent', 'lean-antispam' ),
			'lists.add.heading'                         => \__( 'Add a pattern', 'lean-antispam' ),
			'lists.add'                                 => \__( 'Add', 'lean-antispam' ),
			'lists.import.heading'                      => \__( 'Import CSV', 'lean-antispam' ),
			'lists.import.what'                         => \__( 'One entry per line: list,kind,pattern — for example deny,email,*@spam.example. Lines starting with # are ignored, and an entry that already exists is skipped.', 'lean-antispam' ),
			'lists.import'                              => \__( 'Import', 'lean-antispam' ),
			'lists.empty'                               => \__( 'No patterns yet.', 'lean-antispam' ),
			'lists.added'                               => \__( 'Pattern added.', 'lean-antispam' ),
			'lists.removed'                             => \__( 'Pattern removed.', 'lean-antispam' ),
			'lists.skipped'                             => \__( 'Nothing was changed: the pattern was invalid or already in the list.', 'lean-antispam' ),
			'lists.imported'                            => \__( 'Import finished.', 'lean-antispam' ),
			'lists.over'                                => \__( 'The list is full for this plan. Nothing was lost; remove a pattern or move to a plan without a limit.', 'lean-antispam' ),
			// The comments list's paid half (ADR-244): the badge and the one way back from it.
			'comments.verified'                         => \__( 'Verified locally', 'lean-antispam' ),
			'comments.undo_ban'                         => \__( 'Undo and block author', 'lean-antispam' ),
			'lists.forbidden'                           => \__( 'You are not allowed to change these lists.', 'lean-antispam' ),
			'lists.locked'                              => \__( 'Your own allow and deny lists are part of the paid plans. Nothing was changed.', 'lean-antispam' ),
			'log.menu'                                  => \__( 'Log', 'lean-antispam' ),
			'log.title'                                 => \__( 'Decision log', 'lean-antispam' ),
			'log.what'                                  => \__( 'Every submission with its score and the reasons behind the chosen action. Subjects are stored as salted hashes — no comment text, email address or IP is kept.', 'lean-antispam' ),
			'log.empty'                                 => \__( 'No decisions recorded yet.', 'lean-antispam' ),
			'log.col.when'                              => \__( 'When', 'lean-antispam' ),
			'log.col.kind'                              => \__( 'Entry point', 'lean-antispam' ),
			'log.col.action'                            => \__( 'Action', 'lean-antispam' ),
			'log.col.score'                             => \__( 'Score', 'lean-antispam' ),
			'log.col.reasons'                           => \__( 'Reasons', 'lean-antispam' ),
			'reason.honeypot'                           => \__( 'Hidden honeypot field was filled in', 'lean-antispam' ),
			'reason.too_fast'                           => \__( 'Submitted too quickly', 'lean-antispam' ),
			'reason.disposable_email'                   => \__( 'Disposable email address', 'lean-antispam' ),
			'reason.email_domain_missing'               => \__( 'Email address has no domain', 'lean-antispam' ),
			'reason.role_mailbox'                       => \__( 'Role address such as info@ or admin@', 'lean-antispam' ),
			'reason.tor_exit'                           => \__( 'Sent through the Tor network', 'lean-antispam' ),
			'reason.datacenter_asn'                     => \__( 'Sent from a datacenter network', 'lean-antispam' ),
			'reason.rate_limited'                       => \__( 'Too many submissions in a short time', 'lean-antispam' ),
			'reason.keyword_score'                      => \__( 'Matching spam keywords', 'lean-antispam' ),
			'reason.custom_list'                        => \__( 'Matches your own deny list', 'lean-antispam' ),
			'reason.order_scoring'                      => \__( 'Order scoring', 'lean-antispam' ),
			'reason.reputation'                         => \__( 'Poor sender reputation', 'lean-antispam' ),
			'reason.suppressed'                         => \__( 'Sender is on your allow list', 'lean-antispam' ),
			'reason.provider_degraded'                  => \__( 'The remote service was unavailable', 'lean-antispam' ),
			'reason.budget_exceeded'                    => \__( 'Remote lookup budget used up', 'lean-antispam' ),
			'reason.not_suppressed'                     => \__( 'Sender is not on your allow list', 'lean-antispam' ),
			'reason.repeat_offender'                    => \__( 'Same sender was blocked before', 'lean-antispam' ),
			'reason.campaign_hash'                      => \__( 'Same text as a previous spam wave', 'lean-antispam' ),
			'reason.trusted_user'                       => \__( 'Trusted moderator', 'lean-antispam' ),
			'reason.trusted_author'                     => \__( 'Trusted author', 'lean-antispam' ),
			'reason.early_flood'                        => \__( 'Too many requests from this address', 'lean-antispam' ),
			'reason.early_listed'                       => \__( 'Address is on a deny list', 'lean-antispam' ),
			'reason.early_owner_rule'                   => \__( 'Site owner rule', 'lean-antispam' ),
			'kind.comment'                              => \__( 'Comment', 'lean-antispam' ),
			'kind.registration'                         => \__( 'Registration', 'lean-antispam' ),
			'kind.checkout'                             => \__( 'Checkout', 'lean-antispam' ),
			'kind.contact_form'                         => \__( 'Contact form', 'lean-antispam' ),
			'kind.api'                                  => \__( 'API', 'lean-antispam' ),
			'kind.user'                                 => \__( 'User', 'lean-antispam' ),
			'kind.order'                                => \__( 'Order', 'lean-antispam' ),
			'log.col.allow'                             => \__( 'Allow list', 'lean-antispam' ),
			'log.suppress'                              => \__( 'Never touch this client', 'lean-antispam' ),
			// Paging of the admin tables (Admin\Pager): links only, no JavaScript.
			'pager.label'                               => \__( 'Table pages', 'lean-antispam' ),
			// translators: %total% rows in the whole table.
			'pager.rows'                                => \__( '%total% rows', 'lean-antispam' ),
			// translators: %current% is the page being read, %pages% the number of pages.
			'pager.page'                                => \__( 'Page %current% of %pages%', 'lean-antispam' ),
			'pager.previous'                            => \__( 'Previous', 'lean-antispam' ),
			'pager.next'                                => \__( 'Next', 'lean-antispam' ),
			'log.suppress.what'                         => \__( 'One click adds the hashed subject to the allow list, so it is never scored again.', 'lean-antispam' ),
			'log.suppressed'                            => \__( 'Client added to the allow list.', 'lean-antispam' ),
			'log.analytics.heading'                     => \__( 'What the log adds up to', 'lean-antispam' ),
			// translators: %days% is how many days the log covers.
			'log.analytics.what'                        => \__( 'Aggregates over the last %days% days: no extra storage, the same decisions counted a second way.', 'lean-antispam' ),
			'log.analytics.actions'                     => \__( 'Actions', 'lean-antispam' ),
			'log.analytics.reasons'                     => \__( 'Top reasons', 'lean-antispam' ),
			'log.analytics.daily'                       => \__( 'Per day', 'lean-antispam' ),
			'log.analytics.empty'                       => \__( 'Nothing recorded in this period.', 'lean-antispam' ),
			'suppress.forbidden'                        => \__( 'You are not allowed to change the allow list.', 'lean-antispam' ),
			'suppress.locked'                           => \__( 'The one-click allow list is part of the suppression workflow plan. Nothing was changed.', 'lean-antispam' ),
			'settings.export.heading'                   => \__( 'Decision log export', 'lean-antispam' ),
			'settings.export'                           => \__( 'Download the decision log (CSV)', 'lean-antispam' ),
			'settings.export.hint'                      => \__( 'Timestamps, entry points, actions, scores, reasons and hashed subjects — never comment text, email addresses or IP addresses.', 'lean-antispam' ),
			'settings.dataset_updates'                  => \__( 'Download fresher spam lists when they are published', 'lean-antispam' ),
			'settings.dataset_updates.what'             => \__( 'Opt-in: the site fetches the published list and sends nothing but the plugin version. Every file is checked against its published sha256 before it replaces the bundled one, and a failed check keeps the list you already have.', 'lean-antispam' ),
			'settings.license.heading'                  => \__( 'Plan and licence', 'lean-antispam' ),
			'settings.license.what'                     => \__( 'A licence key unlocks optional extras. It is verified on this site — nothing is sent anywhere, and spam protection works without a key.', 'lean-antispam' ),
			'settings.license.key'                      => \__( 'Licence key', 'lean-antispam' ),
			'settings.license.none'                     => \__( 'No licence installed — the Free plan.', 'lean-antispam' ),
			// translators: %label% is the plan badge, e.g. "Pro · Solo until 2027-01-31".
			'settings.license.verdict.ok'               => \__( 'Key accepted: %label%', 'lean-antispam' ),
			'settings.license.verdict.unsigned'         => \__( 'The key is not signed by this package (license-key.pub differs)', 'lean-antispam' ),
			'settings.license.verdict.revoked'          => \__( 'The key was revoked or reissued', 'lean-antispam' ),
			'settings.license.save'                     => \__( 'Save key', 'lean-antispam' ),
			'settings.license.remove'                   => \__( 'Remove key', 'lean-antispam' ),
			'settings.license.remove.what'              => \__( 'Removes the key from this site only: the site goes back to the Free plan and spam protection is unchanged. The key in your purchase email still works, and this does not cancel your subscription.', 'lean-antispam' ),
			'settings.license.removed'                  => \__( 'The key was removed from this site. You are on the Free plan; spam protection is unchanged.', 'lean-antispam' ),
			'plan.badge.free'                           => \__( 'Free plan', 'lean-antispam' ),
			// translators: %days% is how many days the trial has left.
			'plan.badge.trial'                          => \__( 'Trial · %days% days left', 'lean-antispam' ),
			// translators: %plan% is the plan name (Solo, Studio, Agency).
			'plan.badge.paid'                           => \__( 'Pro · %plan%', 'lean-antispam' ),
			// translators: %plan% is the plan name, %date% the expiry date (YYYY-MM-DD).
			'plan.badge.paid_until'                     => \__( 'Pro · %plan% until %date%', 'lean-antispam' ),
			// translators: %plan% is the plan name (Solo, Studio, Agency).
			'plan.badge.expired'                        => \__( 'Pro · %plan% expired', 'lean-antispam' ),
			// translators: %plan% is the plan name, %date% the date the licence ended (YYYY-MM-DD).
			'plan.badge.expired_on'                     => \__( 'Pro · %plan% expired on %date%', 'lean-antispam' ),
			'plan.badge.revoked'                        => \__( 'Licence revoked', 'lean-antispam' ),
			'plan.badge.invalid'                        => \__( 'Licence not valid', 'lean-antispam' ),
			'status.plan'                               => \__( 'Plan', 'lean-antispam' ),
			'status.plan.link'                          => \__( 'Manage plan', 'lean-antispam' ),
			'settings.license.invalid'                  => \__( 'That key is not valid. Check that you pasted all of it; the previous key, if any, was kept.', 'lean-antispam' ),
			'settings.license.broken'                   => \__( "The stored licence key does not match this build's public key, so it cannot be verified. Paste a fresh key from your purchase email. Extras are off; spam protection is unchanged.", 'lean-antispam' ),
			'settings.license.tampered'                 => \__( 'The licence public key on this site is not the one this build was published with, so no key can be checked. Reinstall the plugin from the official archive.', 'lean-antispam' ),
			'settings.license.active'                   => \__( 'Active: %plan% plan.', 'lean-antispam' ),
			// translators: %plan% is the plan name (Solo, Studio, Agency); %days% is how many days the trial has left.
			'settings.license.trial'                    => \__( 'Trial: %plan% plan, %days% days left.', 'lean-antispam' ),
			'settings.license.trial_over'               => \__( 'The 14-day trial has ended — the Free plan. Spam protection is unchanged.', 'lean-antispam' ),
			'settings.license.start_trial'              => \__( 'Start the 14-day trial (no card, every extra included)', 'lean-antispam' ),
			'settings.license.expired'                  => \__( 'Expired: the %plan% plan is no longer active. Extras are off, spam protection is unchanged.', 'lean-antispam' ),
			// translators: %plan% is the plan name, %date% the expiry date (YYYY-MM-DD), %left% how many days are left.
			'settings.license.active_until'             => \__( 'Active: %plan% plan until %date% (%left% days left).', 'lean-antispam' ),
			// translators: %remaining% is how many sites of the budget are not used yet, %sites% how many the licence covers.
			'settings.license.sites_used'               => \__( 'Sites: %used% of %limit%.', 'lean-antispam' ),
			// translators: %plan% is the plan name, %date% the date the licence ended (YYYY-MM-DD).
			'settings.license.expired_on'               => \__( 'Expired: the %plan% plan ended on %date%. Extras are off, spam protection is unchanged.', 'lean-antispam' ),
			// translators: %plan% is the plan name, %date% the expiry date (YYYY-MM-DD), %left% how many days are left.
			'notice.license.expiring'                   => \__( 'Your %plan% licence expires on %date% — %left% days left.', 'lean-antispam' ),
			// translators: %lapsed% is the day the plan ended, %purge% the day the older rows are deleted (YYYY-MM-DD).
			'notice.lapse.export'                       => \__( 'Your paid plan ended on %lapsed%. Records older than 30 days will be deleted on %purge%.', 'lean-antispam' ),
			'notice.lapse.download'                     => \__( 'Download the CSV now', 'lean-antispam' ),
			'settings.license.expiry_email'             => \__( 'Email me before the licence expires (14 and 2 days before)', 'lean-antispam' ),
			'settings.license.expiry_email.what'        => \__( 'Opt-in: the reminder is sent by this site to its administration address. Nothing is sent to the vendor.', 'lean-antispam' ),
			'settings.license.email_dead'               => \__( 'The reminder email could not be sent from this site (no sending address or the mailer refused). The notice on this screen still appears.', 'lean-antispam' ),
			// translators: %plan% is the plan name (Solo, Studio, Agency); %days% is how many days the licence has left.
			'email.license_expiry.subject'              => \__( 'Your %plan% licence expires in %days% days', 'lean-antispam' ),
			// translators: %plan% is the plan name, %date% the expiry date (YYYY-MM-DD), %left% how many days are left.
			'email.license_expiry.body'                 => \__( "Hello,\n\nThe %plan% licence on this site expires on %date% — %left% days left.\n\nAfter that date the paid extras switch off. Spam protection keeps working exactly as it does now.\n\nThis reminder was sent by your own site because the box is ticked in Settings → Lean-AntiSpam.", 'lean-antispam' ),
			'settings.license.revoked'                  => \__( 'This key was refunded or revoked. Extras are off, spam protection is unchanged. If you bought it again, paste the new key.', 'lean-antispam' ),
			'license.state.revoked'                     => \__( 'The licence key on this site was refunded or revoked. Paid extras are off and spam protection keeps working. Paste a new key if you bought one again.', 'lean-antispam' ),
			'license.state.trial_over'                  => \__( 'The 14-day trial has ended. Paid extras are off; spam protection and the decision log are unchanged.', 'lean-antispam' ),
			'license.state.plan_lost'                   => \__( 'This site no longer has a paid plan: the extras that came with it are off. Spam protection is unchanged.', 'lean-antispam' ),
			'settings.license.priority'                 => \__( 'Dataset refresh: %recurrence%.', 'lean-antispam' ),
			// translators: %used% is how many sites this install can see, %limit% how many the licence covers.
			'settings.license.sites_over'               => \__( 'Sites: %used% of %limit% — this network is over the licence budget. Extras stay on; nothing was switched off, because only the vendor can count your other installs.', 'lean-antispam' ),
			'settings.telemetry.counts'                 => \__( 'Recorded so far', 'lean-antispam' ),
			'settings.telemetry.empty'                  => \__( 'Nothing recorded yet.', 'lean-antispam' ),
			'settings.save'                             => \__( 'Save changes', 'lean-antispam' ),
			'settings.forbidden'                        => \__( 'You are not allowed to change these settings.', 'lean-antispam' ),
			'guard.blocked'                             => \__( 'Your submission was blocked as spam.', 'lean-antispam' ),
			'guard.checkout_blocked'                    => \__( 'We could not verify this order. Please try again or contact us.', 'lean-antispam' ),
			'rest.forbidden'                            => \__( 'You are not allowed to do that.', 'lean-antispam' ),
			'rest.invalid_email'                        => \__( 'That email address is not valid.', 'lean-antispam' ),
			'rest.rate_limited'                         => \__( 'Too many requests. Please try again in a minute.', 'lean-antispam' ),
			'login.throttled'                           => \__( 'Too many login attempts from your address. Please wait a few minutes and try again.', 'lean-antispam' ),
			// translators: %score% is the risk score of the order.
			'order.held'                                => \__( 'Held for review by Lean-AntiSpam: score %score%. The reasons are in the decision log; approve or cancel the order as usual.', 'lean-antispam' ),
			'export.forbidden'                          => \__( 'You are not allowed to download the decision log.', 'lean-antispam' ),
			'export.locked'                             => \__( 'The CSV export is part of the extended retention plan. Nothing was lost: the log is still kept for the days shown on this screen.', 'lean-antispam' ),
			'history.title'                             => \__( 'Existing spam', 'lean-antispam' ),
			'history.menu'                              => \__( 'Cleanup', 'lean-antispam' ),
			'history.intro'                             => \__( 'Check what was on this site before the plugin was installed. Nothing is changed here: this screen only lists what looks like spam and why.', 'lean-antispam' ),
			// translators: %scanned% rows read so far.
			'history.progress'                          => \__( 'Scanned %scanned%.', 'lean-antispam' ),
			// translators: %total% is a rough count of rows in this history.
			'history.total'                             => \__( 'About %total% rows in this history.', 'lean-antispam' ),
			// translators: %blocked% how many rows look like spam.
			'history.blocked'                           => \__( '%blocked% look like spam.', 'lean-antispam' ),
			'history.scan'                              => \__( 'Scan the next 100', 'lean-antispam' ),
			'history.restart'                           => \__( 'Start over', 'lean-antispam' ),
			'history.empty'                             => \__( 'Nothing scanned yet. Press the button above to read the first hundred rows.', 'lean-antispam' ),
			'history.col.object'                        => \__( 'Object', 'lean-antispam' ),
			'history.col.kind'                          => \__( 'Kind', 'lean-antispam' ),
			'history.col.action'                        => \__( 'Action', 'lean-antispam' ),
			'history.col.score'                         => \__( 'Score', 'lean-antispam' ),
			'history.col.reasons'                       => \__( 'Reasons', 'lean-antispam' ),
			'cleanup.title'                             => \__( 'Clean up what the scan found', 'lean-antispam' ),
			// translators: %count% rows waiting for a decision.
			'cleanup.waiting'                           => \__( '%count% rows are waiting for a decision.', 'lean-antispam' ),
			'cleanup.note'                              => \__( 'Spam and trash are reversible: spam can be undone from the comments screen, trash waits in the WordPress trash. Delete is permanent.', 'lean-antispam' ),
			'cleanup.spam.undo'                         => \__( 'Mark as spam is reversible: the comment can be approved again in Comments.', 'lean-antispam' ),
			// translators: %days% is how long WordPress keeps a trashed comment.
			'cleanup.trash.undo'                        => \__( 'Move to trash is reversible until WordPress empties the trash (%days% days).', 'lean-antispam' ),
			// translators: %count% rows will be deleted for good.
			'cleanup.delete.undo'                       => \__( 'Delete permanently cannot be undone: %count% rows are deleted for good.', 'lean-antispam' ),
			'cleanup.spam'                              => \__( 'Mark as spam', 'lean-antispam' ),
			'cleanup.trash'                             => \__( 'Move to trash', 'lean-antispam' ),
			'cleanup.delete'                            => \__( 'Delete permanently', 'lean-antispam' ),
			'cleanup.locked'                            => \__( 'Bulk cleanup is part of the Solo, Studio and Agency plans. Nothing was changed.', 'lean-antispam' ),
			'cleanup.expired_scan'                      => \__( 'That scan result has expired. Run the scan again to clean up what it found.', 'lean-antispam' ),
			// translators: %count% rows changed by the cleanup.
			'cleanup.done'                              => \__( 'Cleanup finished: %count% rows changed.', 'lean-antispam' ),
			'status.now.title'                          => \__( 'Now', 'lean-antispam' ),
			'status.now.protect'                        => \__( 'Protection', 'lean-antispam' ),
			'status.now.protect.on'                     => \__( 'Working', 'lean-antispam' ),
			'status.now.protect.observe'                => \__( 'Observing only (nothing is blocked)', 'lean-antispam' ),
			'status.now.protect.waiting'                => \__( 'Waiting for the first decision', 'lean-antispam' ),
			'status.now.last'                           => \__( 'Last decision', 'lean-antispam' ),
			'status.now.none'                           => \__( 'No decision yet', 'lean-antispam' ),
			'status.action.allow'                       => \__( 'Allowed', 'lean-antispam' ),
			'status.action.review'                      => \__( 'Held for review', 'lean-antispam' ),
			'status.action.block'                       => \__( 'Blocked', 'lean-antispam' ),
			'status.action.challenge'                   => \__( 'Challenged', 'lean-antispam' ),
			// translators: %days% is the window the counters cover.
			'status.w30.title'                          => \__( 'In the last %days% days', 'lean-antispam' ),
			'status.w30.early_bots'                     => \__( 'Bots refused before the page was built', 'lean-antispam' ),
			'status.w30.blocked'                        => \__( 'Submissions refused', 'lean-antispam' ),
			'status.w30.review'                         => \__( 'Held for manual review', 'lean-antispam' ),
			'status.w30.fallback'                       => \__( 'Passed to the fallback plan', 'lean-antispam' ),
			// translators: %days% is the window the counters cover.
			'status.w30.source'                         => \__( 'The first row comes from blocking before the page loads; the rest come from the decision log. Window: %days% days.', 'lean-antispam' ),
			'status.details'                            => \__( 'Technical details', 'lean-antispam' ),
			'status.plugin_version'                     => \__( 'Plugin version', 'lean-antispam' ),
			'status.schema_version'                     => \__( 'Database schema', 'lean-antispam' ),
			'status.datasets'                           => \__( 'Dataset files', 'lean-antispam' ),
			'status.mode'                               => \__( 'Mode', 'lean-antispam' ),
			'status.enforce'                            => \__( 'Enforce', 'lean-antispam' ),
			'status.observe'                            => \__( 'Observe only (dry run)', 'lean-antispam' ),
			'status.fail_mode'                          => \__( 'On provider failure', 'lean-antispam' ),
			'status.fail_mode.open'                     => \__( 'Let submissions through (recommended)', 'lean-antispam' ),
			'status.fail_mode.closed'                   => \__( 'Hold submissions for review', 'lean-antispam' ),
			'status.counting'                           => \__( 'Counting', 'lean-antispam' ),
			'status.counting.exact'                     => \__( 'Exact: every request is counted (this host has an object cache).', 'lean-antispam' ),
			'status.counting.sampled'                   => \__( 'Sampled: this host has no object cache, so the counters are estimates.', 'lean-antispam' ),
			// translators: %window% is the effective window, %ceiling% the plan's ceiling, %pro% the paid ceiling.
			'status.retention_line'                     => \__( 'Log kept for %window% days (plan ceiling %ceiling% days; Pro keeps %pro%).', 'lean-antispam' ),
			'upgrade.title'                             => \__( "Keep this site's history for a year", 'lean-antispam' ),
			// translators: %count% is how many submissions the site refused in the last 30 days.
			'upgrade.what'                              => \__( 'Lean-AntiSpam refused %count% submissions on this site in the last 30 days and keeps the reasons for 30 days. The paid add-on keeps them for a year, exports them as CSV, adds your own allow and deny lists, proof-of-work challenges and order scoring for WooCommerce.', 'lean-antispam' ),
			'upgrade.link'                              => \__( 'See what the add-on includes', 'lean-antispam' ),
			'upgrade.dismiss'                           => \__( 'Do not show this again', 'lean-antispam' ),
			// The add-on prints this itself, without the free plugin's classes, when the free plugin is
			// absent — the key is here so extraction still finds the string (docs/PAID-NOTICES.md G4).
			'pro.missing_free'                          => \__( 'Lean-AntiSpam Pro needs the free Lean-AntiSpam plugin: install and activate it to use your licence.', 'lean-antispam' ),
			// Card headings on the settings screen (ADR-243): the four questions the form answers.
			'settings.group.defense'                    => \__( 'Protection', 'lean-antispam' ),
			'settings.group.early'                      => \__( 'Blocking before the page loads', 'lean-antispam' ),
			'settings.group.data'                       => \__( 'Data & privacy', 'lean-antispam' ),
			// The fifth card and the nav over the cards (docs/WP-UI-PLAN.md U4).
			'settings.group.external'                   => \__( 'External services', 'lean-antispam' ),
			'settings.tabs'                             => \__( 'Settings sections', 'lean-antispam' ),
			// translators: %at_challenge%, %at_review% and %at_block% are score thresholds between 0 and 100.
			'settings.threshold.ladder'                 => \__( 'Score 0 to 100: %at_block% and above blocks, %at_challenge% and above asks for a challenge, %at_review% and above holds for review.', 'lean-antispam' ),
			// translators: %ceiling% is a number of days, %next% is the date and time of the next purge.
			'settings.retention_ceiling'                => \__( 'Kept for up to %ceiling% days. Next purge: %next%.', 'lean-antispam' ),
			'settings.telemetry.what_short'             => \__( 'What is counted, and by whom', 'lean-antispam' ),
			'settings.license.saved'                    => \__( 'Your plan settings were saved.', 'lean-antispam' ),
			'plan.chip'                                 => \__( 'Pro', 'lean-antispam' ),
			// The Status screen (docs/WP-UI-PLAN.md U5).
			'statuspage.title'                          => \__( 'Status', 'lean-antispam' ),
			'statuspage.menu'                           => \__( 'Status', 'lean-antispam' ),
			'statuspage.what'                           => \__( 'What this site is doing right now, and what is stored here.', 'lean-antispam' ),
			'statuspage.tabs'                           => \__( 'Status sections', 'lean-antispam' ),
			'statuspage.tab.state'                      => \__( 'State', 'lean-antispam' ),
			'statuspage.tab.data'                       => \__( 'Data', 'lean-antispam' ),
			'statuspage.recent.title'                   => \__( 'Last 20 decisions', 'lean-antispam' ),
			'statuspage.recent.link'                    => \__( 'All decisions', 'lean-antispam' ),
			'statuspage.tips.title'                     => \__( 'What to do if…', 'lean-antispam' ),
			// translators: %count% is how many submissions were not refused because observe mode is on.
			'statuspage.tip.dry_run'                    => \__( 'Observe mode is on: %count% submissions would have been refused. Turn it off on the Protection card.', 'lean-antispam' ),
			'statuspage.tip.ok'                         => \__( 'Nothing needs doing right now.', 'lean-antispam' ),
			'statuspage.tip.link'                       => \__( 'Open the Protection settings', 'lean-antispam' ),
			'statuspage.data.title'                     => \__( 'What is stored on this site', 'lean-antispam' ),
			// translators: %rows% is a row count, %days% a number of days, %next% is the date and time of the next purge.
			'statuspage.data.log'                       => \__( 'Decision log: %rows% rows, kept for %days% days; next purge %next%.', 'lean-antispam' ),
			// translators: %count% is how many rows are stored.
			'statuspage.data.suppressions'              => \__( 'Suppressions: %count%.', 'lean-antispam' ),
			// translators: %count% is how many rows are stored.
			'statuspage.data.candidates'                => \__( 'History scan candidates: %count%.', 'lean-antispam' ),
			// translators: %count% is how many patterns are stored.
			'statuspage.data.lists'                     => \__( 'Custom list patterns: %count%.', 'lean-antispam' ),
			// translators: %count% is how many dataset files ship with this build.
			'statuspage.data.datasets'                  => \__( 'Dataset files: %count%.', 'lean-antispam' ),
			// translators: %state% is either on or off.
			'statuspage.data.telemetry'                 => \__( 'Usage counters: %state%.', 'lean-antispam' ),
			'statuspage.data.on'                        => \__( 'on', 'lean-antispam' ),
			'statuspage.data.off'                       => \__( 'off', 'lean-antispam' ),
			'statuspage.data.rollback.title'            => \__( 'Dataset versions you can restore', 'lean-antispam' ),
			'statuspage.data.rollback'                  => \__( 'Restore the previous version', 'lean-antispam' ),
			'statuspage.data.rolled_back'               => \__( 'The previous dataset version has been restored.', 'lean-antispam' ),
			'statuspage.data.rollback_failed'           => \__( 'The previous dataset version could not be restored.', 'lean-antispam' ),
			'statuspage.data.deleted'                   => \__( 'All data stored by Lean-AntiSpam on this site has been deleted.', 'lean-antispam' ),
			'statuspage.data.delete.title'              => \__( 'Delete everything', 'lean-antispam' ),
			'statuspage.data.delete.what'               => \__( 'Deleting removes the log, suppressions, scan candidates, custom lists and dataset history. Only your own backup can bring that back — download a backup first.', 'lean-antispam' ),
			'statuspage.data.delete'                    => \__( 'Delete all data now', 'lean-antispam' ),
			'statuspage.data.delete.confirm'            => \__( 'This cannot be undone. Delete every row this plugin stored on this site?', 'lean-antispam' ),
			'statuspage.data.backup.title'              => \__( 'Backup and restore', 'lean-antispam' ),
			'statuspage.data.backup.what'               => \__( 'One JSON file with everything this plugin stores on this site: the settings, the decision log, suppressions, scan candidates and your own lists. Licence keys and API keys are never written to the file.', 'lean-antispam' ),
			'statuspage.data.backup.export'             => \__( 'Download the backup (JSON)', 'lean-antispam' ),
			'statuspage.data.backup.export.pre'         => \__( 'Download the copy saved before the last restore', 'lean-antispam' ),
			'statuspage.data.backup.restore'            => \__( 'Restore from a backup', 'lean-antispam' ),
			'statuspage.data.backup.restore.what'       => \__( 'Replaces the settings and tables with what the file holds. The current state is saved first, so the restore can be undone from this card.', 'lean-antispam' ),
			'statuspage.data.backup.file'               => \__( 'Backup file (JSON)', 'lean-antispam' ),
			'statuspage.data.backup.locked'             => \__( 'Backups are part of the paid plans: the file holds the log and the settings of a site that keeps them longer than 30 days.', 'lean-antispam' ),
			// translators: %rows% table rows and %options% settings written back from the file.
			'statuspage.data.restored'                  => \__( 'Backup restored: %rows% rows and %options% settings.', 'lean-antispam' ),
			// translators: %reason% says why the file was refused.
			'statuspage.data.restore_failed'            => \__( 'The backup was not restored: %reason%.', 'lean-antispam' ),
			'statuspage.data.restore.invalid'           => \__( 'it is not a Lean-AntiSpam backup file', 'lean-antispam' ),
			'statuspage.data.restore.version'           => \__( 'it was written by a newer version of the plugin', 'lean-antispam' ),
			'statuspage.data.restore.upload'            => \__( 'the file was not uploaded', 'lean-antispam' ),
			'statuspage.data.restore.pre_missing'       => \__( 'There is no copy from before a restore.', 'lean-antispam' ),
			'statuspage.data.restored.truncated'        => \__( 'Some tables were cut when the backup was written, so the oldest rows are not in the file.', 'lean-antispam' ),
			// The Plan screen (docs/WP-UI-PLAN.md U5).
			'planpage.title'                            => \__( 'Your plan', 'lean-antispam' ),
			'planpage.menu'                             => \__( 'Plan', 'lean-antispam' ),
			'planpage.what'                             => \__( 'The licence key, your plan, and what each plan includes.', 'lean-antispam' ),
			'planpage.matrix.title'                     => \__( 'What each plan includes', 'lean-antispam' ),
			'planpage.matrix.feature'                   => \__( 'Feature', 'lean-antispam' ),
			// translators: %plan% is the name of the plan this site is on.
			'planpage.current'                          => \__( 'This site: %plan%.', 'lean-antispam' ),
			'planpage.buy'                              => \__( 'Buy or renew', 'lean-antispam' ),
			'planpage.feature.custom_lists'             => \__( 'Custom allow and deny lists', 'lean-antispam' ),
			'planpage.feature.log_analytics'            => \__( 'Log summary and analytics', 'lean-antispam' ),
			'planpage.feature.pow_challenge'            => \__( 'Proof-of-work challenge', 'lean-antispam' ),
			'planpage.feature.woo_order_scoring'        => \__( 'WooCommerce order scoring', 'lean-antispam' ),
			'planpage.feature.log_retention_extended'   => \__( 'Log kept for 365 days and CSV export', 'lean-antispam' ),
			'planpage.feature.suppression_workflow'     => \__( 'Suppression workflow', 'lean-antispam' ),
			'planpage.feature.priority_dataset_refresh' => \__( 'Hourly dataset refresh', 'lean-antispam' ),
			'planpage.feature.repeat_offender_ledger'   => \__( 'Repeat-offender ledger', 'lean-antispam' ),
			'planpage.feature.content_hash_blocklist'   => \__( 'Content hash blocklist', 'lean-antispam' ),
			'planpage.feature.policy_export_import'     => \__( 'Policy as a file: export and import', 'lean-antispam' ),
			'planpage.feature.bulk_cleanup'             => \__( 'Bulk cleanup of old comments', 'lean-antispam' ),
			'planpage.feature.email_audit'              => \__( 'Email audit', 'lean-antispam' ),
			'planpage.feature.early_tuning'             => \__( 'Rules for blocking before the page loads', 'lean-antispam' ),
			'planpage.feature.trusted_author_badge'     => \__( 'Trusted author badge and undo', 'lean-antispam' ),
			// What a row of the matrix actually gives (docs/PLAN-FEATURE-EXPLAIN.md). A label alone says
			// nothing to the admin who has never bought a plan, and this screen is the only list of the
			// paid capabilities there is.
			// translators: %feature% is the name of the feature the explanation belongs to.
			'planpage.about.open'                       => \__( 'What does it give me: %feature%', 'lean-antispam' ),
			'planpage.about.custom_lists'               => \__( 'Your own allow and deny lists: emails, domains, IP addresses, user agents and wildcards, with CSV import. A match is settled before any detector runs — up to 500 entries on Solo, no cap on Studio and Agency.', 'lean-antispam' ),
			'planpage.about.log_analytics'              => \__( 'A summary above the decision log: the most frequent reasons and detectors, and a daily trend, counted from the rows the plugin already writes. No new table, nothing leaves the site.', 'lean-antispam' ),
			'planpage.about.pow_challenge'              => \__( 'Instead of blocking a suspicious submission, the browser solves a small puzzle: the visitor notices nothing, while a spam script pays processor time for every attempt. Works with no Google and no network call.', 'lean-antispam' ),
			'planpage.about.woo_order_scoring'          => \__( 'Orders are scored on the same signals — velocity, a one-off email address, a first order over 500 — and a suspicious one is put on hold, never failed, so a real customer does not lose the order.', 'lean-antispam' ),
			'planpage.about.log_retention_extended'     => \__( 'The decision log is kept for 365 days instead of 30, and the whole year can be exported as CSV. Same table, a longer retention ceiling.', 'lean-antispam' ),
			'planpage.about.suppression_workflow'       => \__( 'One click in the decision log adds the sender to a suppression list, and the plugin never decides about them again — the address stops reaching the detectors at all.', 'lean-antispam' ),
			'planpage.about.priority_dataset_refresh'   => \__( 'Datasets refresh hourly instead of daily, over the same opt-in channel. Nothing about the site is sent; the plugin just downloads a newer signed list more often.', 'lean-antispam' ),
			'planpage.about.repeat_offender_ledger'     => \__( 'A sender who keeps coming back is escalated: the third strike sends a submission to review, the fifth blocks it. Counted from the log the plugin already keeps.', 'lean-antispam' ),
			'planpage.about.content_hash_blocklist'     => \__( 'Texts of a campaign that has already been seen are blocked by a fingerprint of their content. The text itself is never stored, so no personal data is kept.', 'lean-antispam' ),
			'planpage.about.policy_export_import'       => \__( 'The whole policy — thresholds, lists and the rules for blocking before the page loads — as one JSON document: export it on one site, import it on the next with wp antispam policy, keep it in Git.', 'lean-antispam' ),
			'planpage.about.bulk_cleanup'               => \__( 'A scan over the comments already on the site shows what the plugin would have blocked, then removes it in batches of 100. Trash is an undo; deleting for good needs an explicit flag.', 'lean-antispam' ),
			'planpage.about.email_audit'                => \__( 'A walk over the addresses the site already has (users, subscribers, comments): how many sit on a dead domain and which domains are worst. Read-only — it deletes nothing.', 'lean-antispam' ),
			'planpage.about.early_tuning'               => \__( 'Rules for blocking before the page loads: per-route windows, your own CIDR rules, a crawler policy and a strict mode, in the same policy document that wp antispam policy moves between sites.', 'lean-antispam' ),
			'planpage.about.trusted_author_badge'       => \__( 'A badge in the comments list for a comment the plugin approved because the author is known, and one click to undo it and put the address on the deny list. The rule itself is free.', 'lean-antispam' ),
			'history.none'                              => \__( 'This scan found nothing that looks like spam.', 'lean-antispam' ),
			// Save and delete feedback without a page reload (docs/ADMIN-TOAST-PLAN.md, ADR-263).
			'toast.saved'                               => \__( 'Saved.', 'lean-antispam' ),
			'toast.deleted'                             => \__( 'Deleted.', 'lean-antispam' ),
			'toast.added'                               => \__( 'Added.', 'lean-antispam' ),
			'toast.imported'                            => \__( 'Imported.', 'lean-antispam' ),
			'toast.saved.plan'                          => \__( 'Plan saved.', 'lean-antispam' ),
			'toast.rolled'                              => \__( 'Dataset restored.', 'lean-antispam' ),
			// translators: %count% is the number of removed comments.
			'toast.cleaned'                             => \__( 'Cleanup finished: %count% removed.', 'lean-antispam' ),
			'toast.scanned'                             => \__( 'Scan finished.', 'lean-antispam' ),
			'toast.error'                               => \__( 'Something went wrong. Nothing was changed.', 'lean-antispam' ),
			'toast.saving'                              => \__( 'Saving…', 'lean-antispam' ),
			'toast.close'                               => \__( 'Dismiss', 'lean-antispam' ),
			'modal.delete.title'                        => \__( 'Delete permanently?', 'lean-antispam' ),
			'modal.delete.text'                         => \__( 'This cannot be undone.', 'lean-antispam' ),
			'modal.delete.ok'                           => \__( 'Delete', 'lean-antispam' ),
			'modal.cancel'                              => \__( 'Cancel', 'lean-antispam' ),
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
