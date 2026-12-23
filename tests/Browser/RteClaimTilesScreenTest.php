<?php

use Laravel\Dusk\Browser;

/*
| Fees -> RTE claims, the summary tiles as links (owner, 2026-11-13), on a
| real browser at 1280 / 768 / 360. Read-only: it presses tiles, which only
| narrow the list (filters in the URL), and types into the search - nothing
| is saved, so the dev database is untouched.
*/

it('opens the list behind a tile, shows the chip, and never scrolls the page sideways', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([1280 => 900, 768 => 1024, 360 => 780] as $width => $height) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001/fees/rte-claims')
                ->waitFor('@rte-tile-pending')
                ->screenshot("rte-tiles-{$width}");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(1, "{$width}: body scrolls sideways by {$overflow}px");

            $browser->click('@rte-tile-claim')
                ->waitFor('@rte-chip-only')
                ->pause(700) // the smooth scroll down to the list
                ->assertQueryStringHas('only', 'claim')
                ->screenshot("rte-tiles-{$width}-claim");

            // Scrolled down to the list: its top in the upper part of the
            // window (a short page cannot bring it right to the top).
            expect($browser->script("return document.getElementById('rte-list').getBoundingClientRect().top < window.innerHeight * 0.6;")[0])
                ->toBeTrue();

            $browser->click('@rte-tile-pending')
                ->waitFor('@rte-chip-state')
                ->assertQueryStringHas('state', 'pending')
                ->assertQueryStringMissing('only');

            $browser->click('@rte-chip-clear-state')
                ->waitUntilMissing('@rte-chips')
                ->type('search', 'a')
                ->pause(900)
                ->assertQueryStringHas('search', 'a')
                ->screenshot("rte-tiles-{$width}-search");

            $browser->visit('http://localhost:8001/fees/rte-claims')->waitFor('@rte-tile-rate')->click('@rte-tile-rate')
                ->waitForLocation('/settings/school')
                ->pause(700)
                ->screenshot("rte-tiles-{$width}-rate");

            expect($browser->script("return Math.round(document.getElementById('rte').getBoundingClientRect().top);")[0])
                ->toBeLessThan(300);
        }
    });
});
