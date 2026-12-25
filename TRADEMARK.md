# Trademark (L4, ADR-082)

This file does not restrict the **code**. It records what the GPL does not cover and cannot cover: the
product's name, logo and slug.

## What you may do with the code

The code is GPLv2-or-later (`LICENSE`). You may read it, modify it, fork it, embed it in other
products and redistribute it — under the terms of the GPL. A fork may, in particular, remove any
licence check: that is not a copyright violation, it is what the licence implies, and that is exactly
why the product sells data updates, a signed artifact and support rather than "access to the bytes".

## What you may **not** do without permission

| | |
| --- | --- |
| Name | **Lean Anti-Spam** |
| Slug / text domain | `lean-antispam` |
| Icons and logo in `assets/` | every brand graphics file |
| Publisher name | the author name in the plugin header and on the WordPress.org card |

A fork that uses these names misleads users: it looks like our release, while the data updates,
signatures and support behind it are not there. The WordPress.org directory explicitly forbids using
someone else's brand in a fork (Guideline 17), so "a nulled copy under the same name" is not a grey
area, it is a directory-rules violation.

## What a fork that respects the rules does

1. Change the name, slug, text domain and publisher.
2. Remove the logo and the screenshots.
3. Say in the README that this is a fork and who maintains it.

That is all. No permission needs to be requested — that is exactly how the GPL is meant to work.

## Signed releases (L3, ADR-081)

Every archive is published with a signature (`.sig`) and a checksum list. Verifying a downloaded
archive:

```bash
sha256sum -c SHA256SUMS           # the checksum matches
```

A signature means exactly one thing: **the vendor built this file**. It does not forbid forks and is
not a lock — it lets you verify that what you install is the artifact we signed, and not one
repackaged by someone else.
