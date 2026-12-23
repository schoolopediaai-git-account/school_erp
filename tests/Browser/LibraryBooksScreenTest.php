<?php

use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryBookImport;
use App\Models\Library\LibraryCopy;
use App\Services\Library\LibraryBookService;
use App\Support\Imports\Sheet;
use Laravel\Dusk\Browser;

/*
| Books, its drawers, the sticker chooser and the Excel import preview at
| 360, 768 and 1280 (L-09, L-10, L-11; ADR-018). Runs on the dev database:
| it makes a library of its own (code DQ) with a few books, and deletes all
| of it again at the end - other agents' data is never touched.
*/

function duskLibraryCleanup(): void
{
    $library = Library::withTrashed()->where('code', 'DQ')->first();

    if ($library === null) {
        return;
    }

    LibraryBookImport::query()->where('library_id', $library->id)->get()->each(function (LibraryBookImport $i) {
        $i->rejects()->delete();
        $i->delete();
    });
    LibraryCopy::withTrashed()->where('library_id', $library->id)->forceDelete();
    LibraryBook::withTrashed()->where('library_id', $library->id)->forceDelete();
    $library->librarians()->detach();
    $library->classes()->detach();
    $library->forceDelete();
}

it('holds up at phone, tablet and laptop widths', function () {
    duskLibraryCleanup();

    $library = Library::create(['name' => 'Dusk Books Library', 'code' => 'DQ', ...Library::RULE_DEFAULTS, 'is_active' => true, 'sort_order' => 999]);
    $books = app(LibraryBookService::class);

    foreach ([
        ['The Jungle Book', 'Rudyard Kipling', 'STORY', 'R-1', 3],
        ['Godan', 'Premchand', 'NOVEL', 'R-2', 2],
        ['Wings of Fire', 'A. P. J. Abdul Kalam', 'BIOGRAPHY', 'R-3, Shelf 2', 1],
        ['A very long title that a school library might well have on its shelf for older readers', 'Somebody With A Long Name', 'REFERENCE', 'R-10', 4],
    ] as [$title, $author, $category, $rack, $n]) {
        $book = $books->save(null, ['library_id' => $library->id, 'title' => $title, 'author' => $author, 'category_code' => $category, 'rack' => $rack, 'price' => '199']);
        $books->addCopies($book, $n);
    }

    $books->setCopyStatus(LibraryCopy::query()->where('accession_no', 'DQ-0004')->firstOrFail(), 'lost');

    $sheet = tempnam(sys_get_temp_dir(), 'dq').'.xlsx';
    Sheet::write($sheet, 'Books', ['Title', 'Author', 'Category', 'Language', 'Copies'], [
        ['Panchatantra', 'Vishnu Sharma', 'Story', 'Hindi', 2],
        ['Godan', 'Premchand', '', '', 1],
        ['', 'No title here', '', '', ''],
        ['Atoms and you', '', 'Sciense', '', 1],
        ['Tintin', '', 'Graphic novels', '', 1],
    ]);

    try {
        $this->browse(function (Browser $browser) use ($sheet) {
            $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
            $shoot = function (string $name) use ($browser, $overflow) {
                foreach ([360, 768, 1280] as $width) {
                    $browser->resizeViewport($width, 900)->pause(500);
                    $browser->screenshot("library-books-{$name}-{$width}");
                    expect($overflow())->toBeLessThanOrEqual(0, "{$name} at {$width}");
                }
                $browser->resizeViewport(1280, 900)->pause(300);
            };

            $browser->resize(1280, 900)->visit('http://localhost:8001/_dusk/login/1/web')
                ->visit('http://localhost:8001/library/books')
                ->pause(800);

            // Work in our own library (the admin sees every library).
            if ($browser->element('@library-switcher')) {
                $browser->click('@library-switcher')->pause(300)
                    ->script("Array.from(document.querySelectorAll('[role=menuitem]')).find(b => b.innerText.includes('Dusk Books Library')).click();");
                $browser->pause(1500);
            }

            $browser->waitForText('Wings of Fire', 10);
            $shoot('list');
            $browser->resizeViewport(360, 900)->script("document.querySelector('tbody tr').scrollIntoView({block: 'start'});");
            $browser->pause(400)->screenshot('library-books-list-rows-360');
            $browser->resizeViewport(1280, 900)->script('window.scrollTo(0, 0);');

            $browser->type('search', 'premchand godan')->waitUntilMissingText('Wings of Fire', 10)->assertSee('Godan');
            $browser->screenshot('library-books-search-1280');
            $browser->clear('search')->type('search', ' ')->waitForText('Wings of Fire', 10);

            // A book's copies.
            $browser->script("Array.from(document.querySelectorAll('tbody tr')).find(r => r.innerText.includes('The Jungle Book')).click();");
            $browser->waitFor('[role="dialog"] aside', 10)->pause(900)->assertSee('DQ-0001');
            $shoot('detail');
            $browser->click('[role="dialog"] header button[aria-label]')->waitUntilMissing('[role="dialog"] aside', 10)->pause(400);

            // The add form.
            $browser->click('@add-book')->waitFor('[role="dialog"] aside', 10)->pause(900);
            $shoot('form');
            $browser->type('form.title', 'Added in Dusk')->type('copies', '2')
                ->click('@save-book')->waitForText('DQ-0012', 10)->pause(400);
            $browser->click('[role="dialog"] header button[aria-label]')->waitUntilMissing('[role="dialog"] aside', 10)->pause(400);

            // The sticker chooser.
            $browser->click('@open-stickers')->waitFor('[role="dialog"] aside', 10)->pause(900)
                ->assertSee('11 stickers, on 1 sheet.');
            $shoot('stickers');
            $browser->click('[role="dialog"] header button[aria-label]')->waitUntilMissing('[role="dialog"] aside', 10)->pause(400);

            // The import: upload, wait for the check, look at the preview.
            $browser->visit('http://localhost:8001/library/books/import')->waitForText('Upload your file', 10)->pause(500);
            $shoot('import-upload');

            $browser->attach('@import-file', $sheet)->waitForText(basename($sheet), 20)->pause(500)
                ->click('@check-sheet')
                ->waitForText('Check before saving', 40)->pause(800)
                ->assertSee('Title is empty.')
                ->assertSee('Did you mean “Science”?');
            $shoot('import-preview');
            $browser->script("document.querySelector('[data-bad-line]').scrollIntoView({block: 'center'});");
            $browser->pause(400)->screenshot('library-books-import-preview-lines-1280');

            $browser->click('@discard-import')->waitForText('Upload your file', 10);
        });
    } finally {
        @unlink($sheet);
        duskLibraryCleanup();
    }
});
