<?php

namespace App\Console\Commands;

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use App\Support\Demo\DemoAttendance;
use App\Support\Demo\DemoExams;
use App\Support\Demo\DemoFees;
use App\Support\Demo\DemoLibrary;
use App\Support\Demo\DemoManifest;
use App\Support\Lookups\LookupCatalogue;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Fill a demo database with a session's worth of attendance, an exam with
 * marks and a published result, fee receipts and library lending - made
 * from the students, classes, subjects and fee demands already there - so
 * Reports -> Students class-wise has something to show a client.
 *
 * Demo data only: refused unless APP_ENV is local or testing. Every area
 * goes through the domain's own services (attendance is bulk-inserted in
 * the shape AttendanceService writes, so no parent's phone is pushed), and
 * leaves alone what is already there, so a second run adds nothing.
 *
 * What it made is listed in a manifest (storage/app/demo-report-data.json);
 * `--fresh` takes exactly that away first - receipts are cancelled through
 * the collection service, never deleted.
 */
class DemoReportData extends Command
{
    protected $signature = 'demo:report-data
        {--school= : School id (default: the first school)}
        {--user= : User id the work is done as (default: the first super admin)}
        {--only=* : Only these areas: attendance, exams, fees, library}
        {--fresh : First remove what an earlier run of this command created}
        {--manifest= : Where the list of created rows is kept (default storage/app/demo-report-data.json)}';

    protected $description = 'Fill attendance, exams/results, fee receipts and library lending with demo data (local/testing only)';

    private const AREAS = ['attendance', 'exams', 'fees', 'library'];

    public function handle(SchoolContext $context): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->components->error('demo:report-data only runs where APP_ENV is local or testing (this is "'.app()->environment().'"). It writes made-up attendance, marks, receipts and library lending, which must never reach a real school.');

            return self::FAILURE;
        }

        $areas = array_values(array_intersect(self::AREAS, $this->option('only') ?: self::AREAS));

        if ($areas === []) {
            $this->components->error('Nothing to do. --only takes: '.implode(', ', self::AREAS).'.');

            return self::FAILURE;
        }

        $school = $this->option('school') ? School::query()->find((int) $this->option('school')) : School::query()->orderBy('id')->first();

        if ($school === null) {
            $this->components->error('No such school.');

            return self::FAILURE;
        }

        $this->useSchool($context, $school);
        $session = $context->session();

        if (! $session instanceof AcademicSession) {
            $this->components->error("{$school->name} has no current academic session.");

            return self::FAILURE;
        }

        $user = $this->actingUser();

        if ($user === null) {
            $this->components->error('No user to do the work as. Pass --user=<id> (a super admin or principal).');

            return self::FAILURE;
        }

        $before = Auth::user();
        Auth::setUser($user);
        app(ActivityContext::class)->on('demo:report-data');
        app(LookupCatalogue::class)->forget();

        $manifest = new DemoManifest($this->option('manifest') ?: storage_path('app/demo-report-data.json'), $school->id);
        $warnings = 0;
        $warn = function (string $message) use (&$warnings): void {
            $warnings++;

            if ($warnings <= 40) {
                $this->components->warn($message);
            }
        };

        $this->components->info("Demo report data for {$school->name}, session {$session->name}, as {$user->name}.");

        try {
            if ($this->option('fresh')) {
                $this->removeEarlier($areas, $manifest, $user->id);
            }

            $rows = [];

            foreach ($areas as $area) {
                $started = microtime(true);
                $this->components->task(ucfirst($area), function () use ($area, $session, $user, $manifest, $warn, &$rows) {
                    $result = match ($area) {
                        'attendance' => ['attendance' => app(DemoAttendance::class)->fill($session, $user->id, $manifest)],
                        'exams' => app(DemoExams::class)->fill($session, $user, $manifest, $warn),
                        'fees' => ['fee receipts' => app(DemoFees::class)->fill($session, $manifest, $warn)],
                        'library' => app(DemoLibrary::class)->fill($session, $manifest, $warn),
                    };

                    foreach ($result as $label => $row) {
                        $rows[] = [$label, $row['created'], $row['skipped'], $row['note']];
                    }
                });
                $this->line(sprintf('  <fg=gray>%s took %.1fs</>', $area, microtime(true) - $started));
            }
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());
            report($e);

            return self::FAILURE;
        } finally {
            $before ? Auth::setUser($before) : Auth::forgetUser();
            app(ActivityContext::class)->on(null);
        }

        $this->newLine();
        $this->table(['Area', 'Created', 'Already there', 'Detail'], $rows);

        if ($warnings > 0) {
            $this->components->warn("{$warnings} warnings".($warnings > 40 ? ' (first 40 shown)' : '').'.');
        }

        $this->components->info('Created rows are listed in '.$manifest->path().'.');

        return self::SUCCESS;
    }

    /** @param  list<string>  $areas */
    private function removeEarlier(array $areas, DemoManifest $manifest, int $userId): void
    {
        // The reverse of the order they are made in.
        foreach (array_reverse($areas) as $area) {
            $removed = match ($area) {
                'library' => app(DemoLibrary::class)->remove($manifest),
                'fees' => app(DemoFees::class)->remove($manifest),
                'exams' => app(DemoExams::class)->remove($manifest),
                'attendance' => app(DemoAttendance::class)->remove($manifest, $userId),
            };

            $this->components->twoColumnDetail("Removed earlier demo {$area}", (string) $removed);
        }
    }

    private function actingUser(): ?User
    {
        if ($this->option('user')) {
            return User::query()->find((int) $this->option('user'));
        }

        foreach (['super_admin', 'principal'] as $code) {
            $roleId = Role::query()->where('code', $code)->value('id');
            $user = $roleId ? User::query()->where('role_id', $roleId)->orderBy('id')->first() : null;

            if ($user !== null) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Point the school context at the chosen school. The context reads "the
     * first school" by itself (one school per database); --school names
     * another, so its private field is set from inside.
     */
    private function useSchool(SchoolContext $context, School $school): void
    {
        $context->forget();

        Closure::bind(function () use ($school) {
            $this->school = $school;
        }, $context, SchoolContext::class)();
    }
}
