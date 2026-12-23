<?php

use Laravel\Dusk\Browser;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
| Students -> Import at the three acceptance widths, and one real upload
| driven to the end by the page's own poll (the dev server has no worker, so
| this is the web runner doing the work).
|
| The sheet's only row has a gender that is on no list, so it is set aside
| and nothing is written to the register.
*/

// The dev database's admin, signed in through Dusk's own route so the test
// does not depend on the password somebody set there.
function asImportAdmin(Browser $browser): Browser
{
    return $browser->loginAs(1);
}

it('captures the import page at each width without sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        asImportAdmin($browser->resize(1280, 1000));

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resize($width, 1600)
                ->visit('/students/import')
                ->waitForText('Import students')
                ->pause(400)
                ->screenshot("student-import-{$band}");

            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1, "import @ {$width}: body scrolls sideways by {$overflow}px");
        }
    });
});

it('imports a sheet from the page and offers the rows it left out', function () {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dusk-import-'.uniqid().'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['First name', 'Last name', 'Gender']));
    $writer->addRow(Row::fromValues(['Dusk', 'Check', 'Mle']));
    $writer->close();

    $this->browse(function (Browser $browser) use ($path) {
        asImportAdmin($browser->resize(1280, 1000))
            ->visit('/students/import')
            ->waitForText('Import students')
            ->attach('#import-file', $path)
            ->waitForText(basename($path))
            ->press('IMPORT')
            // Wait on this upload's own row: an earlier run's row may
            // already offer a download.
            ->waitUsing(90, 250, fn () => $browser->script(
                'const li = document.querySelector(\'li[data-import="'.basename($path).'"]\'); return li ? li.dataset.status : null;'
            )[0] === 'DONE')
            ->assertSee('DOWNLOAD NOT-IMPORTED ROWS')
            ->resize(1280, 1900)
            ->pause(1500)
            ->screenshot('student-import-done');

        $browser->resize(360, 2600)->pause(1500)->screenshot('student-import-done-mobile');

        $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
        expect($overflow)->toBeLessThanOrEqual(1, "import list @ 360: body scrolls sideways by {$overflow}px");
    });

    @unlink($path);
});
