<?php

use Laravel\Dusk\Browser;

/*
| The dashboard with its money cards, at the three widths (ADR-018): the
| admin's whole dashboard and the accountant's finance-only one. Read-only -
| nothing is saved.
*/

it('draws the dashboard at 360, 768 and 1280 without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        foreach ([1 => 'admin', 5 => 'accountant'] as $id => $who) {
            // Only localhost is licensed.
            $browser->visit("http://localhost:8001/_dusk/login/{$id}/web");

            foreach ([360, 768, 1280] as $width) {
                $browser->resize($width, 2400)
                    ->visit('http://localhost:8001/dashboard')
                    ->waitForText('Dashboard')
                    ->pause(1200)
                    ->screenshot("dashboard-money-{$who}-{$width}");

                $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
                expect($overflow)->toBeLessThanOrEqual(0, "{$who} at {$width} scrolls sideways");
            }

            $browser->visit('http://localhost:8001/_dusk/logout/web');
        }
    });
});
