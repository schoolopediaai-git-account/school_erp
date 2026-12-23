<?php

use Laravel\Dusk\Browser;

/*
| The "Download rows not imported (Excel)" button (owner, 2026-11-13), next
| to the result of a check, at phone, tablet and desktop width.
|
| Read-only: only Check runs - a dry run that writes nothing - with rows
| that cannot be anybody's, so every row is left out.
*/

const NOT_IMPORTED_BASE = 'http://localhost:8001';

/** A CSV on disk, its path. */
function notImportedCsv(string $body): string
{
    $path = tempnam(sys_get_temp_dir(), 'nib').'.csv';
    file_put_contents($path, $body);

    return $path;
}

/** The button is on the page, readable, and the page does not scroll sideways. */
function seeNotImportedButton(Browser $browser, string $name): void
{
    // The page's walk-through opens by itself the first time: closed, so the
    // screenshots show the page.
    $browser->pause(2000)->script("document.querySelector('[dusk=\"guide-close\"]')?.click();");
    $browser->pause(300);

    foreach ([[1280, 900, 'desktop'], [768, 1024, 'tablet'], [360, 780, 'phone']] as [$w, $h, $size]) {
        $browser->resize($w, $h)->pause(400);
        $browser->script("document.querySelector('[data-not-imported]').scrollIntoView({ block: 'center' });");
        $browser->pause(300)->screenshot("not-imported-{$name}-{$size}");

        $box = $browser->script(<<<'JS'
            const b = document.querySelector('[data-not-imported]').getBoundingClientRect();
            return { left: b.left, right: b.right, width: b.width, page: document.documentElement.scrollWidth, view: window.innerWidth };
        JS)[0];

        expect($box['left'])->toBeGreaterThanOrEqual(0)
            ->and($box['right'])->toBeLessThanOrEqual($box['view'] + 1)
            ->and($box['page'])->toBeLessThanOrEqual($box['view']);
    }
}

it('shows the button beside the rows left out on Student attendance -> Import', function () {
    $csv = notImportedCsv("Admission No,Student Name,Class,Section,Date,Status,Remark\nZZ-DUSK-1,Nobody One,,,07-09-2026,P,\nZZ-DUSK-2,Nobody Two,,,07-09-2026,P,\n");

    try {
        $this->browse(function (Browser $browser) use ($csv) {
            $browser->resize(1280, 900)->visit(NOT_IMPORTED_BASE.'/_dusk/login/1/web')
                ->visit(NOT_IMPORTED_BASE.'/attendance/import')
                ->waitFor('#import-file', 10)
                ->attach('#import-file', $csv)
                ->waitUntilMissing('#import-file', 20)
                ->pause(1000);
            $browser->script("document.querySelector('[dusk=\"check-sheet\"]').click();");
            $browser
                ->waitFor('[data-not-imported]', 30)
                ->assertSeeIn('[data-not-imported]', 'DOWNLOAD 2 ROWS NOT IMPORTED (EXCEL)');

            seeNotImportedButton($browser, 'student-attendance');
        });
    } finally {
        @unlink($csv);
    }
});

it('shows the button beside the things to fix on Fees from Excel', function () {
    $csv = notImportedCsv("Class,No such fee\nNo such class,100\n");

    try {
        $this->browse(function (Browser $browser) use ($csv) {
            $browser->resize(1280, 900)->visit(NOT_IMPORTED_BASE.'/_dusk/login/1/web')
                ->visit(NOT_IMPORTED_BASE.'/fees/setup/import')
                ->waitFor('#import-file', 10)
                ->attach('#import-file', $csv)
                ->waitUntilMissing('#import-file', 20)
                ->pause(1000);
            $browser->script("document.querySelector('[dusk=\"check-sheet\"]').click();");
            $browser
                ->waitFor('[data-not-imported]', 30)
                ->assertSeeIn('[data-not-imported]', 'DOWNLOAD 1 ROW NOT IMPORTED (EXCEL)');

            seeNotImportedButton($browser, 'fee-sheet');
        });
    } finally {
        @unlink($csv);
    }
});

it('shows the button under the lines with mistakes in the Subjects import drawer', function () {
    $csv = notImportedCsv("Code,Name,Classes\n,No code,\nZZDUSK,Dusk subject,No such class\n");

    try {
        $this->browse(function (Browser $browser) use ($csv) {
            $browser->resize(1280, 900)->visit(NOT_IMPORTED_BASE.'/_dusk/login/1/web')
                ->visit(NOT_IMPORTED_BASE.'/settings/subjects')
                ->waitFor('[dusk="import-subjects"]', 10)
                ->pause(2000);
            $browser->script("document.querySelector('[dusk=\"guide-close\"]')?.click();");
            $browser->script("document.querySelector('[dusk=\"import-subjects\"]').click();");
            $browser->waitFor('#subject-import-file', 10)
                ->attach('#subject-import-file', $csv)
                ->waitFor('[data-not-imported]', 30)
                ->assertSeeIn('[data-not-imported]', 'DOWNLOAD 2 ROWS NOT IMPORTED (EXCEL)');

            seeNotImportedButton($browser, 'subjects');
        });
    } finally {
        @unlink($csv);
    }
});
