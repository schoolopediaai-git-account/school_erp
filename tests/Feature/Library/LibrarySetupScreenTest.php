<?php

use App\Livewire\Library\LibrarySetup;
use App\Livewire\Settings\LookupMaster;
use App\Models\Library\Library;
use App\Models\Library\LibraryClass;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| The Library setup screen (L-06): add, edit, the class already elsewhere,
| the banner of classes in no library, removing with the app's own confirm.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->principal = $this->libraryUser('principal');
    $this->actingAs($this->principal);
});

it('starts empty with the three steps, and offers the first library every class', function () {
    Livewire::test(LibrarySetup::class)
        ->assertSee('No library yet')
        ->assertSee('Add the library')
        ->call('startAdding')
        ->assertSet('showForm', true)
        ->assertSet('form.name', 'Library')
        ->assertSet('classIds', collect($this->classes)->pluck('id')->all())
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showForm', false);

    $library = Library::query()->firstOrFail();
    expect($library->name)->toBe('Library')
        ->and($library->code)->toBe('L')
        ->and(LibraryClass::query()->count())->toBe(3);
});

it('saves a library with its librarian and rules from the drawer', function () {
    $asha = $this->libraryStaff('Asha');

    Livewire::test(LibrarySetup::class)
        ->call('startAdding')
        ->set('form.name', 'Primary Library')
        ->set('form.code', 'p')
        ->set('form.loan_days', '7')
        ->set('form.fine_enabled', true)
        ->set('form.fine_per_day', '1')
        ->set('form.fine_max', '50')
        ->set('classIds', [$this->classes['V']->id])
        ->set('staffIds', [$asha->id])
        ->assertSee('Asha')
        ->call('save')
        ->assertHasNoErrors();

    $library = Library::query()->with('librarians')->firstOrFail();
    expect($library->code)->toBe('P')
        ->and($library->loan_days)->toBe(7)
        ->and($library->fine_enabled)->toBeTrue()
        ->and($library->fine_per_day)->toBe('1.00')
        ->and($library->fine_max)->toBe('50.00')
        ->and($library->librarians->pluck('id')->all())->toBe([$asha->id]);
});

it('shows a class already in another library, and refuses it if sent anyway', function () {
    $this->makeLibrary('Primary Library', 'P', ['V']);

    Livewire::test(LibrarySetup::class)
        ->assertSee('Class VI, Class VII are not in any library')
        ->call('startAdding')
        ->assertSee('In Primary Library')
        ->set('form.name', 'Senior Library')
        ->set('form.code', 'S')
        ->set('classIds', [$this->classes['V']->id, $this->classes['VI']->id])
        ->call('save')
        ->assertHasErrors('classIds')
        ->assertSee('Class V is already in Primary Library.')
        ->assertSet('showForm', true);

    expect(Library::query()->count())->toBe(1);
});

it('validates the fields in the drawer', function () {
    Livewire::test(LibrarySetup::class)
        ->call('startAdding')
        ->set('form.name', '')
        ->set('form.code', 'P 1')
        ->set('form.max_books_student', '0')
        ->call('save')
        ->assertHasErrors(['form.name', 'form.code', 'form.max_books_student']);
});

it('edits a library and removes it through the confirm dialog', function () {
    $library = $this->makeLibrary('Primary Library', 'P', ['V']);

    Livewire::test(LibrarySetup::class)
        ->call('edit', $library->id)
        ->assertSet('form.name', 'Primary Library')
        ->assertSet('classIds', [$this->classes['V']->id])
        ->set('form.name', 'Gyan Kendra')
        ->call('save')
        ->assertHasNoErrors()
        ->set('confirmingRemove', $library->id)
        ->assertSee('Remove Gyan Kendra?')
        ->call('remove')
        ->assertSet('confirmingRemove', null);

    expect(Library::query()->count())->toBe(0);
});

it('refuses to remove a library with books, saying why', function () {
    $library = $this->makeLibrary('Primary Library', 'P', ['V']);
    $this->bookWithCopies($library, 'Panchatantra', 1);

    Livewire::test(LibrarySetup::class)
        ->set('confirmingRemove', $library->id)
        ->call('remove')
        ->assertDispatched('toast', variant: 'error');

    expect(Library::query()->count())->toBe(1);
});

it('refuses the page to a librarian', function () {
    $this->actingAs($this->libraryUser('librarian', $this->libraryStaff('Asha')));

    Livewire::test(LibrarySetup::class)->assertForbidden();
});

it('puts book categories and languages on Settings → Lists', function () {
    expect(LookupMaster::groups())->toHaveKey('Library')
        ->and(LookupMaster::types())->toHaveKeys(['library_category', 'library_language']);

    $this->actingAs($this->admin);
    Livewire::test(LookupMaster::class)
        ->set('type', 'library_category')
        ->assertSee('Story')
        ->assertSee('Reference')
        ->set('type', 'library_language')
        ->assertSee('Bengali');
});
