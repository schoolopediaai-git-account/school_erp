<?php

use Laravel\Dusk\Browser;

/*
| The dashboard's "Store: waiting for you" card, at the three widths
| (ADR-018), on user 1's dashboard. Read-only - nothing is saved.
*/

it('draws the store waiting card at 360, 768 and 1280 without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        // Only localhost is licensed.
        $browser->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([360, 768, 1280] as $width) {
            $browser->resize($width, 2400)
                ->visit('http://localhost:8001/dashboard')
                ->waitFor('[data-section="dashboard.store-waiting"]')
                ->scrollIntoView('[data-section="dashboard.store-waiting"]')
                ->pause(1200)
                ->screenshot("dashboard-store-waiting-{$width}");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0, "at {$width} the page scrolls sideways");
        }

        $browser->visit('http://localhost:8001/_dusk/logout/web');
    });
});
