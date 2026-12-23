<?php

namespace App\Support\Schedule;

use App\Jobs\RefreshExamResults;
use App\Models\StaffLocationSetting;
use App\Services\AutoBackupService;
use App\Services\FeeAccrualService;
use App\Services\ReportFileService;
use App\Services\StaffFace\FaceKioskService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Every job the school's server does once a day - the one list
 * (docs/design/web-scheduler-plan.md).
 *
 * Two things read it, so a task is written here once:
 *   - routes/console.php makes a Schedule entry of each, for a host that
 *     has cron (`schedule:run` every minute);
 *   - WebScheduleRunner, for the live host that has no cron at all: any page
 *     or API request, after its response, queues whatever is due.
 * Both claim the day's row in scheduled_runs first, so whichever comes first
 * runs the task and the other finds it taken.
 *
 * Every task here is safe to run late and safe to run again: a night the
 * server missed is caught up the next time anybody opens a page.
 *
 * Bound in the container (not static) so a test can put its own list in.
 */
class DailyTasks
{
    /** The times below are the school's clock. */
    public const TIMEZONE = 'Asia/Kolkata';

    /** @return list<DailyTask> */
    public function all(): array
    {
        return [
            // The fee module's two nightly passes, in the order they have to
            // run: bill whoever the roll gained, then post the day's fines and
            // concession gaps against what is now billed.
            // Students with a fee group follow the group (owner, 2026-11-18):
            // a head added since is billed, one taken out comes off the unpaid.
            // All three wait while an old fees import is going on (owner,
            // 2026-11-26: accrue and the import locked the same students'
            // rows), and accrue works a few seconds at a time, as the live
            // host cuts every request at 30 seconds.
            new DailyTask('fees:sync-groups', '00:50', __('Bring students in line with their fee group'), self::command('fees:sync-groups'), waitsForFeeImport: true),
            new DailyTask('fees:assign', '01:00', __('Bill students not on a fee list yet'), self::command('fees:assign'), waitsForFeeImport: true),
            new DailyTask('fees:accrue', '01:10', __('Post late fees and concessions due'), self::accrueInSteps(), after: 'fees:assign', waitsForFeeImport: true),

            // A built report is kept for a week; making it again takes seconds.
            new DailyTask('reports:prune', '01:30', __('Delete report files older than a week'), function (): ?string {
                $removed = app(ReportFileService::class)->prune();

                return $removed === 0 ? __('No old report files.') : __('Deleted :count old report file(s).', ['count' => $removed]);
            }),

            // The exam read model, rebuilt whole every night (PROJECT_PLAN 8.5).
            new DailyTask('exams:refresh-results', '02:00', __('Rebuild the exam result summary'), function (): ?string {
                app()->call([new RefreshExamResults, 'handle']);

                return null;
            }, queue: ReportFileService::QUEUE),

            // Librarians: one summary of their late books (LIBRARY_PLAN.md §8, L-15).
            new DailyTask('library:overdue-check', '07:00', __('Tell librarians about late books'), self::command('library:overdue-check')),

            // Parents with a confirmed appointment today get one push
            // (docs/design/appointments-plan.md §6.3). Run twice, it sends once.
            new DailyTask('appointments:remind', '07:00', __("Remind parents of today's appointments"), self::command('appointments:remind')),

            // Monthly expenses due today ring the accounts staff's bell (M10-28).
            new DailyTask('accounts:recurring-due', '08:00', __('Remind accounts of expenses due today'), self::command('accounts:recurring-due')),

            // Admission enquiries' morning reminder (front-desk-module.md §4.6, M23-26).
            new DailyTask('enquiries:remind', '08:00', __('Remind staff of enquiry follow ups'), self::command('enquiries:remind')),

            // Staff attendance by location (staff-location-attendance-plan.md
            // §7.4): days still "in" are checked out at the school end time,
            // half an hour after it; old locations leave the in / out log.
            new DailyTask('attendance:location-auto-checkout', self::locationCheckOutTime(), __('Check out staff still "in" at school end'), self::command('attendance:location-auto-checkout')),
            new DailyTask('attendance:location-prune', '03:10', __('Clear old locations from the staff in / out log'), self::command('attendance:location-prune')),

            // Staff face attendance (staff-face-kiosk-contract.md 3): scan
            // photos older than "Keep scan photos" are deleted (the log rows
            // stay), the face prints of staff who left, and old QR codes.
            // Face days still "in" are closed by the auto check-out above.
            new DailyTask('attendance:face-prune', '03:20', __('Delete old face scan photos and faces of staff who left'), function (): ?string {
                $done = app(FaceKioskService::class)->prune();

                return __('Deleted :photos old scan photo(s), :faces face(s) of staff who left, :codes old QR code(s).', ['photos' => $done['photos'], 'faces' => $done['faces'], 'codes' => $done['codes']]);
            }),

            // Auto backup (owner, 2026-12-22): all the databases saved as a
            // .zip on this server at the time super admin sets on School
            // details, old ones deleted. Only while it is switched on.
            ...self::autoBackup(),
        ];
    }

    /**
     * The auto backup task, at its time from School details; none while it
     * is off.
     *
     * @return list<DailyTask>
     */
    public static function autoBackup(): array
    {
        $settings = app(AutoBackupService::class)->settings();

        if (! $settings['enabled']) {
            return [];
        }

        return [new DailyTask('database:backup', $settings['time'], __('Save a database backup on this server'), self::backupInSteps())];
    }

    /**
     * The auto backup a few seconds a step (AutoBackupService), so no one job
     * outlives the host's 30-second limit.
     *
     * @return Closure(?array<string, mixed>): (string|DailyTaskStep)
     */
    public static function backupInSteps(): Closure
    {
        return function (?array $cursor = null): string|DailyTaskStep {
            $backups = app(AutoBackupService::class);
            $cursor ??= $backups->start();

            try {
                $cursor = $backups->step($cursor);
            } catch (Throwable $e) {
                $backups->abandon($cursor);

                throw $e;
            }

            return $cursor['done']
                ? __('Saved :file.', ['file' => $cursor['file']])
                : new DailyTaskStep($cursor, $backups->progress($cursor));
        };
    }

    /**
     * School end time + 30 minutes from Settings -> Attendance by location,
     * as "HH:MM"; 18:00 when there is no setting yet (or no table, before
     * the migration has run).
     */
    public static function locationCheckOutTime(): string
    {
        try {
            $end = StaffLocationSetting::query()->value('school_end_time');
        } catch (QueryException) {
            $end = null;
        }

        if (! is_string($end) || preg_match('/^(\d{2}):(\d{2})/', $end, $m) !== 1) {
            return '18:00';
        }

        $minutes = min(23 * 60 + 59, (int) $m[1] * 60 + (int) $m[2] + 30);

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    public function find(string $name): ?DailyTask
    {
        foreach ($this->all() as $task) {
            if ($task->name === $name) {
                return $task;
            }
        }

        return null;
    }

    /**
     * An artisan command as a task: what it printed is the note, and a
     * non-zero exit is a failure with the command's own words.
     *
     * @return Closure(): ?string
     */
    public static function command(string $command): Closure
    {
        return function () use ($command): ?string {
            $code = Artisan::call($command);
            $output = trim(Artisan::output());

            if ($code !== 0) {
                throw new RuntimeException(self::note($output) ?? "{$command} stopped with exit code {$code}.");
            }

            return self::note($output);
        };
    }

    /**
     * fees:accrue as steps of FeeAccrualService::STEP_SECONDS each, so no
     * one job outlives the host's time limit or the queue's retry_after.
     *
     * @return Closure(?array<string, mixed>): (string|DailyTaskStep)
     */
    public static function accrueInSteps(): Closure
    {
        return function (?array $cursor = null): string|DailyTaskStep {
            $accrual = app(FeeAccrualService::class);
            $cursor = $accrual->step($cursor ?? $accrual->start(now()->toDateString()), FeeAccrualService::STEP_SECONDS);

            if (! $accrual->finished($cursor)) {
                return new DailyTaskStep($cursor, $accrual->progress($cursor));
            }

            $lines = $accrual->summary($cursor);

            return $lines === [] ? __('Nothing is outstanding — nothing to accrue.') : Str::limit(implode(' ', $lines), 300);
        };
    }

    /**
     * A command's output as one short line for the status table: without the
     * console's INFO / WARN badges, progress bars and dot leaders.
     */
    public static function note(string $output): ?string
    {
        $lines = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            // A progress bar redraws itself with carriage returns: "1/1 [====] 100%".
            if (preg_match('/\d+\/\d+\s*\[[=>\-\s]*\]/', $line) === 1) {
                continue;
            }

            $line = (string) preg_replace('/^\s*(INFO|WARN|WARNING|ERROR|DONE)\s+/', '', $line);
            $line = (string) preg_replace('/\s*\.{3,}\s*/', ': ', $line);
            $line = trim($line);

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines === [] ? null : Str::limit(implode(' ', $lines), 300);
    }
}
