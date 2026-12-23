<?php

use App\Jobs\ImportLibraryBooks;
use App\Livewire\Library\BookImports;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryBookImport;
use App\Models\Library\LibraryCopy;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\User;
use App\Services\Library\LibraryBookImportService;
use App\Support\Access\LibraryScope;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| Books from Excel (L-10): the sheet is checked into a preview first - good
| lines, lines in red with a plain reason, values not on a list with a "did
| you mean" and an "add it?", books that only gain copies - and only the good
| lines are saved, on the queue, through LibraryBookService.
*/

uses(SetsUpLibrary::class);

const BOOK_HEADINGS = ['Title', 'Author', 'Publisher', 'Edition', 'Year', 'Category', 'Language', 'ISBN', 'Copies', 'Rack', 'Price', 'Book number'];

/** @param list<list<string|int|float|null>> $rows */
function bookSheet(array $rows, string $name = 'books.xlsx', ?array $headings = null): UploadedFile
{
    $temp = tempnam(sys_get_temp_dir(), 'lib').'.xlsx';
    Sheet::write($temp, 'Books', $headings ?? BOOK_HEADINGS, $rows);
    $file = UploadedFile::fake()->createWithContent($name, (string) file_get_contents($temp));
    @unlink($temp);

    return $file;
}

/** A row by heading, the rest blank. @param array<string, mixed> $values */
function bookRow(array $values): array
{
    return array_map(fn (string $h) => $values[$h] ?? null, BOOK_HEADINGS);
}

beforeEach(function () {
    Storage::fake('local');
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI']);
    $this->librarian = $this->libraryUser('librarian', $this->asha);
    $this->actingAs($this->librarian);
    app(LibraryScope::class)->forget();
    $this->imports = app(LibraryBookImportService::class);
});

it('offers a sample file with the columns, Title marked', function () {
    $response = Livewire::test(BookImports::class)->call('sample');
    $response->assertFileDownloaded('library-books-sample.xlsx');
});

it('checks the sheet into a preview and saves nothing until told', function () {
    $this->bookWithCopies($this->primary, 'Godan', 1, ['author' => 'Premchand', 'isbn' => '9788171672813']);

    $import = $this->imports->start(bookSheet([
        bookRow(['Title' => 'Panchatantra', 'Author' => 'Vishnu Sharma', 'Category' => 'Story', 'Language' => 'hindi', 'Copies' => 3, 'Rack' => 'R-1', 'Price' => '₹120', 'Year' => 2019]),
        bookRow(['Author' => 'Nobody']),
        bookRow(['Title' => 'Atoms', 'Category' => 'Sciense']),
        bookRow(['Title' => 'Tintin', 'Category' => 'Graphic novels']),
        bookRow(['Title' => 'Godan', 'Author' => 'Premchand', 'Copies' => 2]),
        bookRow(['Title' => 'Godan (new print)', 'ISBN' => '978-81-7167-281-3']),
        bookRow(['Title' => 'Panchatantra', 'Author' => 'vishnu sharma']),
        bookRow(['Title' => 'Bad copies', 'Copies' => 'many']),
        bookRow(['Title' => 'Old year', 'Year' => 1200]),
    ]), $this->librarian, $this->primary);

    $import->refresh();
    expect($import->status)->toBe('PREVIEW')
        ->and(LibraryBook::query()->count())->toBe(1)
        ->and($import->preview)->toMatchArray([
            'good' => 4, 'bad' => 5, 'new_books' => 1, 'adds_copies' => 3, 'copies' => 3 + 2 + 1 + 1,
        ]);

    $reasons = $import->rejects()->orderBy('row_number')->get()->mapWithKeys(fn ($r) => [$r->line() => $r->reason])->all();
    expect($reasons[3])->toBe('Title is empty. Every book needs a title.')
        ->and($reasons[4])->toBe('Category “Sciense” is not on your list. Did you mean “Science”?')
        ->and($reasons[5])->toBe('Category “Graphic novels” is not on your list yet.')
        ->and($reasons[9])->toContain('Copies “many” is wrong. Type a whole number')
        ->and($reasons[10])->toContain('Year “1200” is wrong. Type a year');

    $unknown = collect($import->preview['unknown']);
    expect($unknown->pluck('value')->all())->toBe(['Sciense', 'Graphic novels'])
        ->and($unknown->firstWhere('value', 'Sciense')['suggestion'])->toBe('Science');

    $matches = collect($import->preview['matches']);
    expect($matches->firstWhere('line', 6)['to'])->toBe('Godan')
        ->and($matches->firstWhere('line', 7)['to'])->toBe('Godan')
        ->and($matches->firstWhere('line', 8)['line_of'])->toBe(2);
});

it('adds a value to the list from the preview and checks the sheet again', function () {
    $import = $this->imports->start(bookSheet([
        bookRow(['Title' => 'Tintin in Tibet', 'Category' => 'Graphic novels']),
    ]), $this->librarian, $this->primary);

    Livewire::test(BookImports::class)
        ->assertSee('is not in your book categories yet')
        ->call('addToList', 'library_category', 'Graphic novels')
        ->assertDispatched('toast', variant: 'success');

    expect(Lookup::query()->where('type', 'library_category')->where('name', 'Graphic novels')->exists())->toBeTrue()
        ->and($import->fresh()->preview)->toMatchArray(['good' => 1, 'bad' => 0]);
});

it('saves only the good lines, adds copies to the same book, and keeps the rest for a workbook', function () {
    $godan = $this->bookWithCopies($this->primary, 'Godan', 1, ['author' => 'Premchand'])->first()->book;
    $this->bookWithCopies($this->senior, 'Elsewhere', 1, ['author' => 'X']); // takes S-0001

    $c = Livewire::test(BookImports::class)
        ->set('file', bookSheet([
            bookRow(['Title' => 'Panchatantra', 'Category' => 'Story', 'Copies' => 2, 'Book number' => 'OLD-1, OLD-2, OLD-3']),
            bookRow(['Title' => 'Godan', 'Author' => 'PREMCHAND', 'Copies' => 2]),
            bookRow(['Title' => 'Taken number', 'Book number' => 'S-0001']),
            bookRow(['Title' => 'Twice', 'Book number' => 'OLD-3']),
            bookRow([]),
            bookRow(['Title' => 'Panchatantra', 'Copies' => 1]),
        ]))
        ->call('check')
        ->assertHasNoErrors()
        ->assertSee('Check before saving')
        ->assertSee('Book number S-0001 is already used for “Elsewhere”.')
        ->assertSee('Book number OLD-3 is also on line 2.');

    $import = LibraryBookImport::query()->firstOrFail();
    expect($import->preview)->toMatchArray(['good' => 3, 'bad' => 2, 'new_books' => 1, 'adds_copies' => 2]);

    $c->call('badLines')->assertFileDownloaded('books-not-imported-'.now()->format('Y-m-d').'.xlsx');

    $c->call('$set', 'confirmingSave', true)
        ->assertSee('Save these books?')
        ->call('save')
        ->assertDispatched('toast', variant: 'success');

    $import->refresh();
    expect($import->status)->toBe('DONE')
        ->and($import->created_count)->toBe(1)
        ->and($import->updated_count)->toBe(2)
        ->and($import->rejected_count)->toBe(2)
        ->and($import->copies_count)->toBe(3 + 2 + 1)
        ->and($import->rejects_path)->not->toBeNull();

    $panch = LibraryBook::query()->where('title', 'Panchatantra')->firstOrFail();
    expect($panch->library_id)->toBe($this->primary->id)
        ->and($panch->category_code)->toBe('STORY')
        ->and($panch->created_by)->toBe($this->librarian->id)
        ->and($panch->copies()->orderBy('id')->pluck('accession_no')->all())->toBe(['OLD-1', 'OLD-2', 'OLD-3', 'P-0004'])
        ->and($godan->copies()->count())->toBe(3)
        ->and(LibraryBook::query()->where('library_id', $this->primary->id)->count())->toBe(2);

    $c->call('notImported', $import->id)->assertFileDownloaded('books-not-imported.xlsx');
});

it('goes into the library chosen, and only one this login works in', function () {
    $this->actingAs($this->admin);
    app(LibraryScope::class)->forget();

    Livewire::test(BookImports::class)
        ->set('libraryId', $this->senior->id)
        ->set('file', bookSheet([bookRow(['Title' => 'Senior book'])]))
        ->call('check')
        ->call('save');

    expect(LibraryBook::query()->where('title', 'Senior book')->value('library_id'))->toBe($this->senior->id);

    // The primary librarian cannot send a sheet into the senior library.
    $this->actingAs($this->librarian);
    app(LibraryScope::class)->forget();

    Livewire::test(BookImports::class)
        ->set('libraryId', $this->senior->id)
        ->set('file', bookSheet([bookRow(['Title' => 'Sneaky'])]))
        ->call('check')
        ->assertHasErrors(['libraryId']);

    expect(LibraryBookImport::query()->where('original_name', 'books.xlsx')->where('library_id', $this->senior->id)->count())->toBe(1);
});

it('throws a preview away, file and all', function () {
    $import = $this->imports->start(bookSheet([bookRow(['Title' => 'One'])]), $this->librarian, $this->primary);
    $path = $import->path;

    Livewire::test(BookImports::class)->call('discard');

    expect(LibraryBookImport::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(LibraryBook::query()->count())->toBe(0);
});

it('refuses a sheet without the headings, and an empty one', function () {
    Livewire::test(BookImports::class)
        ->set('file', bookSheet([['x', 'y']], headings: ['Name', 'Writer']))
        ->call('check')
        ->assertHasErrors(['file']);

    Livewire::test(BookImports::class)
        ->set('file', bookSheet([]))
        ->call('check')
        ->assertHasErrors(['file']);

    expect(LibraryBookImport::query()->count())->toBe(0);
});

it('reads headings in any order and ignores unknown columns', function () {
    $import = $this->imports->start(bookSheet(
        [['R-2', 'Ignored', 'Gitanjali', 'Tagore', '2']],
        headings: ['Rack', 'Something else', 'title', 'AUTHOR', 'Copies'],
    ), $this->librarian, $this->primary);

    $this->imports->confirm($import->refresh());

    $book = LibraryBook::query()->where('title', 'Gitanjali')->firstOrFail();
    expect($book->author)->toBe('Tagore')->and($book->rack)->toBe('R-2')->and($book->copies()->count())->toBe(2);
});

it('checks a sheet of 5,000 lines in seconds, then saves it a chunk at a time', function () {
    $rows = [];
    for ($i = 1; $i <= 5000; $i++) {
        $rows[] = bookRow(['Title' => 'Book '.$i, 'Author' => 'Author '.($i % 300), 'Category' => $i % 2 ? 'Story' : 'Science', 'Copies' => 1]);
    }

    $started = microtime(true);
    $import = $this->imports->start(bookSheet($rows, 'big.xlsx'), $this->librarian, $this->primary);
    $seconds = microtime(true) - $started;

    expect($import->refresh()->status)->toBe('PREVIEW')
        ->and($import->preview['good'])->toBe(5000)
        ->and($seconds)->toBeLessThan(20.0);

    // The save is queued and runs a hundred lines per job, each job queuing
    // the next - one chunk is enough to show it.
    Queue::fake();
    $this->imports->confirm($import);
    Queue::assertPushedOn('imports', ImportLibraryBooks::class);

    expect($this->imports->runChunk($import->refresh()))->toBeTrue()
        ->and($import->refresh()->processed_rows)->toBe(100)
        ->and($import->status)->toBe('RUNNING')
        ->and(LibraryCopy::query()->where('library_id', $this->primary->id)->count())->toBe(100);
});

it('is a 403 for somebody without the Books ability', function () {
    $this->actingAs(User::factory()->create(['role_id' => Role::query()->where('code', 'teacher')->value('id')]));

    $this->get(route('library.import'))->assertForbidden();
});

it('lists only the imports of this login’s libraries', function () {
    $this->actingAs($this->admin);
    app(LibraryScope::class)->forget();
    $import = $this->imports->start(bookSheet([bookRow(['Title' => 'Senior only'])], 'senior.xlsx'), $this->admin, $this->senior);
    $this->imports->confirm($import->refresh());

    $this->actingAs($this->librarian);
    app(LibraryScope::class)->forget();
    app(LookupCatalogue::class)->forget();

    Livewire::test(BookImports::class)->assertDontSee('senior.xlsx')->assertSee('No files added yet');
});

it('covers the page while the sheet is checked and while it is saved, but never over the preview', function () {
    $import = $this->imports->start(bookSheet([
        bookRow(['Title' => 'Panchatantra', 'Copies' => 1]),
        bookRow(['Title' => 'Godan', 'Copies' => 1]),
    ], 'two-books.xlsx'), $this->librarian, $this->primary);

    // The preview waits for the librarian to read it and press Save.
    $import->refresh();
    expect($import->status)->toBe('PREVIEW');
    Livewire::test(BookImports::class)->assertViewHas('background', null);

    // Being checked: no count on the way, so the bar has no number.
    $import->update(['status' => 'CHECKING', 'total_rows' => 2]);
    expect(Livewire::test(BookImports::class)->viewData('background'))->toBe([
        'steps' => ['Saving the file', 'Checking the lines'],
        'step' => 2,
        'count' => '2 lines',
        'note' => 'two-books.xlsx',
        'percent' => null,
        'finished' => false,
    ]);

    // Saved on the queue after Save.
    $import->update(['status' => 'QUEUED', 'processed_rows' => 0]);
    expect(Livewire::test(BookImports::class)->viewData('background'))->toMatchArray([
        'steps' => ['Checking the lines', 'Starting to save', 'Saving the lines'],
        'step' => 2,
        'percent' => 10,
    ]);

    $import->update(['status' => 'RUNNING', 'processed_rows' => 1]);
    expect(Livewire::test(BookImports::class)->viewData('background'))->toMatchArray([
        'step' => 3, 'count' => '1 of 2 lines', 'percent' => 60,
    ]);

    foreach (['DONE', 'FAILED'] as $status) {
        $import->update(['status' => $status]);
        Livewire::test(BookImports::class)->assertViewHas('background', null);
    }
});

it('gives back the lines not saved under the sheet\'s own columns, and takes that file back fixed (owner 2026-11-13)', function () {
    $c = Livewire::test(BookImports::class)
        ->set('file', bookSheet([
            bookRow(['Title' => 'Panchatantra', 'Copies' => 2]),
            bookRow(['Title' => 'Bad copies', 'Copies' => 'many']),
            bookRow(['Author' => 'Nobody', 'Copies' => 1]),
        ]))
        ->call('check')
        ->assertSee('Download 2 rows not imported (Excel)');

    // The preview's red lines: the same file as after saving.
    $preview = workbookSheets(downloadedWorkbook($c->call('badLines')));
    expect(array_keys($preview))->toBe(['Books'])
        ->and($preview['Books'][0])->toBe([...BOOK_HEADINGS, 'Why not imported'])
        ->and(count($preview['Books']))->toBe(3);

    $c->call('$set', 'confirmingSave', true)->call('save');
    $import = LibraryBookImport::query()->firstOrFail();
    expect($import->status)->toBe('DONE')->and($import->rejected_count)->toBe(2);

    $file = downloadedWorkbook($c->call('notImported', $import->id));
    $rows = workbookSheets($file)['Books'];

    expect($rows[0])->toBe([...BOOK_HEADINGS, 'Why not imported'])
        ->and($rows[1][0])->toBe('Bad copies')
        ->and($rows[1][8])->toBe('many')
        ->and($rows[1][12])->toStartWith('Row 3: Copies “many” is wrong.')
        ->and($rows[2][12])->toBe('Row 4: Title is empty. Every book needs a title.');

    // "Bad copies" fixed, the line without a title not: the file goes back.
    Livewire::test(BookImports::class)
        ->set('file', fixedWorkbook($file, function (array $rows) {
            $rows[1][8] = 2;

            return $rows;
        }))
        ->call('check')
        ->assertHasNoErrors()
        ->call('$set', 'confirmingSave', true)
        ->call('save');

    $again = LibraryBookImport::query()->latest('id')->firstOrFail();
    expect($again->status)->toBe('DONE')
        ->and($again->created_count)->toBe(1)
        ->and($again->rejected_count)->toBe(1)
        ->and(LibraryBook::query()->where('title', 'Bad copies')->firstOrFail()->copies()->count())->toBe(2)
        // Panchatantra was not in the file: its copies are not added twice.
        ->and(LibraryBook::query()->where('title', 'Panchatantra')->firstOrFail()->copies()->count())->toBe(2);
});
