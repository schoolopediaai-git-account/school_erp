<?php

use App\Exceptions\DomainRefusal;
use App\Models\Library\Library;
use App\Models\Library\LibraryClass;
use App\Models\Library\LibraryStaff;
use App\Services\Library\LibrarySetupService;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SetsUpLibrary;

/*
| Library setup (L-05, L-06): a library, its classes, its librarians and its
| rules - and the rule that a class belongs to one library only.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->setup = app(LibrarySetupService::class);
});

it('makes a library with its classes, librarians and rules', function () {
    $asha = $this->libraryStaff('Asha');
    $library = $this->makeLibrary('Primary Library', 'p', ['V', 'VI'], [$asha], ['loan_days' => 7, 'max_books_student' => 1]);

    expect($library->code)->toBe('P')
        ->and($library->loan_days)->toBe(7)
        ->and($library->max_books_student)->toBe(1)
        ->and($library->auto_membership)->toBeTrue()
        ->and($library->fine_enabled)->toBeFalse()
        ->and($library->classes->pluck('code')->sort()->values()->all())->toBe(['V', 'VI'])
        ->and($library->librarians->pluck('id')->all())->toBe([$asha->id]);
});

it('refuses a class that is already in another library, naming it', function () {
    $this->makeLibrary('Primary Library', 'P', ['V', 'VI']);

    try {
        $this->makeLibrary('Senior Library', 'S', ['VI', 'VII']);
        $this->fail('Expected a refusal');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('classIds')
            ->and($e->getMessage())->toContain('Class VI is already in Primary Library.');
    }

    expect(Library::query()->count())->toBe(1)
        ->and(LibraryClass::query()->count())->toBe(2);
});

it('keeps its own classes when a library is edited, and drops the ones untaken', function () {
    $asha = $this->libraryStaff('Asha');
    $ravi = $this->libraryStaff('Ravi');
    $library = $this->makeLibrary('Library', 'L', ['V', 'VI'], [$asha]);

    $saved = $this->setup->save($library, [...$library->only(array_keys(LibrarySetupService::rules())), 'name' => 'Gyan Kendra'], [$this->classes['VI']->id, $this->classes['VII']->id], [$ravi->id]);

    expect($saved->name)->toBe('Gyan Kendra')
        ->and($saved->classes->pluck('code')->sort()->values()->all())->toBe(['VI', 'VII'])
        ->and(LibraryStaff::query()->pluck('staff_id')->all())->toBe([$ravi->id]);
});

it('lists the classes no library serves', function () {
    $this->makeLibrary('Library', 'L', ['V']);

    expect($this->setup->unassignedClasses()->pluck('code')->all())->toBe(['VI', 'VII']);
});

it('refuses a duplicate prefix or a prefix with symbols', function (array $data, string $field) {
    $this->makeLibrary('Primary Library', 'P');

    try {
        $this->makeLibrary('Senior Library', 'S', [], [], $data);
        $this->fail('Expected a validation error');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
    }
})->with([
    'same prefix' => [['code' => 'P'], 'code'],
    'symbol in prefix' => [['code' => 'S-1'], 'code'],
    'same name' => [['name' => 'Primary Library'], 'name'],
    'no loan days' => [['loan_days' => 0], 'loan_days'],
    'fine on, no amount' => [['fine_enabled' => true, 'fine_per_day' => ''], 'fine_per_day'],
]);

it('removes an empty library and frees its classes and code', function () {
    $library = $this->makeLibrary('Library', 'L', ['V', 'VI'], [$this->libraryStaff('Asha')]);

    $this->setup->remove($library);

    expect(Library::query()->count())->toBe(0)
        ->and(Library::withTrashed()->count())->toBe(1)
        ->and(LibraryClass::query()->count())->toBe(0)
        ->and(LibraryStaff::query()->count())->toBe(0);

    // The same code and classes can be used again at once.
    $again = $this->makeLibrary('Library', 'L', ['V', 'VI']);
    expect($again->classes)->toHaveCount(2);
});

it('refuses to remove a library that still has books', function () {
    $library = $this->makeLibrary('Library', 'L', ['V']);
    $this->bookWithCopies($library, 'Panchatantra', 2);

    expect(fn () => $this->setup->remove($library))->toThrow(DomainRefusal::class, 'Library still has a book');
    expect(Library::query()->count())->toBe(1);
});
