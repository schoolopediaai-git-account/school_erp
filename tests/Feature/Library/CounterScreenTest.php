<?php

use App\Livewire\Library\Counter;
use App\Livewire\Library\Reports;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryFine;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryIssueEvent;
use App\Models\Library\LibraryMember;
use App\Models\Role;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibraryReportService;
use App\Services\PermissionService;
use App\Support\Access\LibraryScope;
use App\Support\Access\RoleAbilities;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| The Counter (L-13): find the borrower the way a scanner does (code +
| Enter), add books into the list with check() at each, lend, take back with
| one more Enter, damaged / lost through the app's dialog, renew, cancel a
| wrong entry within the day, and a librarian kept to their own library.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->ashaLogin = $this->libraryUser('librarian', $this->asha);
    $this->library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha], ['max_books_student' => 2, 'loan_days' => 14]);
    $this->riya = $this->libraryStudent('V', 'Riya', ['admission_no' => 'ADM-101']);
    app(LibraryScope::class)->forget();
    $this->actingAs($this->ashaLogin);
});

/** The box sent with a value, as a scanner sends it. */
function scan($screen, string $code)
{
    return $screen->set('term', $code)->call('go');
}

it('is refused to somebody without the Counter page, as a 403', function () {
    $this->actingAs($this->libraryUser('teacher'));

    $this->get(route('library.counter'))->assertForbidden();
    Livewire::test(Counter::class)->assertForbidden();
});

it('finds the borrower by a scanned admission number, lends two books in one go and is ready for the next', function () {
    $copies = $this->bookWithCopies($this->library, 'Panchatantra', 2);
    $screen = Livewire::test(Counter::class)->assertSee('Step 1 — Which student is taking the book?');

    scan($screen, 'ADM-101')
        ->assertSet('who', 'student:'.$this->riya->id)
        ->assertSet('term', '')
        ->assertDispatched('counter-focus')
        ->assertSee('Riya')
        ->assertSee('Has no books now')
        ->assertSet('dueOn', today()->addDays(14)->toDateString());

    scan($screen, $copies[0]->accession_no)->assertSet('basket', [$copies[0]->id]);
    scan($screen, $copies[1]->accession_no)->assertSet('basket', [$copies[0]->id, $copies[1]->id])
        ->assertSee('Give 2 books')
        ->call('lend')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('who', '')
        ->assertSet('basket', [])
        ->assertViewHas('booksOut', fn ($rows) => $rows->total() === 2 && $rows->pluck('library_copy_id')->sort()->values()->all() === [$copies[0]->id, $copies[1]->id])
        ->assertSee('Books given to students')
        ->assertSee(today()->addDays(14)->format('d/m/Y'))
        ->assertSee($copies[1]->accession_no);

    expect(LibraryIssue::query()->open()->count())->toBe(2)
        ->and($copies[0]->fresh()->status)->toBe(LibraryCopy::STATUS_ISSUED)
        ->and(LibraryIssue::query()->first()->due_on->toDateString())->toBe(today()->addDays(14)->toDateString());
});

it('lists several people for part of a name, and picks one', function () {
    $this->libraryStudent('V', 'Riyansh');

    scan(Livewire::test(Counter::class), 'Riya')
        ->assertSet('who', '')
        ->assertSee('Who is it?')
        ->assertSee('Riyansh')
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSet('who', 'student:'.$this->riya->id);
});

it('says plainly when nobody matches', function () {
    scan(Livewire::test(Counter::class), 'zzqx')
        ->assertSet('notice.kind', 'error')
        ->assertSee('Nobody found for “zzqx”');
});

it('picks a borrower from a class and section', function () {
    Livewire::test(Counter::class)
        ->set('class', $this->classes['V']->id)
        ->set('section', $this->sectionA->id)
        ->assertSee('Riya')
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSee('Step 2 — add the books');
});

it('shows a block in red and keeps the book out of the list', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $kabir = $this->libraryStudent('V', 'Kabir');
    app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $kabir), [$copy]);

    $screen = Livewire::test(Counter::class)->call('pick', 'student:'.$this->riya->id);

    scan($screen, $copy->accession_no)
        ->assertSet('basket', [])
        ->assertSet('notice.kind', 'error')
        ->assertSee('is with Kabir');
});

it('refuses a book of the other library', function () {
    $senior = $this->makeLibrary('Senior Library', 'S', ['VI']);
    $copy = $this->bookWithCopies($senior, 'Gitanjali', 1)->first();

    scan(Livewire::test(Counter::class)->call('pick', 'student:'.$this->riya->id), $copy->accession_no)
        ->assertSet('basket', [])
        ->assertSee('belongs to Senior Library');
});

it('needs a reason to lend past the limit, and lends with one', function () {
    $copies = $this->bookWithCopies($this->library, 'Panchatantra', 3);
    $screen = Livewire::test(Counter::class)->call('pick', 'student:'.$this->riya->id);

    foreach ($copies as $copy) {
        scan($screen, $copy->accession_no);
    }

    $screen->assertSet('basket', $copies->pluck('id')->all())
        ->assertSee('Why give more books than allowed?')
        ->call('lend')
        ->assertHasErrors('overrideReason');

    expect(LibraryIssue::query()->count())->toBe(0);

    $screen->set('overrideReason', 'Project work')->call('lend')->assertHasNoErrors();

    expect(LibraryIssue::query()->count())->toBe(3)
        ->and(LibraryIssue::query()->first()->override_reason)->toBe('Project work');
});

it('adds a book found by its title', function () {
    $copies = $this->bookWithCopies($this->library, 'Malgudi Days', 1);
    $screen = Livewire::test(Counter::class)->call('pick', 'student:'.$this->riya->id);

    scan($screen, 'Malgudi')
        ->assertSet('basket', [])
        ->assertSee('Which book?')
        ->call('addBook', $copies->first()->book->id)
        ->assertSet('basket', [$copies->first()->id]);
});

it('moves to the next student when their card is scanned before any book', function () {
    $kabir = $this->libraryStudent('V', 'Kabir', ['admission_no' => 'ADM-202']);
    $screen = Livewire::test(Counter::class)->call('pick', 'student:'.$this->riya->id);

    scan($screen, 'ADM-202')->assertSet('who', 'student:'.$kabir->id);
});

it('asks to make a non-member a member, then lends', function () {
    $this->library->update(['auto_membership' => false]);
    app(LibraryScope::class)->forget();
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();

    $screen = Livewire::test(Counter::class)
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSee('is not a member yet. Make them a member now?');

    scan($screen, $copy->accession_no);
    $screen->call('lend')->assertSet('notice.kind', 'error');
    expect(LibraryIssue::query()->count())->toBe(0);

    $screen->call('makeMember')
        ->assertDispatched('toast', variant: 'success')
        ->assertDontSee('Make them a member now?')
        ->call('lend')
        ->assertDispatched('toast', variant: 'success');

    expect(LibraryIssue::query()->count())->toBe(1);
});

it('does not offer membership to a student of the other library', function () {
    $this->makeLibrary('Senior Library', 'S', ['VI']);
    $aman = $this->libraryStudent('VI', 'Aman');

    Livewire::test(Counter::class)
        ->call('pick', 'student:'.$aman->id)
        ->assertSee('’s class belongs to Senior Library.')
        ->assertDontSee('Make them a member now?');
});

it('takes a book back from its row in the list, through the pop-up, and says how late it was', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $issue = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy])->first();
    $issue->forceFill(['due_on' => today()->subDays(3)->toDateString()])->save();

    Livewire::test(Counter::class)
        ->assertSee('3 days late')
        ->assertSeeHtml('dusk="return-'.$issue->id.'"')
        ->assertDontSeeHtml('dusk="return-panel"')
        ->call('showReturn', $copy->id)
        ->assertSet('returning', $copy->id)
        ->assertSeeHtml('dusk="return-panel"')
        ->assertSee('Take back this book?')
        ->call('takeBack')
        ->assertSet('returning', null)
        ->assertDispatched('toast', variant: 'success', message: 'Book returned: “Panchatantra” ('.$copy->accession_no.') from '.$this->riya->fullName().'. It was 3 days late.')
        ->assertDontSeeHtml('dusk="return-panel"')
        ->assertSee('No student has a book now.');

    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE)
        ->and($issue->fresh()->return_condition)->toBe('ok');
});

it('opens the pop-up from a scan in the list, and closes it without taking the book back', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy]);

    Livewire::test(Counter::class)
        ->set('find', $copy->accession_no)->call('findOut')
        ->assertSet('returning', $copy->id)
        ->assertSet('find', '')
        ->call('chooseCondition', 'lost')
        ->call('closeReturn')
        ->assertSet('returning', null)
        ->assertSet('condition', 'ok');

    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_ISSUED);
});

it('marks a book lost only from the pop-up’s own button', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy]);

    $screen = Livewire::test(Counter::class)
        ->call('showReturn', $copy->id)
        ->call('chooseCondition', 'lost')
        ->assertSee('Mark '.$copy->accession_no.' lost?');

    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_ISSUED);

    $screen->call('takeBack')->assertSet('condition', 'ok')->assertSet('returning', null);
    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_LOST);
});

it('takes the day the book came back, from the day it was given up to today', function () {
    $this->library->update(['fine_enabled' => true, 'fine_per_day' => 2, 'fine_max' => 100]);
    app(LibraryScope::class)->forget();
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $issue = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy])->first();
    $issue->forceFill(['issued_at' => now()->subDays(20), 'due_on' => today()->subDays(6)->toDateString()])->save();

    Livewire::test(Counter::class)
        ->call('showReturn', $copy->id)
        ->assertSet('returnedOn', today()->toDateString())
        ->assertSee('₹12.00 (6 days)')
        ->set('returnedOn', today()->addDay()->toDateString())->call('takeBack')->assertHasErrors('returnedOn')
        ->set('returnedOn', today()->subDays(21)->toDateString())->call('takeBack')->assertHasErrors('returnedOn')
        ->set('returnedOn', '')->call('takeBack')->assertHasErrors('returnedOn')
        ->assertSet('returning', $copy->id)
        // Late and the fine follow the day.
        ->set('returnedOn', today()->subDays(4)->toDateString())
        ->assertSee('₹4.00 (2 days)')
        ->call('takeBack')
        ->assertHasNoErrors()
        ->assertSee('It was 2 days late.');

    expect($issue->fresh()->returned_at->toDateString())->toBe(today()->subDays(4)->toDateString())
        ->and(LibraryFine::query()->pluck('amount')->all())->toBe(['4.00']);

    // Who gave it and who took it back, and when each entry was really made.
    $entries = LibraryIssueEvent::query()->where('library_issue_id', $issue->id)->whereIn('action', [LibraryIssueEvent::ACTION_ISSUED, LibraryIssueEvent::ACTION_RETURNED])->orderBy('id')->get();

    expect($issue->fresh()->issued_by)->toBe($this->ashaLogin->id)
        ->and($issue->fresh()->returned_by)->toBe($this->ashaLogin->id)
        ->and($entries->pluck('action')->all())->toBe([LibraryIssueEvent::ACTION_ISSUED, LibraryIssueEvent::ACTION_RETURNED])
        ->and($entries->pluck('user_id')->unique()->all())->toBe([$this->ashaLogin->id])
        ->and($entries->last()->created_at->isToday())->toBeTrue();
});

it('clears the chosen class and section with one button', function () {
    $enrollment = $this->riya->currentEnrollment;

    Livewire::test(Counter::class)
        ->assertDontSeeHtml('dusk="clear-class"')
        ->set('class', $enrollment->school_class_id)
        ->set('section', $enrollment->section_id)
        ->assertSeeHtml('dusk="clear-class"')
        ->assertViewHas('classList', fn ($list) => $list->isNotEmpty())
        ->call('clearClass')
        ->assertSet('class', null)
        ->assertSet('section', null)
        ->assertViewHas('classList', fn ($list) => $list->isEmpty())
        ->assertDontSeeHtml('dusk="clear-class"');
});

it('lists staff only once a department, designation or role is chosen, and clears them together', function () {
    $this->library->update(['auto_membership' => false]);
    app(LibraryScope::class)->forget();
    $ids = fn (string $type) => array_slice(app(LookupCatalogue::class)->idsOf($type), 0, 3);
    [$science, $office, $unused] = $ids('department');
    [$senior, $junior] = $ids('designation');
    $role = fn (string $code) => Role::query()->where('code', $code)->value('id');

    $meena = $this->libraryStaff('Meena', ['department_id' => $science, 'designation_id' => $senior, 'role_id' => $role('teacher')]);
    $kiran = $this->libraryStaff('Kiran', ['department_id' => $science, 'designation_id' => $junior, 'role_id' => $role('teacher')]);
    $latif = $this->libraryStaff('Latif', ['department_id' => $office, 'designation_id' => $junior, 'role_id' => $role('accountant')]);

    foreach ([$meena, $kiran, $latif] as $person) {
        app(LibraryMembershipService::class)->memberFor($this->library->fresh(), $person);
    }

    $lists = fn (array $people) => fn ($l) => $l->map(fn ($r) => $r['staff']->first_name)->sort()->values()->all() === $people;

    Livewire::test(Counter::class)->call('switchPeople', 'staff')
        ->assertViewHas('staffList', $lists([]))
        ->assertDontSeeHtml('dusk="clear-staff"')
        ->assertViewHas('staffFilters', fn (array $f) => array_keys($f['department']) === [$science, $office] && ! isset($f['department'][$unused]))
        ->set('department', $science)->assertViewHas('staffList', $lists(['Kiran', 'Meena']))
        ->set('designation', $junior)->assertViewHas('staffList', $lists(['Kiran']))
        ->set('role', $role('accountant'))->assertViewHas('staffList', $lists([]))->assertSee('No staff member matches these filters.')
        ->set('department', '')->assertViewHas('staffList', $lists(['Latif']))
        ->call('clearStaffFilters')
        ->assertSet('designation', null)->assertSet('role', null)
        ->assertViewHas('staffList', $lists([]));
});

it('checks the day the book came back against its return-by day', function () {
    $this->library->update(['fine_enabled' => true, 'fine_per_day' => 2, 'fine_max' => 100]);
    app(LibraryScope::class)->forget();
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $issue = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy])->first();
    $issue->forceFill(['issued_at' => now()->subDays(20), 'due_on' => today()->subDays(6)->toDateString()])->save();

    $screen = Livewire::test(Counter::class)->call('showReturn', $copy->id);

    // One day after it: late. On it, or before it: not late, and no fine.
    foreach ([5 => 1, 6 => 0, 7 => 0] as $daysAgo => $late) {
        $screen->set('returnedOn', today()->subDays($daysAgo)->toDateString())
            ->assertViewHas('returnLate', $late)
            // The note asks for the reason only when the book is late.
            ->{$late > 0 ? 'assertSee' : 'assertDontSee'}('why is it late?')
            ->assertViewHas('finePreview', fn (?string $fine) => $late > 0 ? str_contains((string) $fine, '₹2.00 (1 day)') : $fine === null);
    }

    $screen->set('returnedOn', today()->subDays(6)->toDateString())->call('takeBack')->assertHasNoErrors();

    expect(LibraryFine::query()->count())->toBe(0);
});

it('saves an optional note with the return, and shows it on the report', function () {
    $copies = $this->bookWithCopies($this->library, 'Panchatantra', 2);
    app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), $copies->all());

    Livewire::test(Counter::class)
        ->call('showReturn', $copies[0]->id)
        ->assertSee('Note (optional)')
        ->set('returnNote', str_repeat('a', 256))
        ->call('takeBack')
        ->assertHasErrors('returnNote')
        ->assertSet('returning', $copies[0]->id)
        // Changing how the book is keeps what was typed.
        ->set('returnNote', ' Page 12 is torn ')
        ->call('chooseCondition', 'damaged')
        ->assertSet('returnNote', ' Page 12 is torn ')
        ->call('takeBack')
        ->assertHasNoErrors()
        ->assertSet('returnNote', '')
        // Left empty: taken back all the same.
        ->call('showReturn', $copies[1]->id)
        ->call('takeBack')
        ->assertHasNoErrors();

    $issues = LibraryIssue::query()->with(['copy.book', 'member'])->get()->keyBy('library_copy_id');
    $reports = app(LibraryReportService::class);

    expect($issues[$copies[0]->id]->return_note)->toBe('Page 12 is torn')
        ->and($issues[$copies[1]->id]->return_note)->toBeNull()
        ->and($issues[$copies[1]->id]->isOpen())->toBeFalse()
        ->and($reports->issueRow($issues[$copies[0]->id])['note'])->toBe('Page 12 is torn');

    Livewire::withQueryParams(['report' => 'register'])->test(Reports::class)->assertSee('Page 12 is torn');
});

it('refuses to take a book back for a login without Counter edit, and shows it no button', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $issue = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy])->first();
    app(PermissionService::class)->setMany(Role::query()->findOrFail($this->ashaLogin->role_id), ['library.counter:edit'], false);
    app(RoleAbilities::class)->forget();

    Livewire::test(Counter::class)
        ->assertSee('Panchatantra')
        ->assertDontSeeHtml('dusk="return-'.$issue->id.'"')
        ->set('returning', $copy->id)
        ->call('takeBack')
        ->assertDispatched('toast', variant: 'error');

    expect($issue->fresh()->isOpen())->toBeTrue();
});

it('lists fifteen books on a page, and goes back a page when the last one on it is returned', function () {
    $copies = $this->bookWithCopies($this->library, 'Panchatantra', 16);
    $member = app(LibraryMembershipService::class)->memberFor($this->library, $this->riya);
    $this->library->update(['max_books_student' => 20]);
    app(LibraryScope::class)->forget();
    app(LibraryCirculationService::class)->issue($member->fresh(), $copies->all());

    $screen = Livewire::test(Counter::class)
        ->assertViewHas('booksOut', fn ($rows) => $rows->total() === 16 && $rows->count() === 15)
        ->call('setPage', 2, 'out');

    $last = $screen->viewData('booksOut')->first();
    $screen->call('showReturn', $last->library_copy_id)->call('takeBack')
        ->assertViewHas('booksOut', fn ($rows) => $rows->currentPage() === 1 && $rows->count() === 15);
});

it('says a book on the shelf is not out, and refuses another library’s book at return', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $senior = $this->makeLibrary('Senior Library', 'S', ['VI']);
    $theirs = $this->bookWithCopies($senior, 'Gitanjali', 1)->first();

    Livewire::test(Counter::class)
        ->set('find', $copy->accession_no)->call('findOut')->assertSet('returning', null)->assertSee('was not given out')
        ->set('find', $theirs->accession_no)->call('findOut')->assertSet('returning', null)->assertSee('belongs to Senior Library');
});

it('renews a book in hand', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $issue = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy], today()->addDays(2))->first();

    Livewire::test(Counter::class)
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSee('Has 1 book now')
        ->call('renew', $issue->id)
        ->assertDispatched('toast', variant: 'success');

    expect($issue->fresh()->renew_count)->toBe(1)
        ->and($issue->fresh()->due_on->toDateString())->toBe(today()->addDays(14)->toDateString());
});

it('removes a wrong entry with a reason within the day, and refuses the librarian after it', function () {
    $copies = $this->bookWithCopies($this->library, 'Panchatantra', 2);
    $member = app(LibraryMembershipService::class)->memberFor($this->library, $this->riya);
    $fresh = app(LibraryCirculationService::class)->issue($member, [$copies[0]])->first();
    $old = app(LibraryCirculationService::class)->issue($member, [$copies[1]])->first();
    $old->forceFill(['issued_at' => now()->subHours(30)])->save();

    $screen = Livewire::test(Counter::class)
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSeeHtml('dusk="cancel-'.$fresh->id.'"')
        ->assertDontSeeHtml('dusk="cancel-'.$old->id.'"')
        ->call('confirmCancel', $fresh->id)
        ->assertSee('Delete this wrong entry?')
        ->call('cancelEntry')
        ->assertHasErrors('cancelReason')
        ->set('cancelReason', 'Wrong student')
        ->call('cancelEntry')
        ->assertHasNoErrors()
        ->assertSet('cancelling', null);

    expect($fresh->fresh()->cancel_reason)->toBe('Wrong student')
        ->and($copies[0]->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE);

    $screen->call('confirmCancel', $old->id)
        ->assertSet('cancelling', null)
        ->assertDispatched('toast', variant: 'error');

    // Somebody with Library setup may.
    app(LibraryScope::class)->forget();
    $this->actingAs($this->admin);

    Livewire::test(Counter::class)
        ->call('confirmCancel', $old->id)
        ->assertSet('cancelling', $old->id)
        ->set('cancelReason', 'Old mistake')
        ->call('cancelEntry')
        ->assertHasNoErrors();

    expect($old->fresh()->cancelled_at)->not->toBeNull();
});

it('keeps a librarian away from the other library’s entries, even through a crafted call', function () {
    $ravi = $this->libraryStaff('Ravi');
    $senior = $this->makeLibrary('Senior Library', 'S', ['VI'], [$ravi]);
    $aman = $this->libraryStudent('VI', 'Aman');
    $copy = $this->bookWithCopies($senior, 'Gitanjali', 1)->first();
    $issue = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($senior, $aman), [$copy])->first();
    app(LibraryScope::class)->forget();

    Livewire::test(Counter::class)
        ->call('renew', $issue->id)
        ->call('confirmCancel', $issue->id)
        ->assertSet('cancelling', null)
        ->call('showReturn', $copy->id)
        ->assertSet('returning', null)
        ->set('returning', $copy->id)
        ->call('takeBack');

    expect($issue->fresh()->renew_count)->toBe(0)
        ->and($issue->fresh()->isOpen())->toBeTrue();
});

it('refuses to lend to somebody with the page but not its Add action', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $role = Role::query()->findOrFail($this->ashaLogin->role_id);
    app(PermissionService::class)->setMany($role, ['library.counter:add'], false);
    app(RoleAbilities::class)->forget();

    $screen = Livewire::test(Counter::class)->call('pick', 'student:'.$this->riya->id);
    scan($screen, $copy->accession_no)
        ->assertDontSeeHtml('dusk="lend"')
        ->call('lend')
        ->assertDispatched('toast', variant: 'error');

    expect(LibraryIssue::query()->count())->toBe(0)
        ->and(LibraryMember::query()->count())->toBe(0);
});

/* ------------------------------------------- students and staff apart */

it('finds only students on Students and only staff on Staff', function () {
    $person = $this->libraryStaff('Riyaz', ['employee_code' => 'EMP-55']);

    $screen = scan(Livewire::test(Counter::class), 'Riya')
        ->assertSet('who', 'student:'.$this->riya->id)
        ->call('switchPeople', 'staff')
        ->assertSet('who', '')
        ->assertDontSee('Or pick from a class')
        ->assertSee('Or pick from the staff list')
        // Nobody is listed before a filter is chosen.
        ->assertDontSee('Riyaz');

    scan($screen, 'Riya')->assertSet('who', 'staff:'.$person->id);
});

it('offers to open a staff card scanned on Students, on the Staff side', function () {
    $person = $this->libraryStaff('Meena', ['employee_code' => 'EMP-55']);

    scan(Livewire::test(Counter::class), 'EMP-55')
        ->assertSet('who', '')
        ->assertSet('people', 'students')
        ->assertSet('notice.who', 'staff:'.$person->id)
        ->call('pick', 'staff:'.$person->id)
        ->assertSet('people', 'staff')
        ->assertSee('Step 2 — add the books');
});

it('lists a staff member’s book on the Staff side only', function () {
    $person = $this->libraryStaff('Meena', ['employee_code' => 'EMP-55']);
    $copy = $this->bookWithCopies($this->library, 'Gitanjali', 1)->first();
    app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $person), [$copy]);

    Livewire::test(Counter::class)
        ->assertViewHas('booksOut', fn ($rows) => $rows->isEmpty())
        ->set('find', 'gitan')
        ->assertSee('one with a staff member does')
        ->call('switchPeople', 'staff')
        ->assertSet('find', '')
        ->assertViewHas('booksOut', fn ($rows) => $rows->pluck('library_copy_id')->all() === [$copy->id])
        ->assertSee('Books given to staff')
        ->call('showReturn', $copy->id)
        ->assertSee('EMP-55')
        ->call('takeBack')
        ->assertSet('people', 'staff')
        ->assertSee('No staff member has a book now.');

    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE);
});

it('takes back a scanned book of the other side without losing the books being given', function () {
    $person = $this->libraryStaff('Meena', ['employee_code' => 'EMP-55']);
    [$out, $giving] = $this->bookWithCopies($this->library, 'Gitanjali', 2)->all();
    app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $person), [$out]);

    Livewire::test(Counter::class)
        ->call('pick', 'student:'.$this->riya->id)
        ->call('addSuggestedCopy', $giving->id)
        ->set('find', $out->accession_no)->call('findOut')
        ->assertSet('returning', $out->id)
        ->call('takeBack')
        ->assertSet('people', 'students')
        ->assertSet('basket', [$giving->id]);

    expect($out->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE);
});

it('opens on the side of the person in the link', function () {
    $person = $this->libraryStaff('Meena', ['employee_code' => 'EMP-55']);

    Livewire::withQueryParams(['who' => 'staff:'.$person->id])->test(Counter::class)
        ->assertSet('people', 'staff')
        ->assertSet('who', 'staff:'.$person->id);
});

it('has no Staff side where staff do not borrow', function () {
    $this->library->update(['staff_allowed' => false]);
    app(LibraryScope::class)->forget();

    Livewire::test(Counter::class)
        ->call('switchPeople', 'staff')
        ->assertSet('people', 'students')
        ->assertDontSeeHtml('dusk="people-staff"');
});

it('lists only staff members to pick, and offers to make another one a member', function () {
    $this->library->update(['auto_membership' => false]);
    app(LibraryScope::class)->forget();
    $member = $this->libraryStaff('Meena', ['employee_code' => 'EMP-55', 'role_id' => $roleId = Role::query()->where('code', 'teacher')->value('id')]);
    $other = $this->libraryStaff('Kiran', ['employee_code' => 'EMP-56', 'role_id' => $roleId]);
    app(LibraryMembershipService::class)->memberFor($this->library->fresh(), $member);

    $screen = Livewire::test(Counter::class)->call('switchPeople', 'staff')
        ->set('role', $member->role_id)
        ->assertViewHas('staffList', fn ($l) => $l->map(fn ($r) => $r['staff']->id)->all() === [$member->id]);

    scan($screen, 'EMP-56')
        ->assertSet('who', 'staff:'.$other->id)
        ->assertSee('is not a member yet. Make them a member now?')
        ->call('makeMember')
        ->assertDontSee('is not a member yet.');
});
