<?php

use App\Livewire\Library\OverdueBooks;
use App\Models\ClassTeacher;
use App\Models\Guardian;
use App\Models\Library\LibraryIssue;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\UserAbility;
use App\Notifications\LibraryBookReminder;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibraryOverdueService;
use App\Services\StudentService;
use App\Support\Access\LibraryScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| Late books (L-14): the bands, the class and section filters, the screen
| scoped to the librarian's library, reminders to the parents (and only
| once a day), the Excel and the print. The clock is pinned to Thursday
| 8 October 2026; Primary lends for 15 days and alerts at 30 days late.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-08-20 10:00'));
    $this->setUpLibrary();

    $this->asha = $this->libraryStaff('Asha');
    $this->librarian = $this->libraryUser('librarian', $this->asha);
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V', 'VI'], [$this->asha]);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VII']);

    $this->sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->classes['VI']->sections()->attach([$this->sectionA->id => ['is_active' => true, 'school_id' => $this->school->id], $this->sectionB->id => ['is_active' => true, 'school_id' => $this->school->id]]);

    $members = app(LibraryMembershipService::class);
    $circulation = app(LibraryCirculationService::class);

    $this->riya = $this->libraryStudent('V', 'Riya');
    $this->kabir = $this->libraryStudent('VI', 'Kabir');
    $this->meera = $this->libraryStudent('VI', 'Meera');
    $this->meera->currentEnrollment->update(['section_id' => $this->sectionB->id]);
    $this->zoya = $this->libraryStudent('VII', 'Zoya');

    lateBooksParent($this->riya, 'Ravi Kumar', '9830011111');

    $copies = $this->bookWithCopies($this->primary, 'Panchatantra', 4)->values();
    $seniorCopy = $this->bookWithCopies($this->senior, 'Wings of Fire', 1)->first();

    // 20 Aug: due 4 Sep - 34 days late on 8 Oct (red).
    $this->riyaIssue = $circulation->issue($members->memberFor($this->primary, $this->riya), [$copies[0]])->first();
    $circulation->issue($members->memberFor($this->senior, $this->zoya), [$seniorCopy]);

    // 15 Sep: due 30 Sep - 8 days late (yellow).
    $this->travelTo(Carbon::parse('2026-09-15 10:00'));
    $this->kabirIssue = $circulation->issue($members->memberFor($this->primary, $this->kabir), [$copies[1]])->first();
    $this->meeraIssue = $circulation->issue($members->memberFor($this->primary, $this->meera), [$copies[2]])->first();

    // 1 Oct: due 16 Oct - not late.
    $this->travelTo(Carbon::parse('2026-10-01 10:00'));
    $circulation->issue($members->memberFor($this->primary, $this->libraryStudent('V', 'Tara')), [$copies[3]]);

    $this->travelTo(Carbon::parse('2026-10-08 10:00'));
    app(LibraryScope::class)->forget();
    $this->actingAs($this->librarian);
});

/** Give a student a father with a parent login, and return the login. */
function lateBooksParent(Student $student, string $name, string $mobile): User
{
    $student = $student->fresh();

    if (! $student->family_id) {
        $student->forceFill(['family_id' => app(StudentService::class)->newFamily($student->school_id)->id])->saveQuietly();
    }

    $user = User::factory()->create(['role_id' => Role::query()->where('code', 'parent')->value('id')]);

    Guardian::create([
        'school_id' => $student->school_id,
        'family_id' => $student->family_id,
        'student_id' => $student->id,
        'relationship_id' => app(LookupCatalogue::class)->id('relationship', 'FATHER'),
        'name' => $name,
        'mobile' => $mobile,
        'user_id' => $user->id,
    ]);

    return $user;
}

it('splits late books into past due and the alert band', function () {
    $overdue = app(LibraryOverdueService::class);

    expect($overdue->overdue($this->primary)->count())->toBe(3)
        ->and($overdue->overdue($this->primary, 30)->pluck('id')->all())->toBe([$this->riyaIssue->id])
        ->and($overdue->band($this->riyaIssue, $this->primary))->toBe('alert')
        ->and($overdue->band($this->kabirIssue, $this->primary))->toBe('past')
        ->and($this->riyaIssue->daysLate())->toBe(34);
});

it('shows only the librarian’s own library, with days late, band and parent phone', function () {
    Livewire::test(OverdueBooks::class)
        ->assertOk()
        ->assertSee('3 late books')
        ->assertSee('Riya')
        ->assertSee('Kabir')
        ->assertSee('Meera')
        ->assertDontSee('Zoya')
        ->assertDontSee('Tara')
        ->assertSee('34 days')
        ->assertSee('Very late (30+ days)')
        ->assertSee('Late')
        ->assertSee('+91 9830011111')
        ->assertSeeHtml('data-band="alert"')
        ->assertSeeHtml('data-band="past"');
});

it('filters by class, then section, and by the 30+ band', function () {
    Livewire::test(OverdueBooks::class)
        ->set('class', (string) $this->classes['VI']->id)
        ->assertSee('2 late books')
        ->assertDontSee('Riya')
        ->set('section', (string) $this->sectionB->id)
        ->assertSee('1 late book')
        ->assertSee('Meera')
        ->assertDontSee('Kabir')
        ->call('clearFilters')
        ->set('band', 'alert')
        ->assertSee('1 late book')
        ->assertSee('Riya')
        ->assertDontSee('Kabir');
});

it('says so when nothing is late', function () {
    LibraryIssue::query()->update(['due_on' => '2026-12-01']);

    Livewire::test(OverdueBooks::class)
        ->assertSee('No late books')
        ->assertSee('No book from Primary Library is late');
});

it('refuses a login without the late list, and one with no library sees why', function () {
    $this->actingAs($this->libraryUser('teacher', $this->libraryStaff('Neha')));
    $this->get(route('library.overdue'))->assertForbidden();

    // A librarian of no library.
    $this->actingAs($this->libraryUser('librarian', $this->libraryStaff('Omi')));
    Livewire::test(OverdueBooks::class)->assertSee('There is no library for you yet');
});

it('reminds one parent after the app’s own confirm, and not twice the same day', function () {
    $parent = User::query()->whereKey(Guardian::query()->where('family_id', $this->riya->fresh()->family_id)->value('user_id'))->first();

    Livewire::test(OverdueBooks::class)
        ->call('askRemind', 'one', $this->riyaIssue->id)
        ->assertSet('remindMode', 'one')
        ->assertSee('Remind the parent about 1 book?')
        ->call('remind')
        ->assertSet('remindMode', null)
        ->assertDispatched('toast', message: 'Reminder sent for 1 book.', variant: 'success');

    $note = $parent->notifications()->sole();
    expect($note->type)->toBe(LibraryBookReminder::class)
        ->and($note->data['library_issue_id'])->toBe($this->riyaIssue->id)
        ->and($note->data['days_late'])->toBe(34)
        ->and($note->data['body'])->toContain('Panchatantra')
        ->and($note->data['title'])->toContain('Riya');

    Livewire::test(OverdueBooks::class)
        ->call('askRemind', 'one', $this->riyaIssue->id)
        ->call('remind')
        ->assertDispatched('toast', message: '1 book was already reminded today, so it was skipped.', variant: 'info');

    expect($parent->notifications()->count())->toBe(1);

    // The next day it may go again.
    $this->travelTo(Carbon::parse('2026-10-09 10:00'));
    app(LibraryOverdueService::class)->remind($this->primary, [$this->riyaIssue->fresh()]);
    expect($parent->notifications()->count())->toBe(2);
});

it('reminds the whole list, telling which have no parent login', function () {
    Livewire::test(OverdueBooks::class)
        ->call('askRemind', 'all')
        ->assertSee('Remind the parents about 3 books?')
        ->call('remind')
        ->assertDispatched('toast', message: 'Reminder sent for 1 book. 2 parents have no app login. Please phone them.', variant: 'success');
});

it('reminds only the ticked books, and asks to tick first when none are', function () {
    $kabirParent = lateBooksParent($this->kabir, 'Karan Mehta', '9830022222');

    Livewire::test(OverdueBooks::class)
        ->call('askRemind', 'selected')
        ->assertSet('remindMode', null)
        ->assertDispatched('toast', message: 'First select the books you want to remind the parents about.', variant: 'info')
        ->set('selected', [(string) $this->kabirIssue->id])
        ->call('askRemind', 'selected')
        ->call('remind')
        ->assertSet('selected', []);

    expect($kabirParent->notifications()->count())->toBe(1);
});

it('selects every late book on all the pages from the heading, and unticks them', function () {
    $copies = $this->bookWithCopies($this->primary, 'Hitopadesha', 26)->values();
    $member = app(LibraryMembershipService::class)->memberFor($this->primary, $this->riya);
    $late = LibraryIssue::query()->findOrFail($this->riyaIssue->id);
    foreach ($copies as $copy) {
        $late->replicate(['open_copy_id'])->forceFill(['library_copy_id' => $copy->id, 'library_member_id' => $member->id])->save();
    }

    $page = Livewire::actingAs($this->librarian)->test(OverdueBooks::class);
    $total = $page->viewData('issues')->total();
    expect($total)->toBeGreaterThan(OverdueBooks::PER_PAGE);

    $page->call('toggleAll')->assertCount('selected', $total)
        ->call('toggleAll')->assertSet('selected', []);
});

it('never reminds about another library’s book, even by id', function () {
    $zoyaIssue = LibraryIssue::query()->where('library_id', $this->senior->id)->sole();

    $result = app(LibraryOverdueService::class)->remind($this->primary, [$zoyaIssue]);
    expect($result)->toBe(['sent' => 0, 'already' => 0, 'unreachable' => 0]);

    Livewire::test(OverdueBooks::class)
        ->call('askRemind', 'one', $zoyaIssue->id)
        ->call('remind')
        ->assertDispatched('toast', message: 'Nothing was sent. These books are not late any more.', variant: 'info');
});

it('refuses the reminder button without the Edit action', function () {
    UserAbility::create(['user_id' => $this->librarian->id, 'ability' => 'library.overdue:edit', 'granted' => false]);
    app(RoleAbilities::class)->forget();

    Livewire::test(OverdueBooks::class)
        ->assertDontSee('Remind parents of all')
        ->assertDontSeeHtml('askRemind')
        ->call('askRemind', 'one', $this->riyaIssue->id)
        ->assertSet('remindMode', null);
});

it('downloads the list as Excel and as a PDF', function () {
    Livewire::test(OverdueBooks::class)
        ->call('export')
        ->assertFileDownloaded('late-books-p-2026-10-08.xlsx');

    Livewire::test(OverdueBooks::class)
        ->set('band', 'alert')
        ->call('printList')
        ->assertRedirectContains('/print/');
});

it('opens another allowed library from the address, but not one the login does not work in', function () {
    $this->actingAs($this->admin);
    $this->get(route('library.overdue', ['library' => $this->senior->id]))->assertOk()->assertSee('Zoya');

    $this->actingAs($this->librarian);
    app(LibraryScope::class)->forget();
    session()->forget(LibraryScope::SESSION_KEY);
    $this->get(route('library.overdue', ['library' => $this->senior->id]))->assertOk()->assertDontSee('Zoya')->assertSee('Riya');
});

/** Make a teacher's login class teacher of these class-sections this session. */
function lateBooksClassTeacher(string $name, array $sections): User
{
    $context = app(SchoolContext::class);
    $staff = Staff::factory()->create(['school_id' => $context->schoolId(), 'first_name' => $name, 'status' => 'ACTIVE']);
    $user = User::factory()->create(['role_id' => Role::query()->where('code', 'teacher')->value('id')]);
    $staff->update(['user_id' => $user->id]);

    foreach ($sections as [$classCode, $section]) {
        ClassTeacher::create([
            'school_id' => $context->schoolId(), 'academic_session_id' => $context->sessionId(), 'staff_id' => $staff->id,
            'school_class_id' => SchoolClass::query()->where('code', $classCode)->value('id'), 'section_id' => $section?->id,
        ]);
    }

    app(TeachingScope::class)->forget();

    return $user;
}

it('shows a class teacher their own section’s late books, read only, with no reminders', function () {
    $neha = lateBooksClassTeacher('Neha', [['VI', $this->sectionA]]);
    $this->actingAs($neha);

    // Their own address; the librarian's list stays shut to them.
    $this->get(route('library.overdue'))->assertForbidden();
    $this->get(route('library.class-late'))->assertOk()
        ->assertSee('Late library books')
        ->assertSee('Kabir')
        ->assertDontSee('Meera')                     // VI-B: not theirs
        ->assertDontSee('Riya')                      // Class V
        ->assertDontSee('Zoya')                      // another library
        ->assertSee('Late books of my class');       // the sidebar entry

    Livewire::test(OverdueBooks::class)
        ->assertSet('readOnly', true)
        ->assertViewHas('canRemind', false)
        ->assertViewHas('classes', [$this->classes['VI']->id => 'Class VI'])
        ->set('class', (string) $this->classes['VI']->id)
        ->assertViewHas('sections', [$this->sectionA->id => 'A'])
        // A hand-typed section of the class still shows nothing of it.
        ->set('section', (string) $this->sectionB->id)
        ->assertDontSee('Meera')
        ->call('askRemind', 'all')
        ->assertSet('remindMode', null);

    // Excel is reading: allowed, and holds their class only.
    Livewire::test(OverdueBooks::class)->call('export')->assertFileDownloaded('late-books-p-2026-10-08.xlsx');
});

it('gives a class teacher only the libraries of their classes, and says why when there is none', function () {
    $both = lateBooksClassTeacher('Ira', [['VI', null], ['VII', $this->sectionA]]);
    $this->actingAs($both);

    Livewire::test(OverdueBooks::class)
        ->assertViewHas('readLibraries', [$this->primary->id => 'Primary Library', $this->senior->id => 'Senior Library'])
        ->assertSee('Kabir')->assertSee('Meera')     // the whole of VI
        ->assertDontSee('Zoya')
        ->set('readLibraryId', $this->senior->id)
        ->assertSee('Zoya')->assertDontSee('Kabir')
        // Not a library of theirs: back to the first.
        ->set('readLibraryId', 999999)
        ->assertSee('Kabir');

    // A teacher who is class teacher of nothing.
    $this->actingAs(lateBooksClassTeacher('Omi', []));
    Livewire::test(OverdueBooks::class)->assertSee('No class of your own');

    // The librarian never sees the class teacher's entry; a role without it is refused.
    $this->actingAs($this->librarian);
    $this->get(route('library.overdue'))->assertOk()->assertDontSee('Late books of my class');
    $this->actingAs($this->libraryUser('security', $this->libraryStaff('Gopal')));
    $this->get(route('library.class-late'))->assertForbidden();
});
