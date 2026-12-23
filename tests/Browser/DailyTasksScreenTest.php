<?php

use Laravel\Dusk\Browser;

/*
| Settings -> Licence, the Daily tasks table (web-scheduler-plan.md §5) in a
| real browser at the three widths (ADR-018): it renders and the page never
| scrolls sideways. Read only - nothing is saved. Signs in as user 1 (the
| super admin) on localhost, the only licensed host.
*/

it('draws the Daily tasks table at 360, 768 and 1280 without sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $host = 'http://localhost:8001';
        $browser->visit($host.'/_dusk/login/1');

        foreach ([360, 768, 1280] as $width) {
            $browser->resizeViewport($width, 900)
                ->visit($host.'/settings/licence')
                ->waitForText('fees:assign', 10)
                ->scrollIntoView('[wire\\:key="daily-task-fees:assign"]')
                ->pause(400)
                ->screenshot("daily-tasks-{$width}");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0, "Licence at {$width} scrolls sideways by {$overflow}px");
        }
    });
});
