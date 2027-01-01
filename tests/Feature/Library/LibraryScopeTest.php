<?php

use App\Livewire\Library\LibrarySwitcher;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\School;
use App\Support\Access\Abilities;
use App\Support\Access\LibraryScope;
use App\Support\Context\SchoolContext;
use App\Support\Navigation\Menu;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| Who sees which library (L-03, L-04): a librarian only their own, admin
| and principal every one; the switcher; the pages behind their abilities.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->scope = app(LibraryScope::class);

    $this->asha = $this->libraryStaff('Asha');
    $this->ravi = $this->libraryStaff('Ravi');
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI', 'VII'], [$this->ravi, $this->asha]);
    $this->third = $this->makeLibrary('Old Library', 'O', [], [$this->ravi], ['is_active' => false]);

    $this->ashaLogin = $this->libraryUser('librarian', $this->asha);
    $this->raviLogin = $this->libraryUser('librarian', $this->ravi);
    $this->principal = $this->libraryUser('principal');
    $this->teacher = $this->libraryUser('teacher');
    $this->scope->forget();
});

it('shows a librarian only their own active libraries', function () {
    expect($this->scope->libraries($this->raviLogin)->pluck('name')->all())->toBe(['Senior Library'])
        ->and($this->scope->libraries($this->ashaLogin)->pluck('name')->all())->toBe(['Primary Library', 'Senior Library'])
        ->and($this->scope->allows($this->primary, $this->raviLogin))->toBeFalse()
        ->and($this->scope->hasSeveral($this->raviLogin))->toBeFalse()
        ->and($this->scope->hasSeveral($this->ashaLogin))->toBeTrue();
});

it('shows admin, principal and super admin every active library', function () {
    expect($this->scope->libraries($this->principal)->pluck('name')->all())->toBe(['Primary Library', 'Senior Library'])
        ->and($this->scope->libraries($this->admin)->count())->toBe(2)
        ->and($this->scope->libraries($this->teacher)->count())->toBe(0);
});

it('keeps the chosen library in the session, and refuses one that is not theirs', function () {
    $this->actingAs($this->ashaLogin);

    expect($this->scope->current()?->id)->toBe($this->primary->id);

    $this->scope->choose($this->senior);
    expect($this->scope->current()?->id)->toBe($this->senior->id);

    $this->actingAs($this->raviLogin);
    $this->scope->forget();
    expect(fn () => $this->scope->choose($this->primary))->toThrow(AuthorizationException::class);
    // A chosen library that is not theirs falls back to their first.
    session([LibraryScope::SESSION_KEY => $this->primary->id]);
    expect($this->scope->current()?->id)->toBe($this->senior->id);
});

it('narrows any library query to the login’s libraries', function () {
    $this->bookWithCopies($this->primary, 'Panchatantra', 1);
    $this->bookWithCopies($this->senior, 'Wings of Fire', 1);

    $titles = $this->scope->onLibraries(LibraryBook::query(), $this->raviLogin)->pluck('title')->all();

    expect($titles)->toBe(['Wings of Fire'])
        ->and($this->scope->onLibraries(LibraryBook::query(), $this->teacher)->count())->toBe(0);
});

it('never shows another school’s libraries', function () {
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    Library::withoutGlobalScopes()->create(['school_id' => $other->id, 'name' => 'Their Library', 'code' => 'T']); // scope-exempt: another school's row, on purpose

    app(SchoolContext::class)->forget();
    $this->scope->forget();

    expect($this->scope->libraries($this->admin)->pluck('name')->all())->not->toContain('Their Library');
});

it('draws the switcher only for two libraries or more', function () {
    $this->actingAs($this->raviLogin);
    Livewire::test(LibrarySwitcher::class)->assertDontSee('Senior Library');

    $this->actingAs($this->ashaLogin);
    $this->scope->forget();
    Livewire::test(LibrarySwitcher::class)
        ->assertSee('Primary Library')
        ->assertSee('Senior Library')
        ->call('switchTo', $this->senior->id)
        ->assertRedirect();

    expect(session(LibraryScope::SESSION_KEY))->toBe($this->senior->id);
});

it('gives the librarian every library page but setup, and admin all of them', function () {
    $desk = ['library.counter', 'library.books', 'library.members', 'library.overdue', 'library.reports'];

    foreach ($desk as $ability) {
        expect(Abilities::allows($this->raviLogin, $ability))->toBeTrue()
            ->and(Abilities::allows($this->principal, $ability))->toBeTrue()
            ->and(Abilities::allows($this->teacher, $ability))->toBeFalse();
    }

    expect(Abilities::allows($this->raviLogin, 'library.setup'))->toBeFalse()
        ->and(Abilities::allows($this->principal, 'library.setup'))->toBeTrue()
        ->and(Abilities::allows($this->raviLogin, 'library.counter:add'))->toBeTrue()
        ->and(Abilities::allows($this->raviLogin, 'library.books:delete'))->toBeTrue()
        ->and(Abilities::allows($this->raviLogin, 'dashboard.library'))->toBeTrue()
        ->and(Abilities::allows($this->principal, 'library.setup:delete'))->toBeTrue();
});

it('opens each library page to its ability and refuses everybody else', function () {
    $pages = [
        'library.counter' => '/library/counter',
        'library.books' => '/library/books',
        'library.import' => '/library/books/import',
        'library.members' => '/library/members',
        'library.overdue' => '/library/overdue',
        'library.reports' => '/library/reports',
    ];

    foreach ($pages as $name => $path) {
        expect(route($name, absolute: false))->toBe($path);
        $this->actingAs($this->raviLogin)->get($path)->assertOk();
        $this->actingAs($this->teacher)->get($path)->assertForbidden();
    }

    $this->actingAs($this->raviLogin)->get('/library/setup')->assertForbidden();
    $this->actingAs($this->principal)->get('/library/setup')->assertOk()->assertSee('Primary Library');
});

it('puts the Library group in the sidebar with the counter first', function () {
    $group = collect(Menu::sections()[__('Library')]);

    // library.class-late: a class teacher's own class, read only - hidden from whoever has Late books.
    expect($group->pluck('route')->all())->toBe(['library.counter', 'library.books', 'library.members', 'library.overdue', 'library.class-late', 'library.mine', 'library.reports', 'library.setup']);

    $this->actingAs($this->raviLogin)->get('/library/counter')
        ->assertSee('href="'.route('library.counter').'"', false)
        ->assertDontSee('href="'.route('library.class-late').'"', false)
        ->assertDontSee('href="'.route('library.setup').'"', false);
});
