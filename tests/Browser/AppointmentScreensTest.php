<?php

use Laravel\Dusk\Browser;

/*
| The Appointments page at the three widths of ADR-018 (appointments-plan.md
| §5): it opens with no server error, the body never scrolls sideways, the
| Add drawer opens, and the first appointment's drawer when there is one.
| Nothing is saved.
*/

dataset('appointment-widths', [360, 768, 1280]);

it('opens Appointments and its drawers without a sideways scroll', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit('http://localhost:8001/front-desk/appointments?status=all')->pause(1500)
            ->screenshot("appointments-$width")
            ->assertDontSee('Server Error');
        expect($overflow())->toBeLessThanOrEqual(0);

        $browser->script("document.querySelector('[dusk=\"appointment-new\"]').click()");
        $browser->waitFor('[role="dialog"]', 25)->pause(800)->screenshot("appointments-add-$width");
        expect($overflow())->toBeLessThanOrEqual(0);

        $browser->visit('http://localhost:8001/front-desk/appointments?status=all')->pause(1500);
        $hasRow = $browser->script("const r = document.querySelector('[dusk^=\"appointment-row-\"]'); if (r) { r.click(); } return !! r;")[0];

        if ($hasRow) {
            $browser->waitFor('[role="dialog"]', 25)->pause(800)->screenshot("appointments-drawer-$width");
            expect($overflow())->toBeLessThanOrEqual(0);
        }

        $browser->visit('http://localhost:8001/dashboard')->pause(2000);
        $browser->script("document.querySelector('[data-section=\"dashboard.appointments\"]')?.scrollIntoView({block: 'start'}); window.scrollBy(0, -90);");
        $browser->pause(400)->screenshot("appointments-dashboard-$width");
    });
})->with('appointment-widths');
