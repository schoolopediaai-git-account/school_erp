<?php

use App\Http\Middleware\RunDailyTasksAfterResponse;
use App\Jobs\RunDailyTask;
use App\Livewire\Settings\DailyTaskStatus;
use App\Models\AcademicSession;
use App\Models\FeePaymentImportRun;
use App\Models\Role;
use App\Models\ScheduledRun;
use App\Models\School;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Schedule\DailyTask;
use App\Support\Schedule\DailyTasks;
use App\Support\Schedule\DailyTaskStep;
use App\Support\Schedule\WebScheduleRunner;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
| The daily tasks without cron (docs/design/web-scheduler-plan.md): any web or
| API request, after its response, queues each task whose time has passed and
| that has not run today - once, whoever (cron or web) gets there first.
|
| The real tasks bill fees, so the list is swapped for one that only counts;
| the names are the real ones, because cron's Schedule entries (built from the
| real list in routes/console.php) look the task up again by name.
*/

beforeEach(function () {
    RunDailyTasksAfterResponse::$enabled = true;

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    $this->ran = new ArrayObject;
    $this->sessionSeen = new ArrayObject;
    $ran = $this->ran;
    $seen = $this->sessionSeen;
    $count = function (string $name) use ($ran, $seen): Closure {
        return function () use ($name, $ran, $seen): ?string {
            $ran[] = $name;
            $seen[$name] = app(SchoolContext::class)->sessionId();

            return "{$name} ran.";
        };
    };

    $this->app->instance(DailyTasks::class, new class($count) extends DailyTasks
    {
        public function __construct(private Closure $count) {}

        public function all(): array
        {
            return [
                new DailyTask('fees:assign', '01:00', 'Bill', ($this->count)('fees:assign')),
                new DailyTask('fees:accrue', '01:10', 'Accrue', ($this->count)('fees:accrue'), after: 'fees:assign'),
                new DailyTask('library:overdue-check', '07:00', 'Library', ($this->count)('library:overdue-check')),
                new DailyTask('broken', '07:00', 'Broken', function (): ?string {
                    throw new RuntimeException('The library table is missing.');
                }),
            ];
        }
    });

    // Each request below is a new five minutes unless a test says otherwise.
    $this->later = fn () => Cache::forget(WebScheduleRunner::CHECKED);
});

afterEach(function () {
    RunDailyTasksAfterResponse::$enabled = null;
});

/** The cron entry routes/console.php made for a task. */
function cronEntry(string $name): Event
{
    app(Kernel::class)->all();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => $e->description === 'daily-task:'.$name);
    expect($event)->not->toBeNull();

    return $event;
}

it('does nothing before a task\'s time', function () {
    $this->travelTo(Carbon::parse('2026-11-10 00:59', 'Asia/Kolkata'));

    $this->get('/login')->assertOk();

    expect($this->ran->getArrayCopy())->toBe([])
        ->and(ScheduledRun::count())->toBe(0);
});

it('runs a task once after its time, however many requests come', function () {
    $this->travelTo(Carbon::parse('2026-11-10 01:05', 'Asia/Kolkata'));

    $this->get('/login')->assertOk();
    ($this->later)();
    $this->get('/login')->assertOk();
    ($this->later)();
    $this->get('/login')->assertOk();

    expect($this->ran->getArrayCopy())->toBe(['fees:assign'])
        ->and(ScheduledRun::where('name', 'fees:assign')->value('status'))->toBe(ScheduledRun::DONE)
        ->and(ScheduledRun::where('name', 'fees:assign')->value('message'))->toBe('fees:assign ran.');

    // The next day it runs again - once, not once per missed day.
    $this->travelTo(Carbon::parse('2026-11-13 09:00', 'Asia/Kolkata'));
    ($this->later)();
    $this->get('/login')->assertOk();

    expect(array_count_values($this->ran->getArrayCopy())['fees:assign'])->toBe(2)
        ->and(ScheduledRun::where('name', 'fees:assign')->pluck('ran_on')->map->toDateString()->all())
        ->toBe(['2026-11-10', '2026-11-13']);
});

it('queues each due task once, and two requests in the same five minutes look once', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-11-10 07:30', 'Asia/Kolkata'));

    $this->get('/login')->assertOk();
    $this->get('/login')->assertOk();

    Queue::assertPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:assign');
    Queue::assertPushed(RunDailyTask::class, 3); // assign, library, broken - not accrue
    Queue::assertNotPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue');

    // Even past the five minutes, the claimed rows stop a second dispatch.
    ($this->later)();
    $this->get('/login')->assertOk();
    Queue::assertPushed(RunDailyTask::class, 3);
});

it('starts fees:accrue only after today\'s fees:assign has finished', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-11-10 02:00', 'Asia/Kolkata'));

    $this->get('/login')->assertOk();
    Queue::assertNotPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue');

    // Still on the queue: accrue keeps waiting.
    ($this->later)();
    $this->get('/login')->assertOk();
    Queue::assertNotPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue');

    // Yesterday's assign does not count for today.
    ScheduledRun::create(['name' => 'fees:assign', 'ran_on' => '2026-11-09', 'status' => ScheduledRun::DONE]);
    ($this->later)();
    $this->get('/login')->assertOk();
    Queue::assertNotPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue');

    ScheduledRun::where('name', 'fees:assign')->where('ran_on', '2026-11-10')->update(['status' => ScheduledRun::DONE, 'finished_at' => now()]);
    ($this->later)();
    $this->get('/login')->assertOk();
    Queue::assertPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue' && $job->ranOn === '2026-11-10');
});

it('runs assign then accrue in one go when the queue works them', function () {
    $this->travelTo(Carbon::parse('2026-11-10 06:00', 'Asia/Kolkata'));

    $this->get('/login')->assertOk();

    expect($this->ran->getArrayCopy())->toBe(['fees:assign', 'fees:accrue'])
        ->and(ScheduledRun::where('name', 'fees:accrue')->value('status'))->toBe(ScheduledRun::DONE);
});

it('runs a task once when cron gets there first, and once when the web does', function () {
    $this->travelTo(Carbon::parse('2026-11-10 01:00', 'Asia/Kolkata'));

    cronEntry('fees:assign')->run($this->app);
    $this->get('/login')->assertOk();
    cronEntry('fees:assign')->run($this->app);

    expect(array_count_values($this->ran->getArrayCopy())['fees:assign'])->toBe(1);

    // Next day the web is first; cron's entry finds the row taken.
    $this->travelTo(Carbon::parse('2026-11-11 01:00', 'Asia/Kolkata'));
    ($this->later)();
    $this->get('/login')->assertOk();
    cronEntry('fees:assign')->run($this->app);

    expect(array_count_values($this->ran->getArrayCopy())['fees:assign'])->toBe(2)
        ->and(ScheduledRun::where('name', 'fees:assign')->count())->toBe(2);
});

it('makes a cron entry of every daily task, from the same list', function () {
    app(Kernel::class)->all();
    $entries = collect(app(Schedule::class)->events())
        ->filter(fn (Event $e) => str_starts_with((string) $e->description, 'daily-task:'))
        ->mapWithKeys(fn (Event $e) => [substr((string) $e->description, 11) => $e->expression]);

    $real = collect((new DailyTasks)->all())->mapWithKeys(function (DailyTask $t) {
        [$h, $m] = explode(':', $t->time);

        return [$t->name => ((int) $m).' '.((int) $h).' * * *'];
    });

    expect($entries->all())->toEqual($real->all())
        ->and($real->keys()->all())->toContain('fees:assign', 'fees:accrue', 'reports:prune', 'exams:refresh-results',
            'library:overdue-check', 'accounts:recurring-due', 'enquiries:remind');
});

it('is started by an API request too', function () {
    $this->travelTo(Carbon::parse('2026-11-10 08:30', 'Asia/Kolkata'));

    $this->getJson('/api/v1/sign-in')->assertOk();

    expect($this->ran->getArrayCopy())->toContain('fees:assign', 'fees:accrue', 'library:overdue-check')
        ->and(ScheduledRun::count())->toBe(4);
});

it('runs as the system on the school\'s default session, not the visitor\'s chosen one', function () {
    $this->travelTo(Carbon::parse('2026-11-10 07:30', 'Asia/Kolkata'));
    $admin = User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Administrator'])->id,
        'academic_session_id' => $this->old->id,
    ]);

    $this->actingAs($admin)->get('/login');

    expect($this->sessionSeen['fees:assign'])->toBe($this->session->id)
        ->and($this->sessionSeen['fees:accrue'])->toBe($this->session->id);
});

it('records a failed task with its error, and the request still answers', function () {
    $this->travelTo(Carbon::parse('2026-11-10 07:30', 'Asia/Kolkata'));

    $this->get('/login')->assertOk();

    $broken = ScheduledRun::where('name', 'broken')->first();
    expect($broken->status)->toBe(ScheduledRun::FAILED)
        ->and($broken->message)->toBe('The library table is missing.')
        ->and($broken->finished_at)->not->toBeNull()
        // A failure does not stop the others.
        ->and(ScheduledRun::where('name', 'library:overdue-check')->value('status'))->toBe(ScheduledRun::DONE);
});

it('lets fees:accrue go once a stuck fees:assign is an hour old', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-11-10 06:00', 'Asia/Kolkata'));
    ScheduledRun::create(['name' => 'fees:assign', 'ran_on' => '2026-11-10', 'status' => ScheduledRun::QUEUED, 'started_at' => now()->subMinutes(30)]);

    $this->get('/login')->assertOk();
    Queue::assertNotPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue');

    $this->travelTo(Carbon::parse('2026-11-10 06:31', 'Asia/Kolkata'));
    ($this->later)();
    $this->get('/login')->assertOk();
    Queue::assertPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue');
});

it('shows each task\'s last run to the principal, and refuses a teacher and the admin', function () {
    $this->travelTo(Carbon::parse('2026-11-10 07:30', 'Asia/Kolkata'));
    $this->get('/login');

    // A System page: the principal's by default, never the admin's since
    // 2026-12-07 (a tick of its own on Permissions).
    $principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);
    $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Administrator'])->id]);
    $teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);

    Livewire::actingAs($principal)->test(DailyTaskStatus::class)
        ->assertOk()
        ->assertSee('Daily tasks')
        ->assertSee('fees:assign')
        ->assertSee('10/11/2026')
        ->assertSee('Done')
        ->assertSee('Failed')
        ->assertSee('The library table is missing.');

    Livewire::actingAs($teacher)->test(DailyTaskStatus::class)->assertForbidden();
    Livewire::actingAs($admin)->test(DailyTaskStatus::class)->assertForbidden();
});

it('shows Not run yet before the first run', function () {
    $principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    Livewire::actingAs($principal)->test(DailyTaskStatus::class)->assertOk()->assertSee('Not run yet');
});

it('turns a command\'s console output into one short note', function () {
    $output = "  INFO  1 student(s) to check.\n\n 0/1 [>---]   0%\r 1/1 [====] 100%\n\n  Would be billed ........ 0\n    Add a structure, then run this again.\n";

    expect(DailyTasks::note($output))->toBe('1 student(s) to check. Would be billed: 0 Add a structure, then run this again.')
        ->and(DailyTasks::note("\n  \n"))->toBeNull();
});

it('holds a fee task back while an old fees import is going on, and runs it once the import is over', function () {
    Queue::fake();
    // A sync queue cannot hold a job back (RunDailyTask::again()); live uses the database queue.
    config(['queue.default' => 'database']);
    $this->travelTo(Carbon::parse('2026-11-10 06:00', 'Asia/Kolkata'));
    $ran = $this->ran;
    $this->app->instance(DailyTasks::class, new class($ran) extends DailyTasks
    {
        public function __construct(private ArrayObject $ran) {}

        public function all(): array
        {
            return [new DailyTask('fees:accrue', '01:10', 'Accrue', function () {
                $this->ran[] = 'fees:accrue';

                return 'Accrued.';
            }, waitsForFeeImport: true)];
        }
    });

    $import = FeePaymentImportRun::query()->create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'original_name' => 'old-fees.xlsx', 'path' => 'x.xlsx', 'run_file' => 'x.json', 'status' => FeePaymentImportRun::WAITING,
    ]);
    ScheduledRun::create(['name' => 'fees:accrue', 'ran_on' => '2026-11-10', 'status' => ScheduledRun::QUEUED]);

    app()->call([new RunDailyTask('fees:accrue', '2026-11-10'), 'handle']);

    $row = ScheduledRun::where('name', 'fees:accrue')->first();
    expect($this->ran->getArrayCopy())->toBe([])
        ->and($row->status)->toBe(ScheduledRun::QUEUED)
        ->and($row->started_at)->toBeNull()
        ->and($row->message)->toBe('Waiting for the fee import to finish.');
    Queue::assertPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue' && $job->delay !== null);

    $import->update(['status' => FeePaymentImportRun::DONE]);
    app()->call([new RunDailyTask('fees:accrue', '2026-11-10'), 'handle']);

    expect($this->ran->getArrayCopy())->toBe(['fees:accrue'])
        ->and(ScheduledRun::where('name', 'fees:accrue')->value('status'))->toBe(ScheduledRun::DONE);
});

it('does not let an import nobody has moved for a while hold the fee tasks back', function () {
    $this->travelTo(Carbon::parse('2026-11-10 06:00', 'Asia/Kolkata'));
    $import = FeePaymentImportRun::query()->create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'original_name' => 'old-fees.xlsx', 'path' => 'x.xlsx', 'run_file' => 'x.json', 'status' => FeePaymentImportRun::WAITING,
    ]);
    expect(FeePaymentImportRun::anyGoingOn())->toBeTrue();

    $this->travel(11)->minutes();
    expect(FeePaymentImportRun::anyGoingOn())->toBeFalse();
});

it('works a long task one step per job, each carrying on from the last', function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-11-10 06:00', 'Asia/Kolkata'));
    $this->app->instance(DailyTasks::class, new class extends DailyTasks
    {
        public function all(): array
        {
            return [new DailyTask('fees:accrue', '01:10', 'Accrue', function (?array $cursor = null) {
                $done = ($cursor['done'] ?? 0) + 1;

                return $done < 3 ? new DailyTaskStep(['done' => $done], "Step {$done} done.") : 'All 3 steps done.';
            })];
        }
    });
    ScheduledRun::create(['name' => 'fees:accrue', 'ran_on' => '2026-11-10', 'status' => ScheduledRun::QUEUED]);

    app()->call([new RunDailyTask('fees:accrue', '2026-11-10'), 'handle']);

    $row = ScheduledRun::where('name', 'fees:accrue')->first();
    expect($row->status)->toBe(ScheduledRun::QUEUED)
        ->and($row->started_at)->not->toBeNull()
        ->and($row->message)->toBe('Step 1 done.');
    Queue::assertPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->cursor === ['done' => 1]);

    app()->call([new RunDailyTask('fees:accrue', '2026-11-10', ['done' => 1]), 'handle']);
    Queue::assertPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->cursor === ['done' => 2]);

    app()->call([new RunDailyTask('fees:accrue', '2026-11-10', ['done' => 2]), 'handle']);

    $row->refresh();
    expect($row->status)->toBe(ScheduledRun::DONE)
        ->and($row->message)->toBe('All 3 steps done.');
});

it('runs a job queued before steps existed, whose payload has no cursor', function () {
    $this->travelTo(Carbon::parse('2026-11-10 06:00', 'Asia/Kolkata'));
    ScheduledRun::create(['name' => 'fees:assign', 'ran_on' => '2026-11-10', 'status' => ScheduledRun::QUEUED]);

    // As 1.33.16 serialized it: task and ranOn only.
    $class = RunDailyTask::class;
    $job = unserialize(sprintf('O:%d:"%s":2:{s:4:"task";s:11:"fees:assign";s:5:"ranOn";s:10:"2026-11-10";}', strlen($class), $class));

    expect($job->cursor)->toBeNull();

    app()->call([$job, 'handle']);

    expect(ScheduledRun::where('name', 'fees:assign')->value('status'))->toBe(ScheduledRun::DONE);
});
