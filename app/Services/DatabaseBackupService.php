<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;

/**
 * The whole ERP's data as SQL (owner, 2026-12-19), for the Auto backup on
 * Settings -> School details (AutoBackupService), which replaced the
 * download-in-the-browser card on 2026-12-22.
 *
 * Written in short steps: the live host ends a request at 30 seconds, and
 * mysqldump cannot be relied on there. Each step returns a piece of SQL and
 * the place the next step starts from; AutoBackupService appends the pieces
 * to one .sql file a database.
 *
 * Every database the ERP uses is covered - main, staff chat, E-library and
 * games, gallery - and one database shared by several of them is taken once.
 * Each is its own .sql file with no database name inside: it goes into
 * whichever database is chosen at import, never silently over the live one.
 *
 * The steps are not one snapshot. A backup taken while people are working can
 * hold a row whose partner was saved a moment later.
 *
 * Tables only: the ERP has no views, triggers or stored routines.
 */
class DatabaseBackupService
{
    /** The config/database.php connections that hold the ERP's data; null is the default one. */
    private const CONNECTIONS = [null, 'chat', 'smartclass', 'gallery'];

    /** Passing contents: the table is made, its rows are left out. */
    private const STRUCTURE_ONLY = ['cache', 'cache_locks', 'sessions'];

    private const ROWS_PER_READ = 500;

    /** One INSERT stays well under a 1 MB max_allowed_packet. */
    private const INSERT_BYTES = 256 * 1024;

    /** A step ends at whichever comes first. */
    private const STEP_BYTES = 3 * 1024 * 1024;

    private const STEP_SECONDS = 6;

    /**
     * @return list<array{connection: string, name: string, tables: int}>
     */
    public function databases(): array
    {
        $found = [];

        foreach (self::CONNECTIONS as $name) {
            $connection = DB::connection($name);
            $key = implode('|', [$connection->getConfig('host'), $connection->getConfig('port'), $connection->getDatabaseName()]);

            $found[$key] ??= [
                'connection' => $connection->getName(),
                'name' => $connection->getDatabaseName(),
                'tables' => count($this->tables($connection->getPdo())),
            ];
        }

        return array_values($found);
    }

    /**
     * One piece of one database's file. $from null starts the file; a null
     * next says it is complete.
     *
     * @param  array{table: string, after?: int|string|null}|null  $from
     * @return array{sql: string, next: array{table: string, after: string|null}|null, done: int}
     */
    public function step(string $connectionName, ?array $from): array
    {
        if (! in_array($connectionName, array_column($this->databases(), 'connection'), true)) {
            throw new InvalidArgumentException('Not a database of this ERP.');
        }

        $connection = DB::connection($connectionName);
        $pdo = $connection->getPdo();
        $tables = $this->tables($pdo);
        $index = $from === null ? 0 : array_search($from['table'], $tables, true);

        if ($index === false) {
            throw new InvalidArgumentException('No such table.');
        }

        $after = $from['after'] ?? null;
        $sql = $from === null ? $this->head($connection->getDatabaseName()) : '';
        $stopAt = microtime(true) + self::STEP_SECONDS;

        // TIMESTAMP columns are written in UTC and the file says so, so they
        // come back right on a server in any time zone. Put back afterwards:
        // the rest of the request uses this same connection.
        $zone = $pdo->query('SELECT @@session.time_zone')->fetchColumn();
        $pdo->exec("SET time_zone = '+00:00'");

        try {
            while ($index < count($tables)) {
                [$piece, $after] = $this->read($pdo, $tables[$index], $after, $stopAt, self::STEP_BYTES - strlen($sql));
                $sql .= $piece;

                if ($after === null) {
                    $index++;
                }

                if (strlen($sql) >= self::STEP_BYTES || microtime(true) >= $stopAt) {
                    break;
                }
            }
        } finally {
            $pdo->exec('SET time_zone = '.$pdo->quote($zone));
        }

        $finished = $index >= count($tables);

        return [
            'sql' => $finished ? $sql.$this->foot() : $sql,
            // Text, not a number: the browser rounds very large numbers.
            'next' => $finished ? null : ['table' => $tables[$index], 'after' => $after === null ? null : (string) $after],
            'done' => $index,
        ];
    }

    /**
     * A table from $after on, until it ends or the step is full. $after is
     * null at the start (the table itself is written first) and null again
     * when the table is finished.
     *
     * @return array{0: string, 1: int|string|null}
     */
    private function read(PDO $pdo, string $table, int|string|null $after, float $stopAt, int $room): array
    {
        $name = $this->identifier($table);
        $sql = '';

        if ($after === null) {
            $create = $pdo->query("SHOW CREATE TABLE {$name}")->fetch(PDO::FETCH_NUM)[1];
            $sql = "\n-- Table {$name}\nDROP TABLE IF EXISTS {$name};\n{$create};\n";
        }

        if (in_array($table, self::STRUCTURE_ONLY, true)) {
            return [$sql, null];
        }

        $columns = array_values(array_filter(
            $pdo->query("SHOW COLUMNS FROM {$name}")->fetchAll(PDO::FETCH_ASSOC),
            // A generated column works itself out again; naming it is refused.
            fn (array $column) => ! preg_match('/\b(STORED|VIRTUAL|PERSISTENT) GENERATED\b/i', $column['Extra']),
        ));
        $binary = array_map(fn (array $column) => (bool) preg_match('/^(binary|varbinary|(tiny|medium|long)?blob)/i', $column['Type']), $columns);
        $list = implode(', ', array_map(fn (array $column) => $this->identifier($column['Field']), $columns));
        $insert = "INSERT INTO {$name} ({$list}) VALUES\n";

        $primary = array_keys(array_filter($columns, fn (array $column) => $column['Key'] === 'PRI'));
        // A single whole-number key is walked by value: quick at any depth,
        // and a row added or removed meanwhile moves nothing. The rest by position.
        $walk = count($primary) === 1 && preg_match('/^(tiny|small|medium|big)?int/i', $columns[$primary[0]]['Type'])
            ? $primary[0]
            : null;
        $order = $primary === []
            ? $list
            : implode(', ', array_map(fn (int $i) => $this->identifier($columns[$i]['Field']), $primary));

        do {
            $where = $walk !== null && $after !== null ? " WHERE {$order} > ".$this->whole($after) : '';
            $offset = $walk === null ? ' OFFSET '.$this->whole($after ?? 0) : '';
            $rows = $pdo->query("SELECT {$list} FROM {$name}{$where} ORDER BY {$order} LIMIT ".self::ROWS_PER_READ.$offset)
                ->fetchAll(PDO::FETCH_NUM);

            $statement = '';
            foreach ($rows as $row) {
                $values = [];
                foreach ($row as $i => $value) {
                    $values[] = $this->literal($pdo, $value, $binary[$i]);
                }
                $tuple = '('.implode(', ', $values).')';

                if ($statement !== '' && strlen($statement) + strlen($tuple) > self::INSERT_BYTES) {
                    $sql .= $insert.$statement.";\n";
                    $statement = '';
                }
                $statement .= ($statement === '' ? '' : ",\n").$tuple;
            }
            if ($statement !== '') {
                $sql .= $insert.$statement.";\n";
            }

            if (count($rows) < self::ROWS_PER_READ) {
                return [$sql, null];
            }

            $after = $walk !== null ? end($rows)[$walk] : (int) $after + count($rows);
        } while (strlen($sql) < $room && microtime(true) < $stopAt);

        return [$sql, $after];
    }

    private function literal(PDO $pdo, mixed $value, bool $binary): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_int($value) => (string) $value,
            // All the digits: a plain cast keeps only 14.
            is_float($value) => var_export($value, true),
            $binary => $value === '' ? "''" : '0x'.bin2hex($value),
            default => $pdo->quote($value),
        };
    }

    /** A place comes back from the browser, so only a whole number goes into the SQL. */
    private function whole(int|string $value): string
    {
        if (! preg_match('/^-?\d{1,20}$/D', (string) $value)) {
            throw new InvalidArgumentException('Not a place in a table.');
        }

        return (string) $value;
    }

    private function identifier(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /** @return list<string> */
    private function tables(PDO $pdo): array
    {
        return $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    }

    private function head(string $database): string
    {
        return implode("\n", [
            '-- School ERP database backup',
            '-- Database: '.$database,
            '-- ERP version: '.config('app.version'),
            '-- Taken: '.now()->format('d/m/Y H:i:s'),
            '--',
            '-- Importing this REPLACES the tables of the same name in the database you import it into.',
            '',
            'SET NAMES utf8mb4;',
            "SET time_zone = '+00:00';",
            "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';",
            'SET FOREIGN_KEY_CHECKS = 0;',
            'SET UNIQUE_CHECKS = 0;',
            '',
        ]);
    }

    private function foot(): string
    {
        return "\nSET UNIQUE_CHECKS = 1;\nSET FOREIGN_KEY_CHECKS = 1;\n\n-- Backup complete\n";
    }
}
