<?php

use Laravel\Dusk\Browser;

/*
| The Fee collection report at a laptop, a tablet and a phone, receipts and
| relief together (the default). Read-only: it only opens the report.
*/

it('lays the fee collection report out at every width without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([[1280, 2600, 'laptop'], [768, 2800, 'tablet'], [360, 4200, 'phone']] as [$width, $height, $shot]) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001/reports/fees/collection?class=4&section=1')
                ->waitForText('Fee collection', 10)->pause(1500);

            $browser->screenshot('fee-collection-'.$shot);

            $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0);

            if ($shot === 'laptop') {
                // At a laptop the whole table fits: the totals are never behind a scroll.
                expect($browser->script("const t = document.querySelector('table[data-stack]'); if (!t) return 0; const w = t.parentElement; return w.scrollWidth - w.clientWidth;")[0])->toBeLessThanOrEqual(0);
            }
        }

        // The whole school over the session so far: receipts and relief mixed.
        foreach ([[1280, 3200, 'laptop'], [360, 6000, 'phone']] as [$width, $height, $shot]) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001/reports/fees/collection?from=2026-04-01&to=2026-10-31')
                ->waitForText('Fee collection', 10)->pause(1500);

            $browser->screenshot('fee-collection-mixed-'.$shot);

            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
        }
    });
});
