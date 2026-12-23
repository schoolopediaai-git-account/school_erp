<?php

namespace App\Support\Database;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;

/**
 * Records every statement that changes the database while a piece of work
 * runs here, so the same change can be replayed on another copy of the same
 * database (the live school's) as one SQL script.
 *
 * A row is inserted here with an id the database picked; on the other copy
 * the id must be the same, because later statements name it (a receipt
 * line's receipt, a voucher line's voucher). So every insert into a table
 * with an auto-increment id is written with its id spelled out. That only
 * holds while the other copy is the same as this one was - which is what
 * the guard at the top of the script checks (script()).
 *
 * Left out: the framework's own working tables (cache, sessions, the queue)
 * and, by choice, nothing else. A table listed in $looseIds is written
 * without ids - it is only ever appended to and nothing points at its rows
 * (the activity log), so the other copy may have moved on there.
 *
 * MySQL / MariaDB only.
 */
final class StatementRecorder
{
    /** Never replayed: the framework's own scratch tables. */
    private const NOISE = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring', 'pulse_entries', 'pulse_aggregates', 'pulse_values'];

    /** @var list<array{table: string, kind: string, sql: string}> */
    private array $statements = [];

    /** @var array<string, bool> */
    private array $autoId = [];

    /** @var array<string, array{count: int, max: int|null}> */
    private array $before = [];

    private bool $recording = false;

    private bool $inside = false;

    /** @param  list<string>  $looseIds */
    public function __construct(private readonly array $looseIds = ['activity_logs']) {}

    /** Take the row count and highest id of every table, then start listening. */
    public function start(): void
    {
        $this->before = $this->snapshot();
        $this->statements = [];

        // Read up front: a query between an insert and ROW_COUNT() would reset it.
        $this->autoId = [];
        foreach (DB::select("SELECT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'id' AND EXTRA LIKE '%auto_increment%'") as $row) {
            $this->autoId[(string) $row->t] = true;
        }

        $this->recording = true;

        Event::listen(QueryExecuted::class, fn (QueryExecuted $query) => $this->record($query));
    }

    public function stop(): void
    {
        $this->recording = false;
    }

    /** @return list<array{table: string, kind: string, sql: string}> */
    public function statements(): array
    {
        return $this->statements;
    }

    /** @return array<string, array{count: int, max: int|null}> */
    public function before(): array
    {
        return $this->before;
    }

    /**
     * Row count and highest id of every base table.
     *
     * @return array<string, array{count: int, max: int|null}>
     */
    public function snapshot(): array
    {
        $tables = DB::select("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME");
        $out = [];

        foreach ($tables as $row) {
            $table = (string) $row->t;
            $hasId = DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'id'", [$table])->n > 0;
            $stats = DB::selectOne($hasId ? "SELECT COUNT(*) AS c, MAX(`id`) AS m FROM `{$table}`" : "SELECT COUNT(*) AS c, NULL AS m FROM `{$table}`");
            $out[$table] = ['count' => (int) $stats->c, 'max' => $stats->m !== null ? (int) $stats->m : null];
        }

        return $out;
    }

    /**
     * The script: a header, the guard, then every statement in one
     * transaction.
     *
     * @param  list<string>  $guardTables  checked as well as every table written to
     * @param  array<string, string>  $extraChecks  label => SQL condition that must hold
     */
    public function script(string $header, array $guardTables = [], array $extraChecks = []): string
    {
        $written = array_values(array_unique(array_column($this->statements, 'table')));
        $guarded = array_values(array_diff(array_unique([...$written, ...$guardTables]), $this->looseIds));
        sort($guarded);

        $checks = [];
        foreach ($guarded as $table) {
            $was = $this->before[$table] ?? null;

            if ($was === null) {
                throw new RuntimeException("No snapshot of {$table}.");
            }

            $checks[$table] = $was['max'] === null
                ? sprintf('(SELECT COUNT(*) FROM `%s`) = %d', $table, $was['count'])
                : sprintf('(SELECT COUNT(*) FROM `%s`) = %d AND (SELECT COALESCE(MAX(`id`), 0) FROM `%s`) = %d', $table, $was['count'], $table, $was['max']);
        }
        $checks += $extraChecks;

        $lines = [$header, '', 'SET NAMES utf8mb4;', ''];
        $lines[] = '-- ---------------------------------------------------------------- guard';
        $lines[] = '-- Each SELECT below returns one row when the check holds. When it does';
        $lines[] = '-- not, its subquery returns two rows, MySQL/MariaDB stops with';
        $lines[] = '-- "Subquery returns more than 1 row" and nothing after it runs.';

        foreach ($checks as $label => $condition) {
            $lines[] = sprintf('-- %s', $label);
            $lines[] = sprintf('SELECT (SELECT 1 UNION ALL SELECT 1 FROM DUAL WHERE NOT (%s)) AS `guard_ok`;', $condition);
        }

        $lines[] = '';
        $lines[] = '-- ---------------------------------------------------------------- changes';
        $lines[] = 'START TRANSACTION;';
        $lines[] = '';

        foreach ($this->statements as $statement) {
            $lines[] = $statement['sql'].';';
        }

        $lines[] = '';
        $lines[] = 'COMMIT;';
        $lines[] = '';

        return implode("\n", $lines);
    }

    // -------------------------------------------------------------- internal

    private function record(QueryExecuted $query): void
    {
        if (! $this->recording || $this->inside) {
            return;
        }

        $sql = ltrim($query->sql);

        if (! preg_match('/^(insert|update|delete|replace)\b/i', $sql)) {
            return;
        }

        if (! preg_match('/^(?:insert(?:\s+ignore)?\s+into|replace\s+into|update|delete\s+from)\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m)) {
            throw new RuntimeException('Cannot tell which table this changes: '.$sql);
        }

        $table = $m[1];

        if (in_array($table, self::NOISE, true)) {
            return;
        }

        $kind = strtolower((string) strtok($sql, ' '));
        $bindings = $query->bindings;

        if ($kind === 'insert' && ! in_array($table, $this->looseIds, true) && $this->hasAutoId($table)) {
            if (stripos($sql, 'on duplicate key') !== false) {
                throw new RuntimeException("An upsert into {$table} cannot be replayed with fixed ids: {$sql}");
            }

            $this->inside = true;
            try {
                $last = DB::selectOne('SELECT ROW_COUNT() AS n, LAST_INSERT_ID() AS id');
            } finally {
                $this->inside = false;
            }

            if ((int) $last->n > 0) {
                [$sql, $bindings] = $this->withIds($sql, $bindings, (int) $last->id, (int) $last->n);
            }
            // An INSERT IGNORE that inserted nothing is kept as it is: the
            // other copy has the same row, so it inserts nothing there too.
        }

        $raw = $query->connection->query()->getGrammar()
            ->substituteBindingsIntoRawSql($sql, $query->connection->prepareBindings($bindings));

        $this->statements[] = ['table' => $table, 'kind' => $kind, 'sql' => $raw];
    }

    /**
     * The insert with `id` first in its column list and each row's id first
     * in its values, from $first up.
     *
     * @param  array<int|string, mixed>  $bindings
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function withIds(string $sql, array $bindings, int $first, int $rows): array
    {
        if (! preg_match('/^(insert(?:\s+ignore)?\s+into\s+`?[A-Za-z0-9_]+`?\s*)\((.*?)\)\s*values\s*(.*)$/is', $sql, $m)) {
            throw new RuntimeException('Cannot read this insert: '.$sql);
        }

        if (preg_match('/`id`/', $m[2])) {
            return [$sql, array_values($bindings)];
        }

        $columns = count(explode(',', $m[2]));
        $bindings = array_values($bindings);

        if (count($bindings) !== $columns * $rows || substr_count($m[3], '?') !== count($bindings)) {
            throw new RuntimeException("Insert has {$rows} row(s) of {$columns} columns but ".count($bindings).' values: '.$sql);
        }

        $tuples = [];
        $values = [];
        for ($r = 0; $r < $rows; $r++) {
            $tuples[] = '('.implode(', ', array_fill(0, $columns + 1, '?')).')';
            $values[] = $first + $r;
            array_push($values, ...array_slice($bindings, $r * $columns, $columns));
        }

        return [$m[1].'(`id`, '.$m[2].') values '.implode(', ', $tuples), $values];
    }

    private function hasAutoId(string $table): bool
    {
        return $this->autoId[$table] ?? false;
    }
}
