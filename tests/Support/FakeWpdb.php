<?php
/**
 * Test double: a tiny `$wpdb` that understands the plugin's own SQL shapes.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

/**
 * Not a SQL engine: it recognises the exact statements the plugin issues, which is enough to test
 * behaviour (and to assert that only hashes ever reach the database).
 */
final class FakeWpdb {

	/**
	 * Table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';

	/**
	 * Options table name.
	 *
	 * @var string
	 */
	public string $options = 'wp_options';

	/**
	 * Executed statements, in order.
	 *
	 * @var list<string>
	 */
	public array $queries = array();

	/**
	 * Per-query answers: substring of the statement => rows it returns.
	 *
	 * @var array<string,list<array<string,mixed>>>
	 */
	public array $queryResults = array();

	/**
	 * Inserted rows per table.
	 *
	 * @var array<string, list<array<string,mixed>>>
	 */
	public array $inserted = array();

	/**
	 * Suppression rows: hash => [kind, expires].
	 *
	 * @var array<string, array{kind:string, expires:string|null}>
	 */
	public array $suppressions = array();

	/**
	 * Canned `get_var()` response; when null the suppression table is consulted.
	 *
	 * @var string|null
	 */
	public ?string $nextVar = null;

	/**
	 * Rows deleted by the last DELETE.
	 *
	 * @var int
	 */
	public int $lastDeleted = 0;

	/**
	 * Rate-limit counter rows: option name => value.
	 *
	 * @var array<string,int>
	 */
	public array $optionRows = array();

	/**
	 * Value `LAST_INSERT_ID()` answers with (session-local in MySQL).
	 *
	 * @var int
	 */
	public int $lastInsertId = 0;

	/**
	 * Stand-in for the options table's AUTO_INCREMENT: keeps `lastInsertId` honest across inserts.
	 *
	 * @var int
	 */
	private int $autoIncrement = 1000;

	/**
	 * Optional callback run once, before the first counter increment lands.
	 *
	 * Lets a test slip a second "concurrent" request into the middle of the first one (T9.11).
	 *
	 * @var callable|null
	 */
	public $interleave = null;

	/**
	 * Charset collation used by migrations.
	 *
	 * @return string
	 */
	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	/**
	 * Minimal prepare(): substitutes placeholders and quotes strings.
	 *
	 * @param string $query SQL with placeholders.
	 * @param mixed  ...$args Values.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		$escaped = \array_map(
			// Mirrors $wpdb->prepare(): `%d` leaves a bare number, `%s` a quoted string, and a PHP
			// null becomes an empty string rather than SQL NULL.
			static fn ( $value ): string => match ( true ) {
				\is_int( $value ), \is_float( $value ) => (string) $value,
				\is_string( $value ) => "'" . \addslashes( $value ) . "'",
				default => "''",
			},
			$args
		);

		return \vsprintf( \str_replace( array( '%s', '%d' ), '%s', $query ), $escaped );
	}

	/**
	 * Escapes LIKE wildcards in a literal prefix.
	 *
	 * @param string $text Literal.
	 * @return string
	 */
	public function esc_like( string $text ): string {
		return \addcslashes( $text, '_%\\' );
	}

	/**
	 * Executes a statement.
	 *
	 * @param string $query SQL.
	 * @return int
	 */
	public function query( string $query ): int {
		$this->queries[] = $query;

		if ( 1 === \preg_match( '/^INSERT (?:IGNORE )?INTO (\S+)/i', $query, $matches ) ) {
			return $this->handleInsert( $query );
		}

		if ( 1 === \preg_match( "/^UPDATE \S+ SET option_value = LAST_INSERT_ID\\(option_value \\+ 1\\) WHERE option_name = '([^']+)'/i", $query, $matches ) ) {
			return $this->handleCounterUpdate( $matches[1] );
		}

		if ( 1 === \preg_match( '/^DELETE FROM (\S+)/i', $query ) ) {
			return $this->handleDelete( $query );
		}

		return 0;
	}

	/**
	 * Row `get_row()` answers with, or null (the default every migration relies on).
	 *
	 * @var array<string,mixed>|null
	 */
	public ?array $nextRow = null;

	/**
	 * Returns a single row: the configured one, or none — which is what migrations expect.
	 *
	 * @param string $query SQL.
	 * @return array<string,mixed>|null
	 */
	public function get_row( string $query ): ?array {
		$this->queries[] = $query;

		return $this->nextRow;
	}

	/**
	 * Returns a single value.
	 *
	 * @param string $query SQL.
	 * @return string|null
	 */
	public function get_var( string $query ): ?string {
		$this->queries[] = $query;

		if ( \str_contains( $query, 'LAST_INSERT_ID()' ) ) {
			return (string) $this->lastInsertId;
		}

		if ( null !== $this->nextVar ) {
			return $this->nextVar;
		}

		if ( 1 !== \preg_match( "/subject_hash = '([a-f0-9]+)'/", $query, $hash ) ) {
			return null;
		}

		$row = $this->suppressions[ $hash[1] ] ?? null;

		if ( null === $row ) {
			return '0';
		}

		if ( null !== $row['expires'] && 1 === \preg_match( "/expires_at > '([^']+)'/", $query, $now ) && $row['expires'] <= $now[1] ) {
			return '0';
		}

		return '1';
	}

	/**
	 * Returns rows.
	 *
	 * @param string $query SQL.
	 * @param string $output Output format constant.
	 * @return array<int,array<string,mixed>>
	 */
	public function get_results( string $query, string $output = 'OBJECT' ): array {
		unset( $output );
		$this->queries[] = $query;

		foreach ( $this->queryResults as $needle => $rows ) {
			if ( \str_contains( $query, $needle ) ) {
				return $rows;
			}
		}

		return array(
			array(
				'action' => 'block',
				'total'  => '3',
			),
			array(
				'action' => 'review',
				'total'  => '1',
			),
		);
	}

	/**
	 * Inserts a row.
	 *
	 * @param string              $table Table name.
	 * @param array<string,mixed> $data Row.
	 * @return int
	 */
	public function insert( string $table, array $data ): int {
		$this->inserted[ $table ][] = $data;

		return 1;
	}

	/**
	 * Handles the suppression upsert.
	 *
	 * @param string $query SQL.
	 * @return int
	 */
	private function handleInsert( string $query ): int {
		if ( \str_contains( $query, 'option_name' ) ) {
			return $this->handleCounterInsert( $query );
		}

		// WpDecisionLog writes with a prepared INSERT (ADR-057). Parse the row back into columns, so the
		// unit suite keeps asserting on real values — hashes, never addresses — and a test can still
		// prove that a refused write was not recorded as written.
		if ( 1 === \preg_match(
			"/^INSERT INTO (\\S*antispam_decisions) \\(created_at, kind, action, score, reasons, subject_hash, subject_kind, content_hash, detectors, would_action\\) VALUES \\('([^']*)', '([^']*)', '([^']*)', (\\d+), '([^']*)', '([^']*)', '([^']*)', '([^']*)', '([^']*)', '([^']*)'\\)/i",
			$query,
			$row
		) ) {
			$this->inserted[ $row[1] ][] = array(
				'created_at'   => $row[2],
				'kind'         => $row[3],
				'action'       => $row[4],
				'score'        => (int) $row[5],
				'reasons'      => $row[6],
				'subject_hash' => $row[7],
				'subject_kind' => $row[8],
				'content_hash' => $row[9],
				'detectors'    => $row[10],
				'would_action' => $row[11],
			);

			return 1;
		}

		if ( 1 !== \preg_match( "/VALUES \('([a-f0-9]+)', '([a-z]+)', '([a-z_]+)', '([^']+)', (NULL|'([^']+)')\)/", $query, $matches ) ) {
			return 0;
		}

		$this->suppressions[ $matches[1] ] = array(
			'kind'    => $matches[2],
			'expires' => 'NULL' === $matches[5] ? null : ( $matches[6] ?? null ),
		);

		return 1;
	}

	/**
	 * Handles the counter increment (the row already exists).
	 *
	 * Mirrors MySQL: one row affected, and `LAST_INSERT_ID(expr)` carries the post-increment value
	 * back to the caller. A missing row affects nothing and leaves `LAST_INSERT_ID()` alone.
	 *
	 * @param string $name Option name.
	 * @return int Rows affected.
	 */
	private function handleCounterUpdate( string $name ): int {
		$hook = $this->interleave;

		if ( null !== $hook ) {
			$this->interleave = null;
			$hook();
		}

		if ( ! \array_key_exists( $name, $this->optionRows ) ) {
			return 0;
		}

		++$this->optionRows[ $name ];
		$this->lastInsertId = $this->optionRows[ $name ];

		return 1;
	}

	/**
	 * Handles the insert that opens a fresh window.
	 *
	 * Mirrors MySQL, including the trap that cost the adapter a round: on a plain INSERT the new
	 * row's AUTO_INCREMENT id lands in `LAST_INSERT_ID()`, **not** the `1` we wrote into the value
	 * column. Code that reads it back after an insert gets a row id; the adapter must not need it.
	 *
	 * @param string $query Prepared SQL.
	 * @return int Rows affected: 1 inserted, 0 ignored as duplicate.
	 */
	private function handleCounterInsert( string $query ): int {
		if ( 1 !== \preg_match( "/VALUES \('([^']+)', 1, 'no'\)/", $query, $matches ) ) {
			return 0;
		}

		$name = $matches[1];

		if ( \array_key_exists( $name, $this->optionRows ) ) {
			return 0;
		}

		$this->optionRows[ $name ] = 1;
		$this->lastInsertId        = ++$this->autoIncrement;

		return 1;
	}

	/**
	 * Handles deletes: bucket rows when the statement names `option_name`, suppression rows otherwise.
	 *
	 * @param string $query SQL.
	 * @return int Deleted rows.
	 */
	private function handleDelete( string $query ): int {
		if ( \str_contains( $query, 'option_name' ) ) {
			return $this->handleOptionDelete( $query );
		}

		$deleted            = \count( $this->suppressions );
		$this->suppressions = array();
		$this->lastDeleted  = $deleted;

		return $deleted;
	}

	/**
	 * Deletes rate-limit rows by exact name or by LIKE prefix.
	 *
	 * @param string $query Prepared SQL.
	 * @return int Deleted rows.
	 */
	private function handleOptionDelete( string $query ): int {
		if ( 1 === \preg_match( "/option_name LIKE '([^']+)'/", $query, $matches ) ) {
			$needle = \str_replace( array( '\\', '%' ), '', $matches[1] );
			$hits   = 0;

			foreach ( \array_keys( $this->optionRows ) as $name ) {
				if ( \str_starts_with( $name, $needle ) ) {
					unset( $this->optionRows[ $name ] );
					++$hits;
				}
			}

			return $hits;
		}

		if ( 1 === \preg_match( "/option_name = '([^']+)'/", $query, $matches ) ) {
			unset( $this->optionRows[ $matches[1] ] );

			return 1;
		}

		return 0;
	}
}
