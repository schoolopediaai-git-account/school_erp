<?php

use Laravel\Dusk\Browser;

/*
| The TC fee adjustments report at a laptop, a tablet and a phone. Read-only:
| it only opens the report.
*/

it('lays the TC fee adjustments report out at every width without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([[1280, 1600, 'laptop'], [768, 1800, 'tablet'], [360, 2600, 'phone']] as [$width, $height, $shot]) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001/reports/fees/tc-adjustments?undone=1')
                ->waitForText('TC fee adjustments', 10)->pause(1200);

            $browser->screenshot('tc-fee-adjustments-'.$shot);

            $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0);
        }
    });
});
