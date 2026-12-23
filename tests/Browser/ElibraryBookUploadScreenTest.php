<?php

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentContent;
use App\Models\SmartClass\DocumentPage;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;

/*
| Upload book zip on a real browser (elibrary-flipbook-plan.md 5.2-5.4, 7,
| 10; ADR-018): a zip with a PDF inside is refused in the centred box before
| anything is sent; a good 12-page zip is opened in the browser, sent 10
| pages at a time, lands on Check contents, is saved and shows as a ready
| Book row - at 1280, 768 and 360, with no sideways scroll.
|
| It writes one E-library class and subject (and the book) to the dev smart
| class database and removes exactly those rows and files afterwards.
| DUSK_BASE: the server to drive (default :8001).
*/

/** A zip at $path with $files (name => bytes). */
function duskBookZip(string $path, array $files): void
{
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    $zip->close();
}

function duskWebp(int $n): string
{
    $image = imagecreatetruecolor(400, 560);
    imagefill($image, 0, 0, imagecolorallocate($image, 250, 246, 238));
    imagestring($image, 5, 180, 270, (string) $n, imagecolorallocate($image, 60, 40, 30));
    ob_start();
    imagewebp($image, null, 80);

    return (string) ob_get_clean();
}

it('refuses a bad zip in the centred box and uploads a good one through Check contents', function () {
    $base = env('DUSK_BASE', 'http://localhost:8001');
    $me = User::query()->findOrFail(1);

    if (! $me->can('elibrary.manage') || ! $me->can('smartclass.subjects')) {
        $this->markTestSkipped('User 1 cannot manage the E-library on this database (Smart class needs the licence module and the ticks).');
    }

    $stamp = now()->format('His');
    $shots = [];

    $class = ElibraryClass::query()->create(['name' => 'Dusk Book Class '.$stamp, 'sort_order' => 998, 'is_active' => true]);
    $subject = Subject::query()->create(['sc_class_id' => $class->id, 'name' => 'Dusk Book Maths '.$stamp, 'is_active' => true]);

    $dir = storage_path('framework/testing/dusk-book-'.$stamp);
    @mkdir($dir, 0777, true);
    $good = $dir.'/maths-book.zip';
    $bad = $dir.'/with-pdf.zip';

    $pages = [];
    for ($n = 1; $n <= 12; $n++) {
        $pages[sprintf('pages/%04d.webp', $n)] = duskWebp($n);
    }
    $json = json_encode([
        'format' => 'school-erp-book', 'version' => 1,
        'title' => 'Dusk Maths Book '.$stamp, 'author' => 'NCERT', 'language' => 'English',
        'contents_pages' => [2],
        'contents' => [
            ['title' => 'Chapter 1 — Numbers', 'printed_page' => '1', 'page' => 3, 'level' => 1],
            ['title' => '1.1 Place value', 'printed_page' => '2', 'page' => 4, 'level' => 2],
            ['title' => 'Chapter 2 — Shapes', 'printed_page' => '7', 'page' => 9, 'level' => 1],
        ],
    ]);
    duskBookZip($good, ['book.json' => $json, 'cover.webp' => duskWebp(0)] + $pages);
    duskBookZip($bad, ['book.json' => $json, 'pages/book.pdf' => "%PDF-1.4\n%%EOF\n"] + $pages);

    $url = $base.'/smart-class/elibrary/manage?'.http_build_query(['class' => $class->id, 'subject' => $subject->id]);
    $noScroll = 'return document.documentElement.scrollWidth <= document.documentElement.clientWidth';

    try {
        $this->browse(function (Browser $browser) use ($base, $url, $good, $bad, $noScroll, $stamp, &$shots) {
            $browser->visit($base.'/_dusk/login/1/web')
                ->resize(1280, 900)
                ->visit($url)
                ->waitFor('@upload-book')
                ->click('@upload-book')
                ->waitFor('@book-howto')
                ->screenshot($shots[] = 'elib-book-drawer-1280');

            // A PDF inside: refused in the centred box, nothing sent.
            $browser->attach('@book-zip', $bad)
                ->waitFor('@book-problem', 20)
                ->assertSeeIn('@book-problem', 'This zip has a PDF inside (pages/book.pdf)')
                ->screenshot($shots[] = 'elib-book-refused-1280')
                ->resize(360, 740)->pause(300)
                ->screenshot($shots[] = 'elib-book-refused-360')
                ->resize(1280, 900)
                ->click('@book-problem button')
                ->waitUntilMissing('@book-problem');

            expect(Document::query()->where('title', 'like', 'Dusk Maths Book%')->count())->toBe(0);

            // The good zip: checked, filled from book.json, uploaded, on to Check contents.
            $browser->attach('@book-zip', $good)
                ->waitFor('@book-zip-ready', 30)
                ->assertInputValue('#book_title', 'Dusk Maths Book '.$stamp)
                ->screenshot($shots[] = 'elib-book-ready-1280')
                ->click('@book-send')
                ->waitFor('@book-contents', 60)
                ->screenshot($shots[] = 'elib-book-contents-1280')
                ->resize(768, 1000)->pause(300)
                ->screenshot($shots[] = 'elib-book-contents-768');
            expect($browser->script($noScroll)[0])->toBeTrue();
            $browser->resize(360, 740)->pause(300)
                ->screenshot($shots[] = 'elib-book-contents-360');
            expect($browser->script($noScroll)[0])->toBeTrue();

            // Subject has no chapters: every line is ticked; Save makes it ready.
            $browser->resize(1280, 900)
                ->click('@save-contents')
                ->waitUntilMissing('@book-contents', 20)
                ->waitForText('Ready')
                ->screenshot($shots[] = 'elib-book-row-1280')
                ->resize(360, 740)->pause(300)
                ->screenshot($shots[] = 'elib-book-row-360');
            expect($browser->script($noScroll)[0])->toBeTrue();
        });

        $book = Document::query()->where('title', 'Dusk Maths Book '.$stamp)->firstOrFail();
        expect($book->format)->toBe(Document::FORMAT_BOOK)
            ->and($book->book_status)->toBe(Document::BOOK_READY)
            ->and($book->page_count)->toBe(12)
            ->and(DocumentPage::query()->where('document_id', $book->id)->whereNull('path')->count())->toBe(0);
    } finally {
        foreach (Document::withTrashed()->where('subject_id', $subject->id)->get() as $doc) {
            foreach (DocumentPage::query()->where('document_id', $doc->id)->pluck('path')->filter() as $path) {
                Storage::disk('local')->delete($path);
            }
            if ($doc->cover_path) {
                Storage::disk('local')->delete($doc->cover_path);
            }
            DocumentPage::query()->where('document_id', $doc->id)->delete();
            DocumentContent::query()->where('document_id', $doc->id)->delete();
            $doc->forceDelete();
        }
        Chapter::query()->where('subject_id', $subject->id)->delete();
        $subject->forceDelete();
        $class->forceDelete();
        @unlink($good);
        @unlink($bad);
        @rmdir($dir);
    }
});
