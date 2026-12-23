<?php

use App\Models\Guardian;
use App\Models\Library\LibraryIssue;
use App\Models\Role;
use App\Models\User;
use App\Notifications\LibraryBookReminder;
use App\Notifications\LibraryOverdue;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibraryOverdueService;
use App\Services\StudentService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SetsUpLibrary;

/*
| The morning check (L-15): one summary per librarian per library per day,
| only for books at or past the alert days, never twice; and the parent's
| reminder reaching the app through /api/v1/notifications.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-08-20 10:00'));
    $this->setUpLibrary();

    $this->asha = $this->libraryStaff('Asha');
    $this->binu = $this->libraryStaff('Binu');
    $this->chetan = $this->libraryStaff('Chetan');
    $this->ashaUser = $this->libraryUser('librarian', $this->asha);
    $this->binuUser = $this->libraryUser('librarian', $this->binu);
    $this->chetanUser = $this->libraryUser('librarian', $this->chetan);

    // Primary: Asha and Binu. Senior: Chetan.
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha, $this->binu]);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI'], [$this->chetan]);

    $members = app(LibraryMembershipService::class);
    $circulation = app(LibraryCirculationService::class);
    $copies = $this->bookWithCopies($this->primary, 'Panchatantra', 3)->values();
    $this->seniorCopy = $this->bookWithCopies($this->senior, 'Wings of Fire', 1)->first();

    $this->riya = $this->libraryStudent('V', 'Riya');
    // 20 Aug, due 4 Sep: 34 days late on 8 Oct.
    $this->late = $circulation->issue($members->memberFor($this->primary, $this->riya), [$copies[0], $copies[1]]);

    // 25 Sep, due 10 Oct: senior's only book is not late at all.
    $this->travelTo(Carbon::parse('2026-09-25 10:00'));
    $circulation->issue($members->memberFor($this->senior, $this->libraryStudent('VI', 'Zoya')), [$this->seniorCopy]);

    $this->travelTo(Carbon::parse('2026-10-08 07:00'));
});

it('tells each librarian of a library with alert-late books once, and nobody else', function () {
    $sent = app(LibraryOverdueService::class)->notifyLibrarians();

    expect($sent)->toBe(2)
        ->and($this->ashaUser->notifications()->count())->toBe(1)
        ->and($this->binuUser->notifications()->count())->toBe(1)
        ->and($this->chetanUser->notifications()->count())->toBe(0)
        ->and($this->admin->notifications()->count())->toBe(0);

    $note = $this->ashaUser->notifications()->sole();
    expect($note->type)->toBe(LibraryOverdue::class)
        ->and($note->data['title'])->toBe('2 library books are very late (more than 30 days)')
        ->and($note->data['library_id'])->toBe($this->primary->id)
        ->and($note->data['url'])->toBe('/library/overdue?band=alert&library='.$this->primary->id)
        ->and($note->data['on'])->toBe('2026-10-08');
});

it('sends nothing twice on the same day, and again the next morning', function () {
    $overdue = app(LibraryOverdueService::class);

    expect($overdue->notifyLibrarians())->toBe(2)
        ->and($overdue->notifyLibrarians())->toBe(0)
        ->and($this->ashaUser->notifications()->count())->toBe(1);

    $this->travelTo(Carbon::parse('2026-10-09 07:00'));
    expect($overdue->notifyLibrarians())->toBe(2)
        ->and($this->ashaUser->notifications()->count())->toBe(2);
});

it('sends nothing when no book is at the alert days, even with books past due', function () {
    $this->primary->update(['due_alert_days' => 40]);

    expect(app(LibraryOverdueService::class)->notifyLibrarians())->toBe(0)
        ->and($this->ashaUser->notifications()->count())->toBe(0);
});

it('skips a switched-off library and a blocked librarian', function () {
    $this->binuUser->forceFill(['blocked_at' => now()])->save();
    expect(app(LibraryOverdueService::class)->notifyLibrarians())->toBe(1);

    $this->travelTo(Carbon::parse('2026-10-09 07:00'));
    $this->primary->update(['is_active' => false]);
    expect(app(LibraryOverdueService::class)->notifyLibrarians())->toBe(0);
});

it('runs from the daily command and is scheduled at seven in the morning, Indian time', function () {
    expect(Artisan::call('library:overdue-check'))->toBe(0)
        ->and($this->ashaUser->notifications()->count())->toBe(1);

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains((string) $e->command, 'library:overdue-check'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 7 * * *')
        ->and($event->timezone)->toBe('Asia/Kolkata');
});

it('puts the parent’s reminder where the parent app reads it', function () {
    $student = $this->riya->fresh();
    $student->forceFill(['family_id' => app(StudentService::class)->newFamily($student->school_id)->id])->saveQuietly();
    $parent = User::factory()->create(['role_id' => Role::query()->where('code', 'parent')->value('id')]);
    Guardian::create([
        'school_id' => $student->school_id, 'family_id' => $student->family_id, 'student_id' => $student->id,
        'relationship_id' => app(LookupCatalogue::class)->id('relationship', 'MOTHER'),
        'name' => 'Rita Sen', 'mobile' => '9830000001', 'user_id' => $parent->id,
    ]);

    $result = app(LibraryOverdueService::class)->remind($this->primary, LibraryIssue::query()->where('library_id', $this->primary->id)->get());
    expect($result)->toBe(['sent' => 2, 'already' => 0, 'unreachable' => 0]);

    Sanctum::actingAs($parent, ['*']);
    $this->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonPath('data.0.kind', 'library.reminder')
        ->assertJsonCount(2, 'data');

    expect($parent->notifications()->first()->type)->toBe(LibraryBookReminder::class);
});

it('reminds a member of staff about their own late book', function () {
    $neha = $this->libraryStaff('Neha');
    $nehaUser = $this->libraryUser('teacher', $neha);
    $copy = $this->bookWithCopies($this->primary, 'Gitanjali', 1)->first();

    $this->travelTo(Carbon::parse('2026-09-01 10:00'));
    $issue = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->primary, $neha), [$copy])->first();
    $this->travelTo(Carbon::parse('2026-10-08 10:00'));

    expect(app(LibraryOverdueService::class)->remind($this->primary, [$issue->fresh()]))->toBe(['sent' => 1, 'already' => 0, 'unreachable' => 0])
        ->and($nehaUser->notifications()->sole()->data['title'])->toBe('Please return the library book');
});
