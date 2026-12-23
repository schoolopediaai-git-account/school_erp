<?php

namespace App\Support\Demo;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Watches the database while a demo seeder runs, so the rows it made can be
 * written out as SQL for another database (DemoSqlWriter).
 *
 * start() notes the highest id of every table; every row above it afterwards
 * is the seeder's. The statements themselves are kept too: which tables were
 * written, and every UPDATE of a row that was there before (a setting
 * switched, a number series moved) - those are not new rows, so the id
 * snapshot alone would miss them.
 */
class DemoRecorder
{
    /** @var array<string, int> table => highest id before the run */
    public array $maxBefore = [];

    /** @var list<array{sql: string, bindings: array<int, mixed>}> */
    public array $writes = [];

    /** @var array<int, array{series: string, session_key: int, last_value: int}> document_sequences rows before the run, by id */
    public array $sequencesBefore = [];

    private bool $on = false;

    private static bool $listening = false;

    public function start(): void
    {
        $this->maxBefore = [];
        foreach ($this->tablesWithId() as $table) {
            $this->maxBefore[$table] = (int) DB::table($table)->max('id');
        }

        $this->sequencesBefore = DB::table('document_sequences')->get(['id', 'series', 'session_key', 'last_value'])
            ->mapWithKeys(fn ($r) => [(int) $r->id => ['series' => (string) $r->series, 'session_key' => (int) $r->session_key, 'last_value' => (int) $r->last_value]])
            ->all();

        $this->writes = [];
        $this->on = true;

        if (! self::$listening) {
            self::$listening = true;
            DB::listen(function (QueryExecuted $query) {
                app(self::class)->heard($query);
            });
        }
    }

    public function stop(): void
    {
        $this->on = false;
    }

    public function heard(QueryExecuted $query): void
    {
        if (! $this->on || preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) !== 1) {
            return;
        }

        $this->writes[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    }

    /** @return list<string> tables written to, in the order first written */
    public function tablesWritten(): array
    {
        $tables = [];
        foreach ($this->writes as $write) {
            if (preg_match('/^\s*(?:insert(?:\s+ignore)?\s+into|update|delete\s+from|replace\s+into)\s+`?(\w+)`?/i', $write['sql'], $m) === 1) {
                $tables[$m[1]] = true;
            }
        }

        return array_keys($tables);
    }

    /** @return list<string> */
    public function tablesWithId(): array
    {
        $db = DB::connection()->getDatabaseName();

        return array_map(fn ($r) => (string) $r->t, DB::select(
            "select c.table_name as t from information_schema.columns c
             join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE'
             where c.table_schema = ? and c.column_name = 'id' order by c.table_name",
            [$db],
        ));
    }
}
