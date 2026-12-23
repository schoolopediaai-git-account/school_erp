<?php

use App\Http\Controllers\QueueTickController;
use App\Jobs\ImportFeePaymentsInBackground;
use App\Jobs\RunDailyTask;
use App\Livewire\Settings\SchoolProfile;
use App\Models\AcademicSession;
use App\Models\FeePaymentImportRun;
use App\Models\Role;
use App\Models\ScheduledRun;
use App\Models\School;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Queue\BackgroundWork;
use App\Support\Queue\SelfTick;
use App\Support\Queue\WebQueueRunner;
use App\Support\Schedule\DailyTask;
use App\Support\Schedule\DailyTasks;
use App\Support\Schedule\DailyTaskStep;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 | The ERP's own cron (owner, 2026-11-25): the site opens its own cron link
 | while queued work waits, on or off on Settings -> School details, where the
 | background work's status shows too. Off by default (owner, 2026-12-04):
 | an import still keeps itself going until it ends, nothing else does.
 */

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    $this->user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $this->opened = [];
    SelfTick::$openUsing = function (string $url) {
        $this->opened[] = $url;
    };
    Cache::forget(SelfTick::PENDING);
    Cache::forget(SelfTick::LAST);
});

afterEach(function () {
    SelfTick::$openUsing = null;
});

/** A job waiting on a queue that nobody can run now (the queue is busy elsewhere). */
function waitingJob(string $queue = 'imports'): void
{
    DB::table('jobs')->insert([
        'queue' => $queue, 'payload' => '{}', 'attempts' => 0,
        'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp(),
    ]);
}

it('is off on a new school', function () {
    expect(app(SelfTick::class)->on())->toBeFalse()
        ->and((bool) $this->school->fresh()->self_tick)->toBeFalse();
});

it('opens its own cron link once, until that visit arrives', function () {
    $this->school->update(['self_tick' => true]);
    $tick = app(SelfTick::class);

    $tick->kick();
    $tick->kick();
    expect($this->opened)->toBe([QueueTickController::url()]);

    $tick->arrived();
    $tick->kick();
    expect($this->opened)->toHaveCount(2);
});

it('starts any work put on the queue once the request is over, once a request', function () {
    $this->school->update(['self_tick' => true]);

    // Another queue (not worked from the web) starts nothing.
    Queue::connection('database')->pushOn('mail', new ImportFeePaymentsInBackground(999997));
    app()->terminate();
    expect($this->opened)->toBe([]);

    // Any import or report: a job on a queue the web runner works.
    Queue::connection('database')->pushOn('imports', new ImportFeePaymentsInBackground(999999));
    Queue::connection('database')->pushOn('reports', new ImportFeePaymentsInBackground(999998));
    expect($this->opened)->toBe([]);

    app()->terminate();
    expect($this->opened)->toBe([QueueTickController::url()]);
});

it('opens nothing when off and no import waits', function () {
    waitingJob('default');
    waitingJob('reports');

    app(SelfTick::class)->kick();

    expect($this->opened)->toBe([])
        ->and(app(SelfTick::class)->on())->toBeFalse();
});

it('when off, starts an import by itself but not a report', function () {
    Queue::connection('database')->pushOn('reports', new ImportFeePaymentsInBackground(999998));
    app()->terminate();
    expect($this->opened)->toBe([]);

    Queue::connection('database')->pushOn('imports', new ImportFeePaymentsInBackground(999999));
    app()->terminate();
    expect($this->opened)->toBe([QueueTickController::url()]);
});

it('when off, keeps visiting while an import waits and stops once only other work is left', function () {
    $lock = Cache::lock(WebQueueRunner::LOCK, 60);
    expect($lock->get())->toBeTrue();

    // A daily task waits, no import: the chain stops here.
    waitingJob('default');
    $this->get(QueueTickController::url())->assertOk();
    expect($this->opened)->toBe([]);

    // An import waits: the next visit is sent.
    waitingJob('imports');
    $this->get(QueueTickController::url())->assertOk();
    expect($this->opened)->toBe([QueueTickController::url()]);
    $lock->release();
});

it('Restart sends one visit even when off', function () {
    Queue::fake();

    Livewire::actingAs($this->user)->test(SchoolProfile::class)
        ->call('restartBackgroundWork')
        ->assertHasNoErrors();

    expect($this->opened)->toBe([QueueTickController::url()]);
});

it('hands on to the next visit while jobs still wait, and stops when the queue is empty', function () {
    $this->school->update(['self_tick' => true]);

    // Nothing waiting: the visit ends there.
    $this->get(QueueTickController::url())->assertOk();
    expect($this->opened)->toBe([])
        ->and(Cache::get(SelfTick::LAST))->toBeArray();

    // A job waiting while a page is working the queue: the next visit is sent.
    waitingJob();
    $lock = Cache::lock(WebQueueRunner::LOCK, 60);
    expect($lock->get())->toBeTrue();

    $this->get(QueueTickController::url())->assertOk();
    expect($this->opened)->toBe([QueueTickController::url()]);
    $lock->release();
});

it('switches it on and off on School details, and shows how the background work stands', function () {
    waitingJob();

    $page = Livewire::actingAs($this->user)->test(SchoolProfile::class)
        ->assertSet('selfTick', false)
        ->assertSee('Background work')
        ->assertSee('Jobs waiting')
        ->assertSeeHtml('data-queue-waiting>1');

    $page->set('selfTick', true)->call('save')->assertHasNoErrors();
    expect((bool) $this->school->fresh()->self_tick)->toBeTrue();

    $page->set('selfTick', false)->call('save')->assertHasNoErrors();
    expect((bool) $this->school->fresh()->self_tick)->toBeFalse();
});

it('restarts failed and stuck work, and today\'s daily tasks that did not finish', function () {
    Queue::fake();
    $today = now()->toDateString();

    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['uuid' => 'x', 'displayName' => 'Lost', 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => []]),
        'exception' => 'App\Jobs\RunDailyTask has been attempted too many times.', 'failed_at' => now(),
    ]);
    // Reserved by a request the host cut off, five minutes ago.
    $stuck = DB::table('jobs')->insertGetId([
        'queue' => 'imports', 'payload' => '{}', 'attempts' => 1,
        'reserved_at' => now()->subMinutes(5)->getTimestamp(), 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp(),
    ]);
    ScheduledRun::create(['name' => 'fees:accrue', 'ran_on' => $today, 'status' => ScheduledRun::FAILED, 'message' => 'Lock wait timeout exceeded', 'finished_at' => now()]);
    ScheduledRun::create(['name' => 'fees:assign', 'ran_on' => $today, 'status' => ScheduledRun::DONE, 'finished_at' => now()]);

    Livewire::actingAs($this->user)->test(SchoolProfile::class)
        ->call('restartBackgroundWork')
        ->assertHasNoErrors();

    $accrue = ScheduledRun::where('name', 'fees:accrue')->first();
    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->where('id', $stuck)->value('reserved_at'))->toBeNull()
        ->and(DB::table('jobs')->where('id', $stuck)->value('attempts'))->toBe(0)
        ->and($accrue->status)->toBe(ScheduledRun::QUEUED)
        ->and($accrue->message)->toBeNull()
        ->and(ScheduledRun::where('name', 'fees:assign')->value('status'))->toBe(ScheduledRun::DONE)
        ->and($this->opened)->toBe([QueueTickController::url()]);
    Queue::assertPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:accrue');
    Queue::assertNotPushed(RunDailyTask::class, fn (RunDailyTask $job) => $job->task === 'fees:assign');
});

it('stops all background work after the confirm box', function () {
    $today = now()->toDateString();
    waitingJob();
    $import = FeePaymentImportRun::query()->create([
        'school_id' => $this->school->id, 'academic_session_id' => AcademicSession::query()->value('id'),
        'original_name' => 'old-fees.xlsx', 'path' => 'x.xlsx', 'run_file' => 'x.json', 'status' => FeePaymentImportRun::WAITING,
    ]);
    ScheduledRun::create(['name' => 'fees:accrue', 'ran_on' => $today, 'status' => ScheduledRun::QUEUED, 'started_at' => now()]);

    Livewire::actingAs($this->user)->test(SchoolProfile::class)
        ->call('$set', 'confirmingQueueStop', true)
        ->assertSee('Stop all background work?')
        ->call('stopBackgroundWork')
        ->assertSet('confirmingQueueStop', false);

    $accrue = ScheduledRun::where('name', 'fees:accrue')->first();
    expect(DB::table('jobs')->count())->toBe(0)
        ->and($import->fresh()->status)->toBe(FeePaymentImportRun::STOPPED)
        ->and($accrue->status)->toBe(ScheduledRun::FAILED)
        ->and($accrue->message)->toBe('Stopped by '.$this->user->name.'.');
});

it('lets a step that was running when Stop was pressed queue nothing after itself', function () {
    Queue::fake();
    $today = now()->toDateString();
    ScheduledRun::create(['name' => 'fees:accrue', 'ran_on' => $today, 'status' => ScheduledRun::QUEUED, 'started_at' => now()]);
    $this->app->instance(DailyTasks::class, new class extends DailyTasks
    {
        public function all(): array
        {
            return [new DailyTask('fees:accrue', '01:10', 'Accrue', function () {
                // Stop is pressed while this step works.
                app(BackgroundWork::class)->stop('Admin');

                return new DailyTaskStep(['done' => 1], 'Step 1 done.');
            })];
        }
    });

    app()->call([new RunDailyTask('fees:accrue', $today), 'handle']);

    expect(ScheduledRun::where('name', 'fees:accrue')->value('message'))->toBe('Stopped by Admin.');
    Queue::assertNothingPushed();
});
