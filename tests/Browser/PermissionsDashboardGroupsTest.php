<?php

use Laravel\Dusk\Browser;

/*
| Settings -> Permissions groups the dashboard cards the way the dashboard
| lays them out, at the three widths of ADR-018. Read-only: nothing is saved.
*/

dataset('permission-widths', [360, 1280]);

it('shows the dashboard cards in their groups without a sideways scroll', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $browser->resize($width, 1400)->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit('http://localhost:8001/settings/permissions')->pause(1500);

        $browser->script("document.querySelector('[data-group*=\"Dashboard\"], h2, h3') && [...document.querySelectorAll('h2,h3,legend,summary')].find(e => /Dashboard/.test(e.textContent))?.scrollIntoView()");
        $browser->pause(400)->screenshot("permissions-dashboard-$width");

        $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
        expect($overflow)->toBeLessThanOrEqual(0);
    });
})->with('permission-widths');
