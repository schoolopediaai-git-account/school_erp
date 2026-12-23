<?php

use Laravel\Dusk\Browser;

/*
| The dashboard's "Leave notes from parents" figure, at the three widths
| (ADR-018), on the admin's dashboard. Read-only - nothing is saved.
*/

it('draws the leave notes figure at 360, 768 and 1280 without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        // Only localhost is licensed.
        $browser->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([360, 768, 1280] as $width) {
            $browser->resize($width, 2000)
                ->visit('http://localhost:8001/dashboard')
                // The label is drawn upper case (mono, tracked): wait on the tile itself.
                ->waitFor('[data-section="dashboard.leave-notes"]')
                ->pause(1200)
                ->screenshot("dashboard-leave-notes-{$width}");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0, "at {$width} the page scrolls sideways");
        }

        $browser->visit('http://localhost:8001/_dusk/logout/web');
    });
});
