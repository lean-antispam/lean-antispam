<?php
/**
 * The opt-in update channel: one place that decides whether lists may be downloaded, and applies them.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Platform\WordPress\Adapter\WpDatasetFetcher;
use AntiSpam\Shared\DatasetManifest;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Shared\SignedPayload;

/**
 * One condition opens the channel: the site owner opted in (ADR-071). The plan does **not** gate it,
 * because a blocklist that stops updating is not a pricing tier — it is protection that decays with
 * age, and ADR-062 says a feature whose absence makes Free miss bots moves to Free (ADR-072). What the
 * plan buys is cadence: daily for Free, hourly with `Feature::PriorityDatasetRefresh`
 * ({@see DatasetRefreshPolicy}), which is the only place money is allowed to decide anything here.
 *
 * Every failure keeps the lists the site already has: nothing is written until the payload matches
 * its manifest entry, and the write itself is `DatasetUpdater::apply()` (temp file → atomic rename →
 * rollback copy), so a failed refresh degrades to "yesterday's lists", never to "no lists".
 */
final class DatasetChannel {

	/**
	 * Why the last sync did nothing, when it did nothing.
	 */
	public const REASON_INACTIVE = 'channel.inactive';

	/**
	 * Where a downloaded revocation list is written, inside the datasets directory.
	 */
	public const REVOCATION_FILE = 'revoked-licenses.downloaded.json';

	/**
	 * Builds the channel.
	 *
	 * @param SettingsRepositoryInterface $settings Settings port (opt-in switch).
	 * @param WpDatasetFetcher            $fetcher Downloads with a hard timeout and size bound.
	 * @param DatasetUpdater              $updater The only writer of dataset files.
	 * @param string                      $manifestPath Local manifest holding the hashes in use.
	 * @param string|null                 $publicKey Vendor key a licensed payload must carry; null uses the shipped one.
	 */
	public function __construct(
		private readonly SettingsRepositoryInterface $settings,
		private readonly WpDatasetFetcher $fetcher,
		private readonly DatasetUpdater $updater,
		private readonly string $manifestPath,
		private readonly ?string $publicKey = null
	) {
	}

	/**
	 * Whether downloads are allowed right now.
	 *
	 * Read by the bootstrap before it builds anything else, so an install that never opted in makes
	 * no network call at all — not even a manifest request.
	 *
	 * @return bool
	 */
	public function active(): bool {
		return $this->settings->get( SettingKey::DatasetUpdates )->asBool();
	}

	/**
	 * Brings the revocation list up to the published one — but only a vendor-signed copy (ADR-074).
	 *
	 * A list nobody can prove is the vendor's is worse than no list: the update server would become
	 * the way to switch a paying customer's extras off. So the payload is written by
	 * `DatasetUpdater::applySigned()`, which verifies the detached signature and refuses a replay.
	 *
	 * @param string $publicKey base64url Ed25519 key the build trusts; empty disables the channel.
	 * @return array{status:string,reason:string} `status` is applied|unchanged|refused|unknown.
	 */
	public function syncRevocations( string $publicKey ): array {
		$outcome = array(
			'status' => 'unknown',
			'reason' => self::REASON_INACTIVE,
		);

		if ( ! $this->active() ) {
			return $outcome;
		}

		if ( '' === $publicKey ) {
			// A build with no vendor key cannot prove anything, so it does not ask at all.
			$outcome['reason'] = 'revocation.no_key';

			return $outcome;
		}

		$payload = $this->fetcher->file( self::REVOCATION_FILE );

		if ( $payload->isErr() ) {
			$outcome['reason'] = $payload->failure()?->code() ?? 'revocation.fetch_failed';

			return $outcome;
		}

		$body = $payload->unwrap();

		if ( '' === $body ) {
			$outcome['status'] = 'unchanged';
			$outcome['reason'] = '';

			return $outcome;
		}

		$signature = $this->fetcher->file( self::REVOCATION_FILE . '.sig' );

		if ( $signature->isErr() ) {
			$outcome['status'] = 'refused';
			$outcome['reason'] = $signature->failure()?->code() ?? 'revocation.signature_missing';

			return $outcome;
		}

		$applied = $this->updater->applySigned( self::REVOCATION_FILE, $body, $signature->unwrap(), $publicKey );

		if ( $applied->isErr() ) {
			$outcome['status'] = 'refused';
			$outcome['reason'] = $applied->failure()?->code() ?? 'revocation.apply_failed';

			return $outcome;
		}

		$outcome['status'] = 'applied';
		$outcome['reason'] = '';

		return $outcome;
	}

	/**
	 * Brings the local lists up to the published ones through the licensed endpoint (ADR-114).
	 *
	 * Same writer, same manifest, different door: the server checks the key, so a patched client that
	 * has no valid key stops receiving updates here and nowhere else.
	 *
	 * @param string       $licenceKey Key stored on this site, empty when the add-on supplied none.
	 * @param list<string> $fileNames Files to consider.
	 * @return array{updated:int,skipped:int,failed:int,reason:string} Counts, plus the last reason.
	 */
	public function syncLicensed( string $licenceKey, array $fileNames ): array {
		$outcome = array(
			'updated' => 0,
			'skipped' => 0,
			'failed'  => 0,
			'reason'  => '',
		);

		if ( ! $this->active() ) {
			$outcome['reason'] = self::REASON_INACTIVE;

			return $outcome;
		}

		$publicKey = $this->publicKey ?? VendorKey::shipped();

		if ( '' === $publicKey || '' === \trim( $licenceKey ) ) {
			$outcome['reason'] = 'dataset.no_key';

			return $outcome;
		}

		$local = DatasetManifest::fromFile( $this->manifestPath );

		foreach ( $fileNames as $fileName ) {
			$fetched = $this->fetcher->licenced( $licenceKey, $fileName );

			if ( $fetched->isErr() ) {
				++$outcome['failed'];
				$outcome['reason'] = $fetched->failure()?->code() ?? 'dataset.licenced_failed';

				continue;
			}

			$envelope = $fetched->unwrap();

			if ( null !== $local && $local->sha256( $fileName ) === $envelope['sha256'] ) {
				++$outcome['skipped'];

				continue;
			}

			// The server is not trusted either: a payload without a vendor signature is not written.
			if ( ! SignedPayload::matches( $envelope['payload'], $envelope['signature'], $publicKey ) ) {
				++$outcome['failed'];
				$outcome['reason'] = 'dataset.signature_invalid';

				continue;
			}

			$applied = $this->updater->apply( $fileName, $envelope['payload'], $envelope['sha256'] );

			if ( $applied->isErr() ) {
				++$outcome['failed'];
				$outcome['reason'] = $applied->failure()?->code() ?? 'dataset.apply_failed';

				continue;
			}

			++$outcome['updated'];
		}

		return $outcome;
	}

	/**
	 * Brings the local lists up to the published ones.
	 *
	 * @param list<string> $fileNames Files to consider, e.g. array( 'tor-exit-nodes.json' ).
	 * @return array{updated:int,skipped:int,failed:int,reason:string} Counts, plus the last reason.
	 */
	public function sync( array $fileNames ): array {
		$outcome = array(
			'updated' => 0,
			'skipped' => 0,
			'failed'  => 0,
			'reason'  => '',
		);

		if ( ! $this->active() ) {
			$outcome['reason'] = self::REASON_INACTIVE;

			return $outcome;
		}

		$remote = $this->fetcher->manifest();

		if ( $remote->isErr() ) {
			$outcome['reason'] = $remote->failure()?->code() ?? 'dataset.manifest_failed';

			return $outcome;
		}

		$body  = $remote->unwrap();
		$local = DatasetManifest::fromFile( $this->manifestPath );

		// An empty body is a 304, not an empty manifest: nothing was published since the last run,
		// so the hashes we already hold are the published ones (ADR-073).
		$published = '' === $body ? $local : DatasetManifest::fromJson( $body );

		if ( null === $published ) {
			$outcome['reason'] = '' === $body ? 'dataset.manifest_unknown' : 'dataset.manifest_invalid';

			return $outcome;
		}

		foreach ( $fileNames as $fileName ) {
			$sha = $published->sha256( $fileName );

			if ( null === $sha ) {
				// The publisher says nothing about this file: keep the bundled one.
				continue;
			}

			if ( null !== $local && $local->sha256( $fileName ) === $sha ) {
				++$outcome['skipped'];

				continue;
			}

			$downloaded = $this->fetcher->file( $fileName );

			if ( $downloaded->isErr() ) {
				++$outcome['failed'];
				$outcome['reason'] = $downloaded->failure()?->code() ?? 'dataset.fetch_failed';

				continue;
			}

			$payload = $downloaded->unwrap();

			if ( '' === $payload ) {
				// 304 on the file itself: already current.
				++$outcome['skipped'];

				continue;
			}

			// The manifest arrived over the same channel as the payload, so the payload is only
			// trusted when it matches the entry — a hijacked or truncated body stops here.
			if ( ! $published->accepts( $fileName, $payload ) ) {
				++$outcome['failed'];
				$outcome['reason'] = 'dataset.hash_mismatch';

				continue;
			}

			$applied = $this->updater->apply( $fileName, $payload, $sha );

			if ( $applied->isErr() ) {
				++$outcome['failed'];
				$outcome['reason'] = $applied->failure()?->code() ?? 'dataset.apply_failed';

				continue;
			}

			++$outcome['updated'];
		}

		return $outcome;
	}
}
