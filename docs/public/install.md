# Install

Lean-AntiSpam is a normal WordPress plugin: upload, activate, done. There is no account to create, no
API key to paste and no cloud connection.

**[Download the latest release (.zip)](/download/lean-antispam.zip)**

## Requirements

| | |
| --- | --- |
| WordPress | 6.4 or newer |
| PHP | 8.1 or newer, with `ext-sodium` (bundled by default on every supported PHP) |
| Multisite | supported; tables are created per site, activation can also be network-wide |

If `ext-sodium` is missing, paid licence keys report `Invalid` — protection itself keeps working,
because the free half never needs it.

## Steps

1. **Upload** — *Plugins → Add New → Upload Plugin*, choose the ZIP, *Install Now*, then *Activate*.
   Or copy the unpacked folder to `wp-content/plugins/lean-antispam/`.
2. **Check the log** — after activating, open *Settings → Lean-AntiSpam*. The dashboard shows the
   plugin version, the dataset version and the last few decisions. With defaults nothing is blocked
   that a human could have typed; the plugin starts in its safest mode.
3. **Leave it alone for a week.** The decision log records what would have happened. If the reasons
   look right on your traffic, tighten `threshold_block` and `threshold_review`.
4. **Turn on the dataset channel** (optional, recommended) — *Settings → Lean-AntiSpam → Datasets*.
   It fetches the signed, hash-pinned lists from our CDN; nothing but the installed plugin version is
   sent. If you skip it, the lists that shipped with the plugin stay in use and still work.

## What to check after activating

- A comment form on the front end shows no visible change (honeypot fields are hidden, not removed).
- *Settings → Lean-AntiSpam → Decisions* lists one row per submission with a reason.
- With WooCommerce active, checkout still completes for a test order — the plugin hooks
  `woocommerce_checkout_order_processed` only, and never marks an order failed.

## Uninstall

Deactivating keeps your settings and log. *Delete* removes the tables, the options and the cron events
— on every site of a network — so the database is left exactly as it was before installation.
