<?php

use App\Livewire\Library\Counter;
use App\Livewire\Settings\Permissions;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\LibraryScope;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| Every tick of the Library group on Settings -> Permissions does what it
| says, and every button on Give / take back books has its tick.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha], ['fine_enabled' => true, 'fine_per_day' => '2', 'fine_max' => '100']);
    $this->riya = $this->libraryStudent('V', 'Riya', ['admission_no' => 'ADM-101']);
    $this->login = $this->libraryUser('librarian', $this->asha);
    $this->role = Role::query()->where('code', 'librarian')->firstOrFail();
    app(LibraryScope::class)->forget();

    $this->take = function (string $tick) {
        app(PermissionService::class)->set($this->role, $tick, false);
        app(RoleAbilities::class)->forget();
        $this->actingAs($this->login->fresh());
    };
    $this->out = function () {
        $copy = $this->bookWithCopies($this->library, 'Panchatantra', 1)->first();

        return app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$copy])->first();
    };
});

it('offers a tick for each job on Give / take back books, in plain words', function () {
    $rows = collect(Abilities::catalogue()[__('Library')])->keyBy('ability');

    expect(array_column($rows['library.counter']['actions'], 'label', 'ability'))->toBe([
        'library.counter:add' => 'Give a book',
        'library.counter:edit' => 'Take back a book',
        'library.counter:renew' => 'Give more days',
        'library.counter:fine' => 'Remove a fine or mark it paid',
        'library.counter:delete' => 'Delete a wrong entry',
    ])->and(array_column($rows['library.members']['actions'], 'label', 'ability'))->toBe([
        'library.members:add' => 'Add a member',
        'library.members:edit' => 'Stop or allow a member',
    ]);

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $this->role->id)
        ->assertSee('Give more days')
        ->assertSee('Remove a fine or mark it paid');
});

it('has no Library tick that no screen asks for', function () {
    $code = collect([...File::allFiles(app_path('Livewire/Library')), ...File::allFiles(resource_path('views/livewire/library'))])
        ->map(fn ($file) => $file->getContents())->implode("\n");

    $dead = array_filter(PageActions::all(), fn (string $tick) => str_starts_with($tick, 'library.') && ! str_contains($code, "'{$tick}'"));

    expect(array_values($dead))->toBe([]);
});

it('gives the librarian every one of them to start with', function () {
    foreach (['add', 'edit', 'renew', 'fine', 'delete'] as $action) {
        expect(Abilities::allows($this->login, 'library.counter:'.$action))->toBeTrue();
    }

    expect(Abilities::allows($this->login, 'library.members:add'))->toBeTrue();
});

it('takes a book back without the more-days tick, which hides only that', function () {
    $issue = ($this->out)();
    ($this->take)('library.counter:renew');

    Livewire::test(Counter::class)
        ->assertSeeHtml('dusk="return-'.$issue->id.'"')
        ->assertDontSee('Give more days')
        ->call('renew', $issue->id)
        ->assertDispatched('toast', variant: 'error')
        ->call('showReturn', $issue->library_copy_id)
        ->call('takeBack')
        ->assertDispatched('toast', variant: 'success');

    expect($issue->fresh()->renew_count)->toBe(0)->and($issue->fresh()->isOpen())->toBeFalse();
});

it('gives more days without the take-back tick, which hides only that', function () {
    $issue = ($this->out)();
    ($this->take)('library.counter:edit');

    Livewire::test(Counter::class)
        ->assertDontSeeHtml('dusk="return-'.$issue->id.'"')
        ->assertSee('Give more days')
        ->call('renew', $issue->id)
        ->call('showReturn', $issue->library_copy_id)
        ->call('takeBack')
        ->assertDispatched('toast', variant: 'error');

    expect($issue->fresh()->renew_count)->toBe(1)->and($issue->fresh()->isOpen())->toBeTrue();
});

it('shows a fine but no button on it without the fine tick', function () {
    $issue = ($this->out)();
    $issue->forceFill(['issued_at' => now()->subDays(20), 'due_on' => today()->subDays(3)->toDateString()])->save();
    ($this->take)('library.counter:fine');

    Livewire::test(Counter::class)
        ->call('showReturn', $issue->library_copy_id)
        ->call('takeBack')
        ->assertSee('late fine added to the fees')
        ->assertDontSee('See the fine')
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSee('Fines to pay')
        ->assertDontSee('Remove fine');
});

it('makes a member at the counter only with the Members tick for it', function () {
    $this->library->update(['auto_membership' => false]);
    app(LibraryScope::class)->forget();
    ($this->take)('library.members:add');

    Livewire::test(Counter::class)
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSee('is not a member of')
        ->assertDontSeeHtml('dusk="make-member"')
        ->call('makeMember')
        ->assertDispatched('toast', variant: 'error');

    expect(LibraryMember::query()->count())->toBe(0);
});

it('hides the wrong-entry button without its tick', function () {
    $issue = ($this->out)();
    ($this->take)('library.counter:delete');

    Livewire::test(Counter::class)
        ->assertDontSee('Wrong entry')
        ->call('confirmCancel', $issue->id)
        ->assertSet('cancelling', null);

    expect(LibraryIssue::query()->open()->count())->toBe(1);
});

it('gives the two new ticks to an edited role and a person that had Edit, and keeps a taken-away one', function () {
    app(PermissionService::class)->setMany($this->role, ['library.counter:renew', 'library.counter:fine'], false);
    $teacher = Role::query()->where('code', 'teacher')->firstOrFail();
    app(PermissionService::class)->set($teacher, 'library.counter', true);
    DB::table('user_abilities')->insert(['user_id' => $this->login->id, 'ability' => 'library.counter:edit', 'granted' => false]);

    $migration = require database_path('migrations/2026_12_31_110000_split_library_counter_ticks.php');
    $migration->up();
    $migration->up();

    $ticks = ['library.counter:renew', 'library.counter:fine'];
    expect(RoleAbility::query()->where('role_id', $this->role->id)->whereIn('ability', $ticks)->count())->toBe(2)
        ->and(RoleAbility::query()->where('role_id', $teacher->id)->whereIn('ability', $ticks)->count())->toBe(0)
        ->and(DB::table('user_abilities')->where('user_id', $this->login->id)->whereIn('ability', $ticks)->pluck('granted')->map(fn ($g) => (bool) $g)->all())->toBe([false, false]);
});
