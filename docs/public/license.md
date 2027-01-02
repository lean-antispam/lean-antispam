# Licence

A licence key unlocks the paid add-on. It is a signed string (`LA1.…`) that your site verifies offline,
so activating it needs no internet connection and sends nothing about your site anywhere.

## Activate

1. *Settings → Lean-AntiSpam → Licence*.
2. Paste the key into the field, *Save Changes*.
3. The same screen then shows the plan, the site budget and the expiry date.

The status line is the truth: `Active` means the key verified; `Expired` means the term ended;
`Revoked` means the key was refunded; `Invalid` means the key did not verify — check for a truncated
paste before writing to support.

## What a licence never does

- It never switches protection off. An expired or missing key leaves the site with the full free
  defence — every detector, all four actions, the log and the integrations.
- It does not meter submissions. There are no per-check quotas, because counting them offline is
  impossible and a quota would turn protection into a meter.
- It does not phone home. Nothing is ever sent to us. The only outbound request the plugin makes on
  its own initiative is the opt-in dataset channel, which sends the installed plugin version and
  nothing else; the only other network question is a DNS MX lookup for an email domain, answered by
  this server's own resolver.

## Term, grace and renewal

| | |
| --- | --- |
| Terms | 1, 3, 6, 12 or 36 months, renewed automatically until cancelled |
| Renewal | charged at the end of each term; a reminder email arrives 7 days before |
| Cancellation | one button in your account at account.lean-antispam.com/subscriptions; access continues to the end of the paid term |
| Grace | 14 days after a failed renewal payment (none on the 1-month term) |
| After expiry | paid features stop, free protection continues |

## One key, several sites

The plugin shows *“Sites: N of M”* from the key. It does not block when you exceed the budget:
counting installs offline is impossible, and we would rather trust you than call home. Studio covers up
to 10 sites, Agency has no limit.

## Moving a key to another site

Deactivate on the old site, activate on the new one — the key is a credential, not a hardware binding.
Never publish it: a key found in a forum is revoked like a refunded one.

## Lost the key

Write from the address you bought with, or send the transaction reference from the Paddle receipt. The
sales ledger is keyed by transaction, so the same key is re-sent; nothing is charged twice.
