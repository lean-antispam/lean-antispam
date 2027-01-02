<?php
/**
 * `wp antispam` — the agency surface: read the log, explain a decision, carry a policy (ADR-099).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Engine\EmailAuditor;
use AntiSpam\Core\Support\PolicyDocument;
use AntiSpam\Core\Support\Result;
use AntiSpam\Platform\WordPress\Adapter\WpCommentApplier;
use AntiSpam\Platform\WordPress\Adapter\WpHistorySource;
use AntiSpam\Platform\WordPress\Adapter\WpScanCandidateStore;
use AntiSpam\Platform\WordPress\Adapter\WpScanSession;
use AntiSpam\Shared\DatasetUpdater;
use Psr\Clock\ClockInterface;

/**
 * Registered unconditionally when WP-CLI is present — never behind `is_main_site()`, because that
 * hides the command from `wp --url=subsite` and from `wp @all`, which is exactly the fleet case this
 * exists for.
 *
 * Read commands are free (they show the site's own data). Everything that writes goes through one
 * command, `policy`, and one gate: `Feature::PolicyExportImport`.
 *
 * Nothing here calls `WP_CLI` or a WordPress function directly: output goes through `OutputInterface`
 * and the environment through small ports, so the whole surface is covered by unit tests instead of a
 * subprocess.
 */
final class AntispamCommand {

	/**
	 * Rows `log` returns when nothing was asked for.
	 */
	private const DEFAULT_LIMIT = 100;

	/**
	 * Hard cap on `log`, whatever the operator types.
	 */
	private const MAX_LIMIT = 5000;

	/**
	 * Ceiling on `scan --all`: a thousand batches of a hundred rows is a hundred thousand rows, and a
	 * command that silently walks past that is a command that runs until the operator notices.
	 */
	private const MAX_SCAN_BATCHES = 1000;

	/**
	 * Rows `email-audit` reads when nothing was asked for.
	 */
	private const DEFAULT_AUDIT_LIMIT = 500;

	/**
	 * Ceiling on `email-audit --all`: the same hundred thousand rows as a full scan, one number to
	 * reason about when an operator asks "how long will this take".
	 */
	private const MAX_AUDIT_ROWS = 100000;

	/**
	 * Builds the command.
	 *
	 * @param SettingsRepositoryInterface $settings Settings store.
	 * @param DecisionLogReaderInterface  $log Decision log reader.
	 * @param SiteFactsInterface          $facts Version and dataset facts.
	 * @param PolicyListsInterface        $lists List seam.
	 * @param PolicyImporterInterface     $importer Policy applier.
	 * @param LicenseProviderInterface    $licence Licence, for the plan gate.
	 * @param ClockInterface              $clock Time source.
	 * @param OutputInterface             $output Output port.
	 * @param WpScanSession|null          $session Scan cursor, null on a host without history.
	 * @param HistorySourceInterface|null $history History rows, null on a host without any.
	 * @param DnsResolverInterface|null   $dns Mail-domain port, null when the host refuses DNS.
	 * @param EarlyStatsInterface|null    $stats Early-layer counters, null on a host without them.
	 * @param DatasetUpdater|null         $datasets Dataset files, for the rollback command.
	 */
	public function __construct(
		private readonly SettingsRepositoryInterface $settings,
		private readonly DecisionLogReaderInterface $log,
		private readonly SiteFactsInterface $facts,
		private readonly PolicyListsInterface $lists,
		private readonly PolicyImporterInterface $importer,
		private readonly LicenseProviderInterface $licence,
		private readonly ClockInterface $clock,
		private readonly OutputInterface $output,
		private readonly ?WpScanSession $session = null,
		private readonly ?HistorySourceInterface $history = null,
		private readonly ?DnsResolverInterface $dns = null,
		private readonly ?EarlyStatsInterface $stats = null,
		private readonly ?DatasetUpdater $datasets = null
	) {
	}

	/**
	 * What this site is running, and in which mode.
	 *
	 * @param list<string>        $args Positional arguments (unused).
	 * @param array<string,mixed> $assoc Flags.
	 * @return void
	 */
	public function status( array $args = array(), array $assoc = array() ): void {
		$entitlement = $this->licence->entitlement();
		$analytics   = $this->log->analytics( 30 );
		$files       = $this->facts->datasetFiles();

		$rows = array(
			$this->row( 'plugin_version', $this->facts->pluginVersion() ),
			$this->row( 'schema_version', (string) $this->facts->schemaVersion() ),
			$this->row( 'datasets_version', $this->datasetVersion( $files ) ),
			$this->row( 'datasets_files', (string) \count( $files ) ),
			$this->row( 'fail_mode', $this->settings->get( SettingKey::FailMode )->asString() ),
			$this->row( 'mode', $this->settings->get( SettingKey::DryRun )->asBool() ? 'observe' : 'enforce' ),
			$this->row( 'retention_days', (string) $this->settings->get( SettingKey::RetentionDays )->asInt() ),
			$this->row( 'login_guard', $this->settings->get( SettingKey::LoginGuard )->asBool() ? 'on' : 'off' ),
			$this->row( 'plan', $entitlement->plan()->value ),
			$this->row( 'licence_status', $entitlement->status()->value ),
			$this->row( 'decisions_30d', (string) \array_sum( $analytics['actions'] ) ),
			$this->row( 'degraded_30d', (string) ( $analytics['reasons']['provider_degraded'] ?? 0 ) ),
		);

		// The early layer's numbers come from the same port the settings panel reads (ADR-109), so a
		// command and a screen can never tell two different stories about the same week.
		if ( null !== $this->stats ) {
			$early = $this->stats->summary( 30 );

			$rows[] = $this->row( 'early_blocked_30d', (string) ( $early['list'] + $early['flood'] + $early['tuning'] ) );
			$rows[] = $this->row( 'early_would_block_30d', (string) $early['would'] );
			$rows[] = $this->row( 'early_bots_top', \implode( ',', \array_keys( $early['bots'] ) ) );
			$rows[] = $this->row(
				'early_bytes_saved',
				( $early['sampled'] ? '≈' : '' ) . (string) $early['bytes']
			);
			$rows[] = $this->row( 'early_stats_source', $early['sampled'] ? 'sampled' : 'exact' );
		}

		$this->output->items( $rows, array( 'field', 'value' ), $this->format( $assoc, array( 'table', 'csv', 'json' ) ) );
	}

	/**
	 * The decision log, newest first.
	 *
	 * @param list<string>        $args Positional arguments (unused).
	 * @param array<string,mixed> $assoc Flags: --since, --action, --kind, --limit, --format, --fields.
	 * @return void
	 */
	public function log( array $args = array(), array $assoc = array() ): void {
		$days  = $this->since( $assoc );
		$limit = $this->limit( $assoc );

		$action = null;

		if ( isset( $assoc['action'] ) && '' !== $assoc['action'] ) {
			$action = Action::tryFrom( (string) $assoc['action'] );

			if ( null === $action ) {
				$this->output->failure(
					'Unknown --action "' . (string) $assoc['action'] . '". Use one of: '
					. \implode( ', ', \array_map( static fn ( Action $action_case ): string => $action_case->value, Action::cases() ) ) . '.'
				);
			}
		}

		$kind = isset( $assoc['kind'] ) ? (string) $assoc['kind'] : '';
		$rows = array();

		foreach ( $this->log->recent( $days, $limit ) as $entry ) {
			if ( null !== $action && ( $entry['action'] ?? '' ) !== $action->value ) {
				continue;
			}

			if ( '' !== $kind && ( $entry['kind'] ?? '' ) !== $kind ) {
				continue;
			}

			$rows[] = array(
				'id'           => (string) ( $entry['id'] ?? '' ),
				'created_at'   => (string) ( $entry['created_at'] ?? '' ),
				'kind'         => (string) ( $entry['kind'] ?? '' ),
				'action'       => (string) ( $entry['action'] ?? '' ),
				'would_action' => (string) ( $entry['would_action'] ?? '' ),
				'score'        => (string) ( $entry['score'] ?? '' ),
				'reasons'      => (string) ( $entry['reasons'] ?? '' ),
				'detectors'    => (string) ( $entry['detectors'] ?? '' ),
				'subject_kind' => (string) ( $entry['subject_kind'] ?? '' ),
				'subject_hash' => \substr( (string) ( $entry['subject_hash'] ?? '' ), 0, 12 ),
			);
		}

		$fields = array( 'id', 'created_at', 'kind', 'action', 'would_action', 'score', 'reasons', 'detectors', 'subject_kind', 'subject_hash' );

		$this->output->items(
			$rows,
			$this->fields( $assoc, $fields ),
			$this->format( $assoc, array( 'table', 'csv', 'json', 'count' ) )
		);
	}

	/**
	 * Why one decision came out the way it did — from the stored evidence, not from today's settings.
	 *
	 * @param list<string>        $args Positional: the row id.
	 * @param array<string,mixed> $assoc Flags: --format.
	 * @return void
	 */
	public function explain( array $args = array(), array $assoc = array() ): void {
		$id = isset( $args[0] ) ? (int) $args[0] : 0;

		if ( $id <= 0 ) {
			$this->output->failure( 'Usage: wp antispam explain <id>' );
		}

		$row = $this->log->find( $id );

		if ( null === $row ) {
			$this->output->failure( 'No decision with id ' . $id . ' (older than the retention window, or purged).' );
		}

		$score     = (int) ( $row['score'] ?? 0 );
		$threshold = array(
			'challenge' => $this->settings->get( SettingKey::ThresholdChallenge )->asInt(),
			'review'    => $this->settings->get( SettingKey::ThresholdReview )->asInt(),
			'block'     => $this->settings->get( SettingKey::ThresholdBlock )->asInt(),
		);

		$rows = array(
			$this->row( 'id', (string) $id ),
			$this->row( 'created_at', (string) ( $row['created_at'] ?? '' ) ),
			$this->row( 'kind', (string) ( $row['kind'] ?? '' ) ),
			$this->row( 'action', (string) ( $row['action'] ?? '' ) ),
			$this->row( 'would_action', (string) ( $row['would_action'] ?? '' ) ),
			$this->row( 'score', (string) $score ),
			$this->row( 'components', (string) ( $row['detectors'] ?? '' ) ),
			$this->row( 'reasons', (string) ( $row['reasons'] ?? '' ) ),
			$this->row( 'thresholds', 'challenge=' . $threshold['challenge'] . ' review=' . $threshold['review'] . ' block=' . $threshold['block'] ),
			$this->row( 'distance_to_challenge', (string) ( $score - $threshold['challenge'] ) ),
			$this->row( 'distance_to_review', (string) ( $score - $threshold['review'] ) ),
			$this->row( 'distance_to_block', (string) ( $score - $threshold['block'] ) ),
		);

		$this->output->items( $rows, array( 'field', 'value' ), $this->format( $assoc, array( 'table', 'csv', 'json' ) ) );
	}

	/**
	 * Scans history that predates the plugin: read-only, free, resumable.
	 *
	 * Nothing here writes to WordPress: the only rows touched are the plugin's own candidates, and
	 * `--dry-run` does not even do that. That is why the command has no plan gate — reading your own
	 * history is not a product tier (P7.3, same rule as `log`).
	 *
	 * @param list<string>        $args Positional arguments (unused).
	 * @param array<string,mixed> $assoc Flags: --kind, --limit, --after, --all, --format, --dry-run.
	 * @return void
	 */
	public function scan( array $args = array(), array $assoc = array() ): void {
		$session = $this->session;

		if ( null === $session ) {
			$this->output->failure( 'History scanning is not available on this host.' );
		}

		$kind  = $this->historyKind( $assoc );
		$limit = $this->batchSize( $assoc );
		$state = $session->state();
		$seek  = isset( $assoc['after'] ) && '' !== $assoc['after'] ? \max( 0, (int) $assoc['after'] ) : -1;

		if ( $seek >= 0 || HistoryKind::tryFrom( $state['kind'] ) !== $kind || $state['finished'] ) {
			$session->start( $kind, \max( 0, $seek ) );
		}

		$persist = ! $this->flag( $assoc, 'dry-run' );
		$all     = $this->flag( $assoc, 'all' );
		$context = $session->context();
		$budget  = $all ? self::MAX_SCAN_BATCHES : 1;
		$rows    = array();
		$batches = 0;

		do {
			$batch = $session->next( $context, $limit, $persist );
			++$batches;

			foreach ( $batch->candidates() as $candidate ) {
				$rows[] = array(
					'object'  => (string) $candidate->objectId(),
					'kind'    => $candidate->kind()->value,
					'action'  => $candidate->action()->value,
					'score'   => (string) $candidate->score(),
					'reasons' => \implode( ',', \array_map( static fn ( Reason $reason ): string => $reason->value, $candidate->reasons() ) ),
				);
			}
		} while ( $all && ! $batch->isLast() && $batches < $budget );

		$this->output->items( $rows, array( 'object', 'kind', 'action', 'score', 'reasons' ), $this->format( $assoc, array( 'table', 'csv', 'json' ) ) );

		$blocked = \count( \array_filter( $rows, static fn ( array $row ): bool => Action::Block->value === $row['action'] ) );

		$this->output->success(
			'Scanned ' . \count( $rows ) . ' row(s); ' . $blocked . ' look like spam.'
			. ( $persist ? ' Saved for review.' : ' Dry run: nothing was saved.' )
		);
	}

	/**
	 * Dataset files: `wp antispam dataset rollback <file>` restores the copy kept before the last update.
	 *
	 * The updater has always kept a `.previous` copy and never had a way to use it (docs/WP-UI-PLAN.md
	 * F-18): a bad list could only be replaced by waiting for the next channel refresh. Refuses when
	 * there is no previous copy — a rollback that silently does nothing is worse than a refusal.
	 *
	 * @param list<string>        $args Positional: the sub-command, then the file name.
	 * @param array<string,mixed> $assoc Flags (unused).
	 * @return void
	 */
	public function dataset( array $args = array(), array $assoc = array() ): void {
		unset( $assoc );

		$command = $args[0] ?? '';
		$file    = $args[1] ?? '';

		if ( 'rollback' !== $command || '' === $file ) {
			$this->output->failure( 'Usage: wp antispam dataset rollback <file>' );
		}

		if ( null === $this->datasets ) {
			$this->output->failure( 'No dataset directory on this host — nothing to roll back.' );
		}

		if ( ! $this->datasets->hasRollback( $file ) ) {
			$this->output->failure( 'No previous copy of ' . $file . ' — nothing to roll back.' );
		}

		$result = $this->datasets->rollback( $file );

		if ( $result->isErr() ) {
			$this->output->failure( 'Rollback failed: ' . (string) $result->failure()?->code() );
		}

		$this->output->success( 'Restored ' . $file . ' (' . $result->unwrap()->value() . ').' );
	}

	/**
	 * Policy as a file: export, diff, check, import.
	 *
	 * @param list<string>        $args Positional: the sub-command.
	 * @param array<string,mixed> $assoc Flags: --file, --mode, --dry-run, --yes, --backup.
	 * @return void
	 */
	public function policy( array $args = array(), array $assoc = array() ): void {
		$command = $args[0] ?? '';

		if ( ! \in_array( $command, array( 'export', 'diff', 'check', 'import' ), true ) ) {
			$this->output->failure( 'Usage: wp antispam policy <export|diff|check|import> [--file=<path>] [--mode=replace|merge|merge-lists] [--dry-run] [--yes] [--backup=<path>]' );
		}

		$this->requirePolicyFeature();

		if ( 'export' === $command ) {
			$this->exportPolicy( $assoc );

			return;
		}

		$file = isset( $assoc['file'] ) ? (string) $assoc['file'] : '';

		if ( '' === $file || '-' === $file ) {
			$this->output->failure( '`--file=<path>` is required for `policy ' . $command . '`.' );
		}

		$raw = $this->readFile( $file );

		if ( null === $raw ) {
			$this->output->failure( 'Cannot read ' . $file . '.' );
		}

		$parsed = PolicyDocument::parse( $raw );

		if ( $parsed->isErr() ) {
			$this->output->failure( 'Invalid policy file: ' . $parsed->failure()?->detail() . ' (' . $parsed->failure()?->code() . ')' );
		}

		// `parse()` returns the document on success; PHPStan proves the type, so no guard is needed.
		$incoming = $parsed->unwrap();

		if ( 'check' === $command ) {
			$this->output->success(
				'ok: ' . \count( $incoming->settings() ) . ' settings, '
				. \count( $incoming->lists()['allow'] ) . ' allow, '
				. \count( $incoming->lists()['deny'] ) . ' deny'
			);

			return;
		}

		$mode = isset( $assoc['mode'] ) ? (string) $assoc['mode'] : PolicyDocument::MODE_REPLACE;

		if ( ! \in_array( $mode, array( PolicyDocument::MODE_REPLACE, PolicyDocument::MODE_MERGE, PolicyDocument::MODE_MERGE_LISTS ), true ) ) {
			$this->output->failure( 'Unknown --mode "' . $mode . '". Use replace, merge or merge-lists.' );
		}

		$current = $this->currentDocument();
		$target  = $current->merge( $incoming, $mode );
		$diff    = $current->diff( $target );

		if ( array() !== $diff ) {
			$this->output->items( $diff, array( 'key', 'from', 'to' ), $this->format( $assoc, array( 'table', 'csv', 'json' ) ) );
		}

		if ( 'diff' === $command ) {
			if ( array() === $diff ) {
				$this->output->success( 'No differences.' );
			} else {
				$this->output->failure( \count( $diff ) . ' difference(s).' );
			}

			return;
		}

		if ( $this->flag( $assoc, 'dry-run' ) ) {
			$this->output->success( 'Dry run: nothing was written.' );

			return;
		}

		if ( ! $this->flag( $assoc, 'yes' ) ) {
			$this->output->failure( 'Refusing to write without --yes (the diff above is what would change).' );
		}

		$backup = isset( $assoc['backup'] ) ? (string) $assoc['backup'] : '';

		if ( '' !== $backup && ! $this->writeFile( $backup, $current->toJson() ) ) {
			$this->output->failure( 'Cannot write backup to ' . $backup . '. Nothing was changed.' );
		}

		$applied = $this->importer->apply( $target );

		if ( $applied->isErr() ) {
			$this->output->failure( (string) $applied->failure()?->detail() );
		}

		$this->output->success( 'Applied ' . \count( $diff ) . ' change(s).' );
	}

	/**
	 * Writes the current policy to stdout or a file.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @return void
	 */
	private function exportPolicy( array $assoc ): void {
		$json = $this->currentDocument()->toJson();
		$file = isset( $assoc['file'] ) ? (string) $assoc['file'] : '';

		if ( '' === $file || '-' === $file ) {
			$this->output->line( \rtrim( $json ) );

			return;
		}

		if ( ! $this->writeFile( $file, $json ) ) {
			$this->output->failure( 'Cannot write ' . $file . '.' );
		}

		$this->output->success( 'Wrote ' . $file . '.' );
	}

	/**
	 * This site's policy as a document.
	 *
	 * @return PolicyDocument
	 */
	private function currentDocument(): PolicyDocument {
		$values = array();

		foreach ( PolicyDocument::SETTINGS as $key ) {
			$values[ $key->value ] = $this->settings->get( $key );
		}

		$early = \json_decode( $this->settings->get( SettingKey::EarlyPolicy )->asString(), true );

		return PolicyDocument::fromSite(
			$values,
			$this->lists->read(),
			$this->clock->now()->format( 'c' ),
			\is_array( $early ) ? $early : array()
		);
	}

	/**
	 * The gate: `policy` is a paid operation, and the refusal names the plan rather than saying "denied".
	 *
	 * @return void
	 */
	private function requirePolicyFeature(): void {
		$matrix = new PlanMatrix();

		if ( $matrix->allows( $this->licence->entitlement(), Feature::PolicyExportImport ) ) {
			return;
		}

		$this->output->failure( 'Policy export/import is part of the Studio and Agency plans. Nothing was changed.' );
	}

	/**
	 * Reads a file from disk.
	 *
	 * @param string $path Path.
	 * @return string|null
	 */
	private function readFile( string $path ): ?string {
		if ( ! \is_readable( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file the operator named; not a remote URL.
		$raw = \file_get_contents( $path );

		return \is_string( $raw ) ? $raw : null;
	}

	/**
	 * Writes a file to disk.
	 *
	 * @param string $path Path.
	 * @param string $contents Contents.
	 * @return bool
	 */
	private function writeFile( string $path, string $contents ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- an operator-named path, outside the media library on purpose.
		return false !== \file_put_contents( $path, $contents );
	}

	/**
	 * Dataset identity: a short hash of the manifest, so a fleet report shows which lists a site has.
	 *
	 * @param array<string,array<string,mixed>> $files Manifest files.
	 * @return string
	 */
	private function datasetVersion( array $files ): string {
		if ( array() === $files ) {
			return 'none';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- this command is deliberately free of WordPress functions so it can be unit tested (ADR-099).
		return \substr( \hash( 'sha256', (string) \json_encode( $files ) ), 0, 12 );
	}

	/**
	 * Builds one field/value row.
	 *
	 * @param string $field Field name.
	 * @param string $value Value.
	 * @return array<string,string>
	 */
	private function row( string $field, string $value ): array {
		return array(
			'field' => $field,
			'value' => $value,
		);
	}

	/**
	 * Validated `--format`.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @param list<string>        $allowed Formats this command supports.
	 * @return string
	 */
	private function format( array $assoc, array $allowed ): string {
		$format = isset( $assoc['format'] ) ? (string) $assoc['format'] : 'table';

		if ( ! \in_array( $format, $allowed, true ) ) {
			$this->output->failure( 'Unknown --format "' . $format . '". Use one of: ' . \implode( ', ', $allowed ) . '.' );
		}

		return $format;
	}

	/**
	 * Validated `--fields`: a subset, in the order the operator typed, never an unknown name.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @param list<string>        $known Available fields.
	 * @return list<string>
	 */
	private function fields( array $assoc, array $known ): array {
		if ( ! isset( $assoc['fields'] ) || '' === $assoc['fields'] ) {
			return $known;
		}

		$requested = \array_values( \array_filter( \array_map( 'trim', \explode( ',', (string) $assoc['fields'] ) ) ) );
		$unknown   = \array_diff( $requested, $known );

		if ( array() !== $unknown ) {
			$this->output->failure( 'Unknown field(s): ' . \implode( ', ', $unknown ) . '. Available: ' . \implode( ', ', $known ) . '.' );
		}

		return $requested;
	}

	/**
	 * `--since` as a number of days: an integer count, or a date.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @return int
	 */
	private function since( array $assoc ): int {
		if ( ! isset( $assoc['since'] ) || '' === $assoc['since'] ) {
			return $this->settings->get( SettingKey::RetentionDays )->asInt();
		}

		$since = (string) $assoc['since'];

		if ( 1 === \preg_match( '/^\d+$/', $since ) ) {
			return \max( 1, (int) $since );
		}

		$stamp = \strtotime( $since );

		if ( false === $stamp ) {
			$this->output->failure( 'Unreadable --since "' . $since . '". Use a number of days or YYYY-MM-DD.' );
		}

		$days = (int) \ceil( ( \time() - $stamp ) / 86400 );

		return \max( 1, $days );
	}

	/**
	 * Applies the cleanup from the terminal: the same applier, the same candidate table, no browser.
	 *
	 * `--dry-run` prints the first batch and writes nothing (it cannot walk further, because nothing
	 * is marked and the next read would return the same rows). `--yes` is mandatory for a real run, and
	 * permanent deletion needs `--force` on top of it — one flag is not enough for an irreversible act.
	 *
	 * @param list<string>        $args Positional arguments (unused).
	 * @param array<string,mixed> $assoc Flags: --scan, --apply, --limit, --dry-run, --yes, --force.
	 * @return void
	 */
	public function cleanup( array $args = array(), array $assoc = array() ): void {
		$this->requireBulkCleanupFeature();

		$session = $this->session;

		if ( null === $session ) {
			$this->output->failure( 'History scanning is not available on this host.' );
		}

		$mode = isset( $assoc['apply'] ) ? (string) $assoc['apply'] : WpCommentApplier::MODE_TRASH;

		if ( ! \in_array( $mode, WpCommentApplier::modes(), true ) ) {
			$this->output->failure( 'Unknown --apply "' . $mode . '". Use one of: ' . \implode( ', ', WpCommentApplier::modes() ) . '.' );
		}

		if ( WpCommentApplier::MODE_DELETE === $mode && ! $this->flag( $assoc, 'force' ) ) {
			$this->output->failure( 'Permanent delete needs --force. Nothing was changed.' );
		}

		$scanId = isset( $assoc['scan'] ) ? (string) $assoc['scan'] : $session->state()['scan_id'];

		if ( 1 !== \preg_match( '/^[A-Za-z0-9-]{1,32}$/', $scanId ) ) {
			$this->output->failure( 'No scan to clean up: run `wp antispam scan` first, or pass --scan=<id>.' );
		}

		$dry = $this->flag( $assoc, 'dry-run' );

		if ( ! $dry && ! $this->flag( $assoc, 'yes' ) ) {
			$this->output->failure( 'Refusing to write without --yes. Nothing was changed; use --dry-run to see the first batch.' );
		}

		$store   = new WpScanCandidateStore( $this->clock );
		$applier = new WpCommentApplier();
		$limit   = $this->batchSize( $assoc );
		$done    = 0;
		$failed  = 0;
		$batches = 0;

		do {
			$pending = $store->pending( $scanId, $limit );

			if ( array() === $pending ) {
				break;
			}

			$applied  = array();
			$failures = array();

			foreach ( $pending as $row ) {
				// Users and orders are not acted on from the terminal either: both need more than one
				// argument (a reassignment target, a data store) to be done reversibly (ADR-101).
				if ( 'comment' !== $row['kind'] ) {
					$failures[] = $row['object_id'];

					continue;
				}

				if ( $dry ) {
					$applied[] = $row['object_id'];

					continue;
				}

				if ( $applier->apply( $row['object_id'], $mode ) ) {
					$applied[] = $row['object_id'];
				} else {
					$failures[] = $row['object_id'];
				}
			}

			if ( ! $dry ) {
				$store->markApplied( $scanId, $applied, 0 );
				$store->markApplied( $scanId, $failures, 0, WpScanCandidateStore::STATE_FAILED );
			}

			$done   += \count( $applied );
			$failed += \count( $failures );
			++$batches;

			$this->output->line( 'batch ' . $batches . ': ' . \count( $applied ) . ' ' . $mode . ', ' . \count( $failures ) . ' failed' );

			if ( $dry ) {
				break;
			}
		} while ( $batches < self::MAX_SCAN_BATCHES );

		$this->output->success(
			( $dry ? 'Dry run, first batch only: would apply ' : 'Applied ' )
			. $mode . ' to ' . $done . ' row(s), ' . $failed . ' failed.'
			. ( $dry ? ' Nothing was marked.' : '' )
		);
	}

	/**
	 * The gate: bulk cleanup is a Solo-and-up operation, and the refusal names the plans.
	 *
	 * @return void
	 */
	private function requireBulkCleanupFeature(): void {
		if ( ( new PlanMatrix() )->allows( $this->licence->entitlement(), Feature::BulkCleanup ) ) {
			return;
		}

		$this->output->failure( 'Bulk cleanup is part of the Solo, Studio and Agency plans. Nothing was changed.' );
	}

	/**
	 * Counts addresses in the site's own base whose domain cannot receive mail.
	 *
	 * Read-only by construction: there is no `--apply`, nothing is marked and nothing is deleted.
	 * "4 000 subscribers include 312 dead addresses" is a decision for the owner, and a plugin that
	 * deleted user accounts on a DNS answer would be one outage away from a lawsuit (ADR-104).
	 *
	 * ## OPTIONS
	 *
	 * [--kind=<kind>]
	 * : `user` (default), `comment` or `order`.
	 *
	 * [--limit=<rows>]
	 * : Rows to read, 1..100000 (default 500).
	 *
	 * [--all]
	 * : Read up to the ceiling instead of one run's worth.
	 *
	 * [--after=<id>]
	 * : Resume from a cursor printed by an earlier run.
	 *
	 * [--format=<format>]
	 * : `table` (default), `csv` or `json`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp antispam email-audit
	 *     wp antispam email-audit --kind=user --all --format=json
	 *
	 * @param list<string>        $args Positional arguments (unused).
	 * @param array<string,mixed> $assoc Flags.
	 * @return void
	 */
	public function email_audit( array $args = array(), array $assoc = array() ): void {
		$this->requireEmailAuditFeature();

		if ( null === $this->history || null === $this->dns ) {
			$this->output->failure( 'The email audit needs history and DNS; this host provides neither.' );
		}

		$after = null;

		if ( isset( $assoc['after'] ) && '' !== $assoc['after'] ) {
			if ( ! \is_numeric( $assoc['after'] ) ) {
				$this->output->failure( '--after must be a numeric cursor from a previous run.' );
			}

			$after = \max( 0, (int) $assoc['after'] );
		}

		$report = ( new EmailAuditor( $this->history, $this->dns ) )->audit(
			$this->auditKind( $assoc ),
			$after,
			$this->flag( $assoc, 'all' ) ? self::MAX_AUDIT_ROWS : $this->auditLimit( $assoc )
		);

		$format  = $this->format( $assoc, array( 'table', 'csv', 'json' ) );
		$domains = array();

		foreach ( $report->domains() as $domain => $count ) {
			$domains[] = $domain . '=' . $count;
		}

		$this->output->items(
			array(
				$this->row( 'kind', $report->kind()->value ),
				$this->row( 'rows_checked', (string) $report->checked() ),
				$this->row( 'deliverable', (string) $report->deliverable() ),
				$this->row( 'missing', (string) $report->missing() ),
				$this->row( 'unknown', (string) $report->unknown() ),
				$this->row( 'without_email', (string) $report->withoutEmail() ),
				$this->row( 'missing_domains', \implode( ';', $domains ) ),
				$this->row( 'next_after', null === $report->nextAfter() ? '' : (string) $report->nextAfter() ),
			),
			array( 'field', 'value' ),
			$format
		);

		if ( 'table' === $format && array() !== $report->domains() ) {
			$rows = array();

			foreach ( $report->domains() as $domain => $count ) {
				$rows[] = array(
					'domain'    => $domain,
					'addresses' => (string) $count,
				);
			}

			$this->output->items( $rows, array( 'domain', 'addresses' ), 'table' );
		}

		$this->output->success(
			'Checked ' . $report->checked() . ' address(es): ' . $report->missing() . ' on a domain that cannot receive mail, '
			. $report->unknown() . ' undecided. Nothing was changed.'
			. ( $report->isComplete() ? '' : ' Resume with --after=' . (string) $report->nextAfter() . '.' )
		);
	}

	/**
	 * The gate: the audit of an existing base is a Solo-and-up operation, the per-submission signal is not.
	 *
	 * @return void
	 */
	private function requireEmailAuditFeature(): void {
		if ( ( new PlanMatrix() )->allows( $this->licence->entitlement(), Feature::EmailAudit ) ) {
			return;
		}

		$this->output->failure( 'The email audit is part of the Solo, Studio and Agency plans. Nothing was read.' );
	}

	/**
	 * `--kind`, users by default: the audit is about the base a site already has.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @return HistoryKind
	 */
	private function auditKind( array $assoc ): HistoryKind {
		$raw  = isset( $assoc['kind'] ) ? (string) $assoc['kind'] : HistoryKind::User->value;
		$kind = HistoryKind::tryFrom( $raw );

		if ( null === $kind ) {
			$this->output->failure(
				'Unknown --kind "' . $raw . '". Use one of: '
				. \implode( ', ', \array_map( static fn ( HistoryKind $option ): string => $option->value, HistoryKind::cases() ) ) . '.'
			);
		}

		return $kind;
	}

	/**
	 * `--limit` for the audit, clamped to the ceiling.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @return int
	 */
	private function auditLimit( array $assoc ): int {
		if ( ! isset( $assoc['limit'] ) || '' === $assoc['limit'] ) {
			return self::DEFAULT_AUDIT_LIMIT;
		}

		if ( ! \is_numeric( $assoc['limit'] ) ) {
			$this->output->failure( '--limit must be a number.' );
		}

		return \max( 1, \min( self::MAX_AUDIT_ROWS, (int) $assoc['limit'] ) );
	}

	/**
	 * `--kind`, comments by default.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @return HistoryKind
	 */
	private function historyKind( array $assoc ): HistoryKind {
		$raw  = isset( $assoc['kind'] ) ? (string) $assoc['kind'] : HistoryKind::Comment->value;
		$kind = HistoryKind::tryFrom( $raw );

		if ( null === $kind ) {
			$this->output->failure(
				'Unknown --kind "' . $raw . '". Use one of: '
				. \implode( ', ', \array_map( static fn ( HistoryKind $option ): string => $option->value, HistoryKind::cases() ) ) . '.'
			);
		}

		return $kind;
	}

	/**
	 * `--limit` for `scan`: rows per batch, clamped to what one page can safely read.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @return int
	 */
	private function batchSize( array $assoc ): int {
		if ( ! isset( $assoc['limit'] ) || '' === $assoc['limit'] ) {
			return WpScanSession::BATCH;
		}

		if ( ! \is_numeric( $assoc['limit'] ) ) {
			$this->output->failure( '--limit must be a number.' );
		}

		return \max( 1, \min( WpHistorySource::MAX_LIMIT, (int) $assoc['limit'] ) );
	}

	/**
	 * `--limit`, clamped.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @return int
	 */
	private function limit( array $assoc ): int {
		if ( ! isset( $assoc['limit'] ) || '' === $assoc['limit'] ) {
			return self::DEFAULT_LIMIT;
		}

		if ( ! \is_numeric( $assoc['limit'] ) ) {
			$this->output->failure( '--limit must be a number.' );
		}

		return \max( 1, \min( self::MAX_LIMIT, (int) $assoc['limit'] ) );
	}

	/**
	 * Whether a boolean flag was passed (`--yes`, `--dry-run`).
	 *
	 * WP-CLI hands `--yes` over as `true`; a runtime call may pass a string.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @param string              $name Flag name.
	 * @return bool
	 */
	private function flag( array $assoc, string $name ): bool {
		$value = $assoc[ $name ] ?? false;

		return true === $value || \in_array( (string) $value, array( '1', 'true', 'on', 'yes' ), true );
	}
}
