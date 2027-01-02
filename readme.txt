=== Lean-AntiSpam ===
Contributors: masteritua
Tags: anti-spam, spam, comments, woocommerce, privacy
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Local-first spam protection: honeypots, timing, rate limits and bundled datasets. No cloud calls, no API key, no visitor data leaves the site.

== Description ==

Most anti-spam plugins send every submission to somebody else's server: your visitors' comments, names,
email addresses and IPs get scored in the cloud before you see them. This one does not.

Lean-AntiSpam scores submissions **on your own server** and never asks a third party for a verdict:

* **Honeypot fields** — invisible inputs that only bots fill in.
* **Timing check** — a form submitted faster than a human can type is suspicious; clock skew never blocks
  a visitor.
* **Disposable email domains** — a bundled list of 57 701 burner domains, refreshed from a hash-pinned
  manifest.
* **Tor exit nodes** — a bundled list of exit addresses, treated as a weak signal, not a verdict.
* **Text heuristics** — keywords (multilingual), link density, shouting and character flooding.
* **Rate limiting** — per address and action, so changing a user agent does not reset the limit.
* **Login throttling** — ten attempts from one address within ten minutes pause that address until the
  window ends; a successful login clears the count. On by default, switchable off for a team that
  shares one connection.

Scores add up to one of four actions: **allow**, **challenge**, **hold for review**, or **block**. Nothing
is blocked on a single weak signal, and every decision is logged so you can see why a submission was
stopped.

**Works with what you already run**

* WordPress comments, registration, login and lost-password forms.
* WooCommerce product reviews, customer registration and checkout (HPOS compatible).
* Pingbacks and trackbacks.
* Your own forms through the documented `antispam_judge` filter, if you need more.

**Fail-open by default**

If anything goes wrong — a dataset cannot be read, an optional provider times out — submissions pass and
the problem is logged. A broken anti-spam plugin must never lock people out of a shop.

= Why no cloud =

Three reasons, in the order they cost you money:

1. **Privacy.** A cloud scorer sees every submission on your site, which means personal data leaves your
   server for a service you cannot audit. That is a GDPR problem you inherit, not the vendor's.
2. **Latency and availability.** Every submission waits for somebody else's API. When that API is slow or
   down, so is your comment form.
3. **Cost.** Cloud scoring is priced per request; comment spam is not a per-request problem, it is a
   constant background noise. The heuristics and the datasets fit in a plugin, so they ship in one.

The optional reputation lookup is exactly that — optional. It only runs if *you* add your own API key,
and the plugin works fully offline without it.

One lookup is not a call home. To tell a dead email domain from a live one the plugin asks your
server's own DNS resolver for the domain's MX record — the domain only, never the address, cached
for a day, and with no third party in the middle. If the resolver is slow, unreachable or disabled,
the lookup produces no signal at all and the form behaves exactly as before.

Usage counters are opt-in and local. There is no endpoint and nothing is transmitted in this version;
the settings screen lists exactly what would be counted, and switching the option off deletes it.

Fresher spam lists are opt-in. When you switch the option on, this site fetches the published list from
a static server and sends **nothing but the plugin version** — no site URL, no key, no visitor data.
Every file is checked against its published SHA-256 before it replaces the bundled one; a failed check,
a timeout or a 500 keeps the list you already have. Free plans refresh daily, paid plans hourly. Leave
the option off and the plugin makes no request at all.

== Installation ==

1. Upload the plugin directory to `/wp-content/plugins/`, or install it from the plugin screen.
2. Activate the plugin through the *Plugins* screen.
3. Leave the thresholds alone for a week. The defaults are safe and the decision log tells you what would
   have happened.
4. Adjust thresholds under *Settings → Lean-AntiSpam* only if the log shows something you disagree with.

== Frequently Asked Questions =

= Can I fork this plugin? =

Yes — the code is GPLv2 or later, and forking is allowed. The **name**, the slug and the logo are not
covered by the GPL: a fork has to rename itself (see `TRADEMARK.md` in the plugin directory). Releases
from this project are signed; `release-key.pub` and `SHA256SUMS` let you check that the archive you
installed is the one the vendor built.


= Does it need an account or an API key? =

No. Everything works offline out of the box. There is no signup, no activation call and no external
request at all unless you configure one.

= What happens if the optional reputation service is unreachable? =

The plugin fails open: submissions pass, the degradation is logged, and no visitor sees an error. You can
switch to `fail_closed` in the settings if you prefer the opposite trade-off.

= Is it multisite compatible? =

Yes: tables and options are created per site and are removed on uninstall, including network activation.

= Will it block legitimate comments? =

The default thresholds let everything through unless several signals agree. With the challenge action an
unlucky visitor still gets to prove they are human instead of losing their comment. Check the decision log
first; it records the reason for every action.

= Will it lock my team out of the login screen? =

Only for ten minutes, and only after ten attempts from the same address. A successful login clears the
count immediately, so a typo costs nothing, and the switch under *Settings → Lean-AntiSpam* turns the
throttle off for a team that shares one connection.

= Does it store IP addresses or emails? =

No. Both are stored as salted HMAC hashes, and only the hash is used for rate limiting and suppression.
Personal data export and erasure are registered with the WordPress privacy tools.

= Does it delete anything when I uninstall it? =

Yes — tables, options and cron events are removed on uninstall. Datasets that shipped with the plugin are
deleted with the plugin directory.

= How do I guard my own form? =

Call the `antispam_judge` filter from your handler and act on the verdict:

```php
$verdict = apply_filters( 'antispam_judge', array(), $_POST, 'contact_form' );
// $verdict = [ 'action' => 'allow|challenge|review|block', 'score' => 0..100, 'reasons' => [...], 'blocked' => bool ]
if ( $verdict['blocked'] ) {
	return new WP_Error( 'spam', 'Blocked.' );
}
```

Fields read: `comment` (or `content`/`message`), `email`, and the trap fields the built-in forms use
(`antispam_hp`, `website_url_confirm`, `antispam_ts`). The kind is one of `comment`, `registration`,
`checkout`, `contact_form`, `api`; anything else falls back to `comment`. The same pipeline, thresholds,
allow list, rate limit and decision log apply, and a failure inside the plugin always answers `allow`.

= Where do I report a bug or a false positive? =

Open an issue with the decision log entry (timestamp, action, reasons) and your WordPress, PHP and plugin
versions. Never paste raw visitor data; the log entries are already hashed.

== Screenshots ==

1. Settings screen: fail mode, thresholds, allow-list and dataset status.
2. Decision log: every submission with its score and the reasons behind the chosen action.
3. Dataset status: bundled disposable-domain and Tor lists with their hash-pinned version.
4. Suppressions screen: email/address hashes held for review, with expiry and manual removal.
5. Privacy section: what the plugin stores, what it never stores, and the export/erase entry points.

= Translations =

The admin screens, the settings, the log and every refusal message ship in English, Ukrainian, German,
French, Spanish, Brazilian Portuguese, Dutch and Italian. Further languages arrive through
translate.wordpress.org once the plugin is in the directory; a `.po` file in `languages/` is all that is
needed, and `composer i18n:compile` builds the matching `.mo`.

== Changelog ==

= 1.2.0 =
* Dataset updates are now real: an opt-in channel fetches the published list from a static server,
  verifies its SHA-256 and swaps it in atomically (rollback copy kept). Off by default; daily on the
  Free plan, hourly with a licence; nothing but the plugin version leaves the site.
* Decision log: the retention window is now a setting (default 30 days), and paid plans may keep up to
  365 days and download the log as CSV. The export carries timestamps, entry points, actions, scores,
  reasons and hashed subjects — never comment text, email addresses or IP addresses.
* Agency plans can score orders after checkout and hold the risky ones: a disposable billing address,
  several orders from one address in a day, or a large first order. Held means `on-hold` — a
  conversation with the customer — never a failed order.
* Studio and above can turn the challenge tier into real proof-of-work: a submission that lands in the
  challenge band is published only when the visitor's browser solved a small SHA-256 puzzle. Nothing
  leaves the site, no third party is involved, and a script pays that cost per submission.
* Paid plans can keep their own allow and deny lists (Lean-AntiSpam → Lists): an email address, a
  domain, an IP address or a user agent, with `*` and `?` wildcards and CSV import. An allow match is
  never scored again; a deny match blocks on its own.
* There is now a decision-log screen (Lean-AntiSpam → Log): every submission with its score and
  the reasons behind the chosen action. Paid plans add one click per row to allow that hashed client
  for good, so a false positive never comes back.
* The log screen also summarises: top actions, the reasons behind them and the daily volume over the
  retention window (Studio and above). Same rows, counted a second way — no extra storage.
* Login protection is now real: repeated attempts from one address are paused for ten minutes (ten
  attempts per window, counted in the existing rate limiter, cleared by a successful login). Earlier
  versions described "login" in the description without having a guard behind it.
* Internal: the plan matrix no longer lists features that have no code (a multisite log and an ML
  classifier were advertised as paid rows before they existed).
* Internal: licensing boundary added (`LicenseProviderInterface`, `Entitlement`) so a paid plan can
  gate optional features later. No behaviour change: no vendor SDK, no licence server call, and
  protection is never behind a paywall — a lapsed licence falls back to the Free plan.
* Internal: a standalone adapter (`Platform/Standalone`) runs the same engine on PHP hosts without
  WordPress. No behaviour change for the plugin; see `docs/PLATFORMS.md`.
* Internal: paid plans are licensed by an offline vendor-signed key (Ed25519), verified on the site —
  no SDK, no licence server. The Free plan keeps every feature 1.2 ships; an expired key only removes
  optional paid features, never protection.
* Settings screen gained a "Plan and licence" block (masked key field, current plan and status). Paid
  plans refresh the bundled datasets hourly; the Free plan keeps the daily refresh.
* 14-day trial, no card required: one click, every extra included, one attempt per site. After it ends
  the site is on the Free plan again — protection keeps working.
* Refunded licences stop unlocking extras, checked against a dated list that ships with the plugin —
  still no network call, and a stale list is ignored rather than trusted.
* Settings screen shows how many sites the licence covers. Over budget on a multisite network is a
  warning, never a shutdown.

= 1.1.0 =
* Opt-in usage counters, off by default. Nothing is sent anywhere in this version: the counters are
  local, the settings screen lists exactly what would be counted, and switching the option off
  deletes them.

= 1.0.0 =
* First stable release: local scoring engine, honeypot, timing, disposable domains, Tor exits, keyword
  heuristics, rate limiting, per-site tables with reversible migrations, decision log and suppressions,
  REST routes, GDPR export/erase, fail-open degradation, WooCommerce HPOS support.

== Upgrade Notice ==

= 1.2.0 =
Internal licensing groundwork. No configuration change, no data collected, no behaviour change.

= 1.1.0 =
Opt-in usage counters added: off by default, local only, and nothing leaves your site.

= 1.0.0 =
First stable release. No configuration change is required; existing tables are upgraded in place.
