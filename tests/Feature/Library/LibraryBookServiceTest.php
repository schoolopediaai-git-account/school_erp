<?php

use App\Exceptions\DomainRefusal;
use App\Models\Library\LibraryCopy;
use App\Models\Lookup;
use App\Services\Library\LibraryBookService;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SetsUpLibrary;

/*
| Books, copies and book numbers (L-05): P-0001 from the library's prefix,
| the school's own numbers, unique across the school, never reused.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->books = app(LibraryBookService::class);
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V']);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI', 'VII']);
});

it('numbers copies from the library prefix', function () {
    $copies = $this->bookWithCopies($this->primary, 'Panchatantra', 3);

    expect($copies->pluck('accession_no')->all())->toBe(['P-0001', 'P-0002', 'P-0003'])
        ->and($copies->pluck('status')->unique()->all())->toBe([LibraryCopy::STATUS_AVAILABLE])
        ->and($this->books->nextAccessionNo($this->primary))->toBe('P-0004')
        ->and($this->books->nextAccessionNo($this->senior))->toBe('S-0001');
});

it('takes the school’s own numbers first, then carries on the series', function () {
    $book = $this->libraryBook($this->primary, 'Ramayana');

    $copies = $this->books->addCopies($book, 3, ['OLD-17', 'P-0120']);

    expect($copies->pluck('accession_no')->all())->toBe(['OLD-17', 'P-0120', 'P-0121']);
});

it('refuses a number already used anywhere in the school, or written twice', function () {
    $this->bookWithCopies($this->senior, 'Wings of Fire', 1);
    $book = $this->libraryBook($this->primary, 'Ramayana');

    expect(fn () => $this->books->addCopies($book, 1, ['S-0001']))->toThrow(DomainRefusal::class, 'Book number S-0001 is already used for “Wings of Fire”.')
        ->and(fn () => $this->books->addCopies($book, 2, ['A-1', 'a-1']))->toThrow(DomainRefusal::class, 'typed twice');

    expect(LibraryCopy::query()->where('library_book_id', $book->id)->count())->toBe(0);
});

it('never hands out a removed copy’s number again', function () {
    $copies = $this->bookWithCopies($this->primary, 'Panchatantra', 2);

    $this->books->removeCopy($copies->last());

    expect($this->books->nextAccessionNo($this->primary))->toBe('P-0003');
});

it('refuses no copies, or too many at once', function () {
    $book = $this->libraryBook($this->primary, 'Ramayana');

    expect(fn () => $this->books->addCopies($book, 0))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->books->addCopies($book, LibraryBookService::MAX_COPIES + 1))->toThrow(DomainRefusal::class);
});

it('keeps category and language as school list codes', function () {
    $book = $this->books->save(null, ['library_id' => $this->primary->id, 'title' => 'A Brief History of Time', 'category_code' => 'SCIENCE', 'language_code' => 'ENGLISH', 'price' => '350']);

    expect($book->category_code)->toBe('SCIENCE')
        ->and($book->lookupLabel('category_code'))->toBe('Science')
        ->and($book->category_id)->toBe(Lookup::query()->where('type', 'library_category')->where('code', 'SCIENCE')->value('id'))
        ->and($book->price)->toBe('350.00');

    expect(fn () => $this->books->save(null, ['library_id' => $this->primary->id, 'title' => 'X', 'category_code' => 'NOPE']))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->books->save(null, ['library_id' => $this->primary->id, 'title' => '']))
        ->toThrow(ValidationException::class);
});

it('moves a book’s copies with it to the other library', function () {
    $copies = $this->bookWithCopies($this->primary, 'Panchatantra', 2);
    $book = $copies->first()->book;

    $this->books->save($book, ['library_id' => $this->senior->id, 'title' => 'Panchatantra']);

    expect(LibraryCopy::query()->where('library_book_id', $book->id)->pluck('library_id')->unique()->all())->toBe([$this->senior->id]);
});

it('marks a copy lost or withdrawn, but never issued by hand', function () {
    $copy = $this->bookWithCopies($this->primary, 'Panchatantra', 1)->first();

    $this->books->setCopyStatus($copy, LibraryCopy::STATUS_WITHDRAWN);
    expect($copy->fresh()->status)->toBe(LibraryCopy::STATUS_WITHDRAWN);

    expect(fn () => $this->books->setCopyStatus($copy, LibraryCopy::STATUS_ISSUED))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->books->setCopyStatus($copy, 'stolen'))->toThrow(DomainRefusal::class);
});

it('finds a copy by its number in any library', function () {
    $this->bookWithCopies($this->senior, 'Wings of Fire', 1);

    expect($this->books->findCopy(' s-0001 ')?->accession_no)->toBe('S-0001')
        ->and($this->books->findCopy('X-9'))->toBeNull()
        ->and($this->books->findCopy(''))->toBeNull();
});
