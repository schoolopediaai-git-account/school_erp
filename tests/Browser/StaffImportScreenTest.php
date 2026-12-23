<?php

use Laravel\Dusk\Browser;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
| Staff -> Import at the three acceptance widths, the Staff list's new
| Export / Import buttons, and one real upload driven to the end by the page's
| own poll (the dev server has no worker, so this is the web runner doing the
| work).
|
| The sheet's only row has a designation that is on no list, so it is set
| aside and nothing is written to the directory.
*/

it('captures the staff import page and the staff list at each width without sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->loginAs(1);

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            foreach (['/staff/import' => ['Import staff', "staff-import-{$band}"], '/staff' => ['Staff', "staff-list-export-{$band}"]] as $path => [$text, $shot]) {
                $browser->resize($width, 1600)
                    ->visit($path)
                    ->waitForText($text)
                    ->pause(400)
                    ->screenshot($shot);

                $overflow = $browser->script(
                    'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
                )[0];

                expect($overflow)->toBeLessThanOrEqual(1, "{$path} @ {$width}: body scrolls sideways by {$overflow}px");
            }
        }

        $browser->resize(1280, 1000)->visit('/staff')->waitForText('Staff')
            ->assertSeeLabel('Export to Excel')
            ->assertSeeLabel('Import');
    });
});

it('imports a staff sheet from the page and offers the rows it left out', function () {
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dusk-staff-import-'.uniqid().'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['First name', 'Last name', 'Designation']));
    $writer->addRow(Row::fromValues(['Dusk', 'Check', 'Teachr']));
    $writer->close();

    $this->browse(function (Browser $browser) use ($path) {
        $browser->resize(1280, 1000)->loginAs(1)
            ->visit('/staff/import')
            ->waitForText('Import staff')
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
            ->screenshot('staff-import-done');

        $browser->resize(360, 2600)->pause(1500)->screenshot('staff-import-done-mobile');

        $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
        expect($overflow)->toBeLessThanOrEqual(1, "import list @ 360: body scrolls sideways by {$overflow}px");
    });

    @unlink($path);
});
