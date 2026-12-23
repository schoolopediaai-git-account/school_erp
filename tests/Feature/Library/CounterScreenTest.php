<?php

use App\Livewire\Library\Counter;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\Role;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\PermissionService;
use App\Support\Access\LibraryScope;
use App\Support\Access\RoleAbilities;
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
    $screen = Livewire::test(Counter::class)->assertSee('Step 1 — Who is taking the book?');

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
        ->assertSee('2 books given to Riya');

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

it('takes a book back with a scan and one more Enter, and says how late it was', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $issue = app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy])->first();
    $issue->forceFill(['due_on' => today()->subDays(3)->toDateString()])->save();

    $screen = Livewire::test(Counter::class)->call('switchMode', 'return');

    scan($screen, $copy->accession_no)
        ->assertSet('returning', $copy->id)
        ->assertSee('Riya')
        ->assertSee('3 days late');

    scan($screen, '')
        ->assertSet('returning', null)
        ->assertDispatched('toast', variant: 'success')
        ->assertSee('It was 3 days late.');

    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE)
        ->and($issue->fresh()->return_condition)->toBe('ok');
});

it('marks a book lost only after the app’s own confirm', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy]);

    $screen = Livewire::test(Counter::class)->call('switchMode', 'return');
    scan($screen, $copy->accession_no)
        ->call('confirmCondition', 'lost')
        ->assertSee('Mark '.$copy->accession_no.' lost?');

    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_ISSUED);

    $screen->call('takeBack')->assertSet('confirmingCondition', null);
    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_LOST);
});

it('says a book on the shelf is not out, and refuses another library’s book at return', function () {
    $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();
    $senior = $this->makeLibrary('Senior Library', 'S', ['VI']);
    $theirs = $this->bookWithCopies($senior, 'Gitanjali', 1)->first();

    $screen = Livewire::test(Counter::class)->call('switchMode', 'return');
    scan($screen, $copy->accession_no)->assertSet('returning', null)->assertSee('was not given out');
    scan($screen, $theirs->accession_no)->assertSet('returning', null)->assertSee('belongs to Senior Library');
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
