<?php
/**
 * The brand's site addresses, in one place (ADR-219, ADR-238).
 *
 * The catalog build ships one link to the vendor's site (the upgrade notice) and that literal must
 * live here, not inside a renderer: `tests/Arch/NoHardcodedBrandTest` fails on a second home.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

/**
 * Addresses on the vendor's public site.
 */
final class Brand {

	/**
	 * Where the paid add-on is described: the price grid is the home page (ADR-221), not a page of
	 * its own — `/pricing` no longer exists and answers with a 404.
	 */
	public const PRICING_URL = 'https://lean-antispam.com/';
}
