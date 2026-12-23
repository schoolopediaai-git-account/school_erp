<?php

namespace App\Services\Chatbot\Query;

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use Throwable;

/**
 * Runs one chatbot query for one person - walls 2, 3 and 4 of
 * chatbot-rag-plan.md §5.
 *
 *   wall 2  SqlChecker again, against this person's menu (a saved query is
 *           checked on every replay, so a hand-edited row cannot slip by);
 *   wall 3  one CTE per dataset the query reads, from that dataset's
 *           source() for this person - school, session, soft deletes, on the
 *           roll, their classes - put in front of the query, so the ds_
 *           names Claude wrote can only ever mean those rows;
 *   wall 4  a SELECT-only user (connection chatbot_readonly, when
 *           DB_READONLY_USERNAME is set) and always a READ ONLY transaction
 *           that is rolled back, with a 5 s statement limit chosen by the
 *           server: MariaDB `SET STATEMENT max_statement_time=5 FOR`, MySQL
 *           the `MAX_EXECUTION_TIME(5000)` hint.
 *
 * When the connection is already inside a transaction (a caller's, or a
 * test's), a READ ONLY one cannot be started without committing it, so the
 * query runs between a SAVEPOINT and ROLLBACK TO it instead. The checker
 * allows nothing that writes either way.
 *
 * Never throws for a bad query: the result says ok=false with a short
 * English reason safe to show Claude - never a database message, which can
 * quote row values.
 */
final class QueryRunner
{
    public const TIMEOUT_SECONDS = 5.0;

    private float $timeout = self::TIMEOUT_SECONDS;

    public function __construct(
        private readonly DatasetCatalogue $catalogue,
        private readonly SqlChecker $checker,
    ) {}

    /** A shorter statement limit - for the timeout test only. */
    public function withTimeout(float $seconds): self
    {
        $copy = clone $this;
        $copy->timeout = max(0.001, $seconds);

        return $copy;
    }

    /**
     * Wall 2 again, wall 3 (CTEs from menu datasets' source()), wall 4
     * (read-only, 5 s). Never throws for a bad query.
     *
     * @param  array<string, mixed>  $slots  see QueryParams::resolve
     */
    public function run(User $user, bool $isParent, string $sql, array $slots): QueryResult
    {
        try {
            return $this->execute($user, $isParent, $sql, $slots);
        } catch (Throwable $e) {
            Log::warning('Chatbot query failed to run', ['error' => $e::class]);

            return QueryResult::failed('the query could not be run.');
        }
    }

    /** @param  array<string, mixed>  $slots */
    private function execute(User $user, bool $isParent, string $sql, array $slots): QueryResult
    {
        $menu = $this->catalogue->menu($user, $isParent);

        if ($menu === []) {
            return QueryResult::failed('this person may not query any dataset.');
        }

        $check = $this->checker->check($sql, $menu);

        if (! $check->ok) {
            Log::info('Chatbot query refused', ['reason' => $check->reason]);

            return QueryResult::failed((string) $check->reason);
        }

        $values = QueryParams::resolve($slots);
        [$positional, $names] = SqlChecker::positional($check->sql);
        $bindings = [];

        foreach ($names as $name) {
            if (! array_key_exists($name, $values)) {
                return QueryResult::failed('a value is needed for :'.$name.' ('.$this->slotFor($name).').', $check->datasets, $check->hash);
            }
        }

        // Wall 3: the person's own rows behind each ds_ name.
        $ctes = [];

        foreach ($check->datasets as $name) {
            $dataset = $menu[$name];
            $source = $dataset->source($user);
            $ctes[] = $name.' ('.implode(', ', $dataset->columnNames()).') AS ('.$source->toSql().')';
            array_push($bindings, ...$source->getBindings());
        }

        foreach ($names as $name) {
            $bindings[] = $values[$name];
        }

        $connection = $this->connection();
        $pdo = $connection->getPdo();
        $mariaDb = stripos((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;

        $query = 'WITH '.implode(', ', $ctes).' '.$this->hinted($positional, $mariaDb);

        if ($mariaDb) {
            $query = 'SET STATEMENT max_statement_time='.$this->seconds().' FOR '.$query;
        }

        // Wall 4: read only, and undone whatever happens.
        $nested = $connection->transactionLevel() > 0 || $pdo->inTransaction();
        $pdo->exec($nested ? 'SAVEPOINT chatbot_query' : 'START TRANSACTION READ ONLY');

        try {
            $statement = $pdo->prepare($query);
            $connection->bindValues($statement, $connection->prepareBindings($bindings));
            $statement->execute();

            $columns = [];

            for ($i = 0, $n = $statement->columnCount(); $i < $n; $i++) {
                $meta = $statement->getColumnMeta($i);
                $columns[] = (string) ($meta['name'] ?? 'column_'.($i + 1));
            }

            $rows = array_map(
                fn (array $row) => array_map(fn ($value) => is_scalar($value) || $value === null ? $value : (string) $value, array_values($row)),
                array_slice($statement->fetchAll(PDO::FETCH_NUM), 0, SqlChecker::MAX_ROWS),
            );
            $statement->closeCursor();
        } catch (PDOException $e) {
            return QueryResult::failed($this->reason($e), $check->datasets, $check->hash);
        } finally {
            try {
                $pdo->exec($nested ? 'ROLLBACK TO SAVEPOINT chatbot_query' : 'ROLLBACK');
            } catch (Throwable) {
                // The connection is gone; nothing was written.
            }
        }

        $count = count($rows);

        return new QueryResult(
            ok: true,
            error: null,
            columns: $columns,
            rows: $rows,
            count: $count,
            truncated: $count >= $check->limit,
            datasets: $check->datasets,
            hash: $check->hash,
        );
    }

    /** The SELECT-only connection when the school made one, else the default. */
    private function connection(): Connection
    {
        $readonly = (string) config('database.connections.chatbot_readonly.username', '') !== '';

        return DB::connection($readonly ? 'chatbot_readonly' : null);
    }

    /** MySQL's limit is an optimizer hint on the outer SELECT; MariaDB's goes in front (execute()). */
    private function hinted(string $sql, bool $mariaDb): string
    {
        if ($mariaDb) {
            return $sql;
        }

        $ms = (int) round($this->timeout * 1000);

        return (string) preg_replace('/^\s*SELECT\b/i', 'SELECT /*+ MAX_EXECUTION_TIME('.$ms.') */', $sql, 1);
    }

    private function seconds(): string
    {
        return rtrim(rtrim(number_format($this->timeout, 3, '.', ''), '0'), '.');
    }

    /** A short reason from the database error - its code only, never its text (it can quote row values). */
    private function reason(PDOException $e): string
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $name = preg_match("/'([A-Za-z0-9_.]{1,64})'/", (string) ($e->errorInfo[2] ?? ''), $m) === 1 ? $m[1] : null;

        return match ($code) {
            1969, 3024 => 'the query took too long (more than '.$this->seconds().' s); make it simpler.',
            1054 => 'unknown column'.($name ? ' '.$name : '').'.',
            1052 => 'column'.($name ? ' '.$name : '').' is ambiguous; put the alias in front of it.',
            1055 => 'every selected column that is not added up must be in GROUP BY.',
            1111 => 'COUNT, SUM and the like cannot be used in WHERE; use HAVING.',
            1241, 1242 => 'a subquery gives more than one column or row where one is needed.',
            1064 => 'the SQL has a syntax error.',
            default => 'the database refused the query (error '.$code.').',
        };
    }

    private function slotFor(string $param): string
    {
        return match ($param) {
            'month_start', 'month_end' => 'give month',
            'today' => 'always set',
            default => 'give '.$param,
        };
    }
}
