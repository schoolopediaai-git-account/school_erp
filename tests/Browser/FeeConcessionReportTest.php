<?php

use Laravel\Dusk\Browser;

/*
| The Concessions and waivers report at a laptop, a tablet and a phone, both
| as entries and by student. Read-only: it only opens the report.
*/

it('lays the concessions and waivers report out at every width without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([[1280, 2400, 'laptop'], [768, 2600, 'tablet'], [360, 4200, 'phone']] as [$width, $height, $shot]) {
            foreach (['entries', 'students'] as $view) {
                $browser->resize($width, $height)
                    ->visit('http://localhost:8001/reports/fees/concessions?reversed=1&view='.$view)
                    ->waitForText('Concessions and waivers', 10)->pause(1200);

                $browser->screenshot('fee-concessions-'.$view.'-'.$shot);

                $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
                expect($overflow)->toBeLessThanOrEqual(0);

                if ($shot === 'laptop') {
                    // At a laptop the whole table fits: the totals are never behind a scroll.
                    expect($browser->script("const t = document.querySelector('table[data-stack]'); return t ? t.parentElement.scrollWidth - t.parentElement.clientWidth : 0;")[0])->toBeLessThanOrEqual(0);
                }
            }
        }
    });
});
