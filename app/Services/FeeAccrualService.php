<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\FeeDemand;
use App\Models\Student;
use App\Support\Activity\ActivityContext;
use App\Support\Fees\Money;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * fees:accrue's work, done a few students at a time.
 *
 * Owner, 2026-11-26: the live log showed a whole school's accrue run as one
 * queued job, minutes long, on a host that cuts requests at 30 seconds. A
 * second worker took the job up again ("attempted too many times") while
 * the first was still going, and the first then waited on the old fees
 * import's locks until MySQL gave up ("Lock wait timeout exceeded").
 *
 * So a run is a cursor: the sessions to go through (fixed when the run
 * starts), where it has got to, and the totals so far. step() carries it on
 * for a few seconds and hands it back; the daily task queues the next step
 * with it, and the artisan command runs every step at once.
 *
 * A student whose fee rows another piece of work has locked is not waited
 * on for long (LOCK_WAIT_SECONDS) and does not stop the run: it is counted
 * as busy and left for the next run. Each student is one transaction, so a
 * student left out has nothing half posted.
 *
 * @phpstan-type Totals array{concession: float, fine: float, touched: int, busy: int}
 * @phpstan-type Cursor array{on: string, sessions: list<int>, at: int, after: int, done: int, totals: array<int, Totals>}
 */
class FeeAccrualService
{
    use DetectsConcurrencyErrors;

    /** How long one daily-task step works: well inside the live host's 30 seconds. */
    public const STEP_SECONDS = 10;

    /** How long a student's fee rows are waited on when other work has them locked. */
    public const LOCK_WAIT_SECONDS = 5;

    /** Students read from the database at a time. */
    private const BATCH = 50;

    public function __construct(private FeeCalculationService $calculator) {}

    /**
     * A new run for the day $on: every session that still has an open bill
     * line (a last-year line still owing must not keep an old figure,
     * owner 2026-11-24), or only $sessionId.
     *
     * @return Cursor
     */
    public function start(string $on, ?int $sessionId = null): array
    {
        $sessions = $sessionId !== null
            ? AcademicSession::query()->whereKey($sessionId)->pluck('id')
            : AcademicSession::query()
                ->whereIn('id', FeeDemand::query()->where('status', FeeDemand::OPEN)->distinct()->pluck('academic_session_id'))
                ->orderBy('starts_on')
                ->orderBy('id')
                ->pluck('id');

        return [
            'on' => $on,
            'sessions' => $sessions->map(fn ($id) => (int) $id)->values()->all(),
            'at' => 0,
            'after' => 0,
            'done' => 0,
            'totals' => [],
        ];
    }

    /** @param  Cursor  $cursor */
    public function finished(array $cursor): bool
    {
        return $cursor['at'] >= count($cursor['sessions']);
    }

    /**
     * Carry the run on for up to $seconds (null: to the end), at least one
     * student each call.
     *
     * @param  Cursor  $cursor
     * @return Cursor
     */
    public function step(array $cursor, ?float $seconds = null): array
    {
        $until = $seconds === null ? null : microtime(true) + $seconds;

        // So every entry this run posts says where it came from.
        app(ActivityContext::class)->on('fees:accrue');

        $restore = $this->shortLockWait();

        try {
            $first = true;

            while (! $this->finished($cursor)) {
                $sessionId = $cursor['sessions'][$cursor['at']];

                $studentIds = FeeDemand::query()
                    ->where('academic_session_id', $sessionId)
                    ->where('status', FeeDemand::OPEN)
                    ->where('student_id', '>', $cursor['after'])
                    ->distinct()
                    ->orderBy('student_id')
                    ->limit(self::BATCH)
                    ->pluck('student_id');

                if ($studentIds->isEmpty()) {
                    $cursor['at']++;
                    $cursor['after'] = 0;

                    continue;
                }

                foreach ($studentIds as $id) {
                    if (! $first && $until !== null && microtime(true) >= $until) {
                        return $cursor;
                    }

                    $first = false;
                    $this->accrueOne($cursor, $sessionId, (int) $id);
                    $cursor['after'] = (int) $id;
                    $cursor['done']++;
                }
            }
        } finally {
            $restore();
        }

        return $cursor;
    }

    /**
     * One line per session, for the command's output and the Daily tasks
     * table.
     *
     * @param  Cursor  $cursor
     * @return list<string>
     */
    public function summary(array $cursor): array
    {
        $names = AcademicSession::query()->whereIn('id', $cursor['sessions'])->pluck('name', 'id');
        $lines = [];

        foreach ($cursor['sessions'] as $sessionId) {
            $name = (string) ($names[$sessionId] ?? "Session {$sessionId}");
            $totals = $cursor['totals'][$sessionId] ?? null;

            if ($totals === null) {
                $lines[] = sprintf('%s: nothing is outstanding — nothing to accrue.', $name);

                continue;
            }

            $line = sprintf(
                '%s: posted %s in concessions and %s in late fees (a minus is a figure taken off), across %d students.',
                $name,
                Money::rupees($totals['concession']),
                Money::rupees($totals['fine']),
                $totals['touched'],
            );

            if ($totals['busy'] > 0) {
                $line .= sprintf(' %d student(s) were busy with other fee work and are left for the next run.', $totals['busy']);
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /** @param  Cursor  $cursor */
    public function progress(array $cursor): string
    {
        return sprintf('Working: %d student(s) done so far.', $cursor['done']);
    }

    /** @param  Cursor  $cursor */
    private function accrueOne(array &$cursor, int $sessionId, int $studentId): void
    {
        $cursor['totals'][$sessionId] ??= ['concession' => 0.0, 'fine' => 0.0, 'touched' => 0, 'busy' => 0];
        $totals = &$cursor['totals'][$sessionId];

        $student = Student::find($studentId);

        if ($student === null) {
            return;
        }

        try {
            $posted = $this->calculator->refresh($student, $cursor['on'], $sessionId);
        } catch (Throwable $e) {
            // Another piece of work (an import, a collection) has this
            // student's fee rows: their transaction rolled back whole, and
            // the next run picks them up.
            if (! $this->causedByConcurrencyError($e)) {
                throw $e;
            }

            $totals['busy']++;

            return;
        }

        // Up or down: a late fee cut after a concession, or a concession
        // taken back, is a change too (owner, 2026-11-24).
        if (abs($posted['concession']) > 0.004 || abs($posted['fine']) > 0.004) {
            $totals['touched']++;
        }

        $totals['concession'] += $posted['concession'];
        $totals['fine'] += $posted['fine'];
    }

    /**
     * Wait LOCK_WAIT_SECONDS, not MySQL's 50, for a row another transaction
     * holds; the returned closure puts the connection's own setting back.
     *
     * @return Closure(): void
     */
    private function shortLockWait(): Closure
    {
        $db = DB::connection();

        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return fn () => null;
        }

        try {
            $old = (int) ($db->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS w')->w ?? 50);
            $db->statement('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);
        } catch (Throwable) {
            return fn () => null;
        }

        return function () use ($db, $old): void {
            try {
                $db->statement('SET SESSION innodb_lock_wait_timeout = '.max(1, $old));
            } catch (Throwable) {
                // The connection went away; a new one starts with the server's default.
            }
        };
    }
}
