<?php

use App\Livewire\Library\Members;
use App\Models\Library\Library;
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
| The Members screen (L-12): auto membership said plainly, a class made
| members at once (all ticked, untick the few), block with a reason through
| the app's own dialog, unblock, books in hand, staff tab, and a librarian
| kept to their own library.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->ashaLogin = $this->libraryUser('librarian', $this->asha);
});

function asLibrarian($test): void
{
    app(LibraryScope::class)->forget();
    $test->actingAs($test->ashaLogin);
}

it('is refused to somebody without the Members page, as a 403', function () {
    $this->makeLibrary('Library', 'L', ['V']);
    $this->actingAs($this->libraryUser('teacher'));

    $this->get(route('library.members'))->assertForbidden();
    Livewire::test(Members::class)->assertForbidden();
});

it('says plainly that students are members automatically, and lists them as members', function () {
    $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $riya = $this->libraryStudent('V', 'Riya');
    $this->libraryStudent('VI', 'Aman'); // another class, no library
    asLibrarian($this);

    Livewire::test(Members::class)
        ->assertSee('All students of these classes are members of Primary Library automatically')
        ->assertSee('Riya')
        ->assertDontSee('Aman')
        ->assertSee('Member')
        ->assertDontSee('Make members')
        ->assertViewHas('standings', fn ($s) => $s[$riya->id]['standing'] === LibraryMembershipService::STANDING_MEMBER);
});

it('makes a whole class members, all ticked, leaving out the one unticked', function () {
    $library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha], ['auto_membership' => false]);
    $riya = $this->libraryStudent('V', 'Riya');
    $kabir = $this->libraryStudent('V', 'Kabir');
    $meera = $this->libraryStudent('V', 'Meera');
    asLibrarian($this);

    Livewire::test(Members::class)
        ->assertSee('Members are made here')
        ->assertSee('Pick a class to make all its students members at once.')
        ->set('class', $this->classes['V']->id)
        ->assertSee('Make 3 members')
        ->call('toggleTick', $kabir->id)
        ->assertSee('Make 2 members')
        ->call('enrolTicked')
        ->assertDispatched('toast', variant: 'success')
        ->assertSee('No one is ticked to become a member.');

    $members = LibraryMember::query()->where('library_id', $library->id)->pluck('student_id')->all();
    expect($members)->toEqualCanonicalizing([$riya->id, $meera->id]);
});

it('makes one student a member from their row', function () {
    $library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha], ['auto_membership' => false]);
    $riya = $this->libraryStudent('V', 'Riya');
    asLibrarian($this);

    Livewire::test(Members::class)
        ->assertSee('Not a member')
        ->call('enrolOne', $riya->id)
        ->assertDispatched('toast', variant: 'success');

    expect(app(LibraryMembershipService::class)->isMember($library, $riya))->toBeTrue();
});

it('blocks with a reason through the dialog, refuses no reason, and unblocks', function () {
    $library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $riya = $this->libraryStudent('V', 'Riya');
    asLibrarian($this);

    $screen = Livewire::test(Members::class)
        ->call('confirmBlock', 'student:'.$riya->id)
        ->assertSee('Stop Riya')
        ->call('block')
        ->assertHasErrors('blockReason')
        ->set('blockReason', 'Tore two books')
        ->call('block')
        ->assertHasNoErrors()
        ->assertSet('blocking', null)
        ->assertSee('Stopped from taking books')
        ->assertSee('Tore two books');

    $member = LibraryMember::query()->where('library_id', $library->id)->where('student_id', $riya->id)->firstOrFail();
    expect($member->isBlocked())->toBeTrue()->and($member->block_reason)->toBe('Tore two books');

    $screen->call('unblock', $member->id)->assertDispatched('toast', variant: 'success');
    expect($member->fresh()->isBlocked())->toBeFalse();
});

it('shows each member’s books in hand and how many are late', function () {
    $library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $riya = $this->libraryStudent('V', 'Riya');
    $copies = $this->bookWithCopies($library, 'Panchatantra', 2);
    $member = app(LibraryMembershipService::class)->memberFor($library, $riya);
    $issues = app(LibraryCirculationService::class)->issue($member, $copies->all());
    $issues->first()->forceFill(['due_on' => today()->subDays(3)->toDateString()])->save();
    asLibrarian($this);

    Livewire::test(Members::class)
        ->assertViewHas('standings', fn ($s) => $s[$riya->id]['books'] === 2 && $s[$riya->id]['late'] === 1)
        ->assertSee('1 late');
});

it('searches by name and admission number, and filters by class and section', function () {
    $this->makeLibrary('Library', 'L', ['V', 'VI'], [$this->asha]);
    $riya = $this->libraryStudent('V', 'Riya', ['admission_no' => 'ADM-7781']);
    $this->libraryStudent('VI', 'Aman');
    asLibrarian($this);

    Livewire::test(Members::class)
        ->set('search', 'ADM-7781')
        ->assertSee('Riya')
        ->assertDontSee('Aman')
        ->set('search', '')
        ->set('class', $this->classes['VI']->id)
        ->assertSee('Aman')
        ->assertDontSee('Riya')
        ->set('section', $this->sectionA->id)
        ->assertSee('Aman');
});

it('has a staff tab where staff borrow, and none where they do not', function () {
    $this->makeLibrary('Library', 'L', ['V'], [$this->asha]);
    $this->libraryStaff('Kiran', ['employee_code' => 'EMP-55']);
    asLibrarian($this);

    Livewire::test(Members::class)
        ->assertSee('Staff')
        ->call('showTab', 'staff')
        ->assertSet('tab', 'staff')
        ->assertSee('Kiran')
        ->assertSee('EMP-55');

    $this->makeLibrary('Closed', 'C', ['VI'], [], ['staff_allowed' => false]);
    $this->actingAs($this->admin);
    app(LibraryScope::class)->forget();
    session([LibraryScope::SESSION_KEY => Library::query()->where('code', 'C')->value('id')]);

    Livewire::test(Members::class)
        ->set('tab', 'staff')
        ->assertDontSee('Kiran');
});

it('keeps a librarian to their own library’s students, even through a crafted call', function () {
    $ravi = $this->libraryStaff('Ravi');
    $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $senior = $this->makeLibrary('Senior Library', 'S', ['VI'], [$ravi]);
    $aman = $this->libraryStudent('VI', 'Aman');
    asLibrarian($this);

    Livewire::test(Members::class)
        ->assertDontSee('Aman')
        ->set('class', $this->classes['VI']->id)
        ->assertDontSee('Aman')
        ->call('confirmBlock', 'student:'.$aman->id)
        ->assertSet('blocking', null)
        ->set('blocking', 'student:'.$aman->id)
        ->set('blockReason', 'x')
        ->call('block');

    expect(LibraryMember::query()->where('library_id', $senior->id)->exists())->toBeFalse();
});

it('refuses block to somebody with the page but not its Edit action', function () {
    $this->makeLibrary('Library', 'L', ['V'], [$this->asha]);
    $riya = $this->libraryStudent('V', 'Riya');
    $role = Role::query()->findOrFail($this->ashaLogin->role_id);
    app(PermissionService::class)->setMany($role, ['library.members:edit'], false);
    app(RoleAbilities::class)->forget();
    asLibrarian($this);

    Livewire::test(Members::class)
        ->assertDontSee('Allow books again')
        ->call('confirmBlock', 'student:'.$riya->id)
        ->assertSet('blocking', null)
        ->assertDispatched('toast', variant: 'error');
});
