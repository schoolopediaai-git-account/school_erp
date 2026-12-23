<?php

use Laravel\Dusk\Browser;

/*
| "Collect fees in order" (owner 2026-10-24) at 360 / 768 / 1280 (ADR-018),
| against the dev school: the line on the Collect panel, and ticking the
| last unpaid line ticks the ones before it. Then the setting on Fee setup ->
| Settings. Nothing is saved: lines are ticked and unticked, the drawer is
| only opened, and no payment is taken.
|
| The student is DUSK_PREV_STUDENT (default 31).
*/

it('shows the order line and ticks earlier lines at every width', function () {
    $student = (int) (getenv('DUSK_PREV_STUDENT') ?: 31);

    $this->browse(function (Browser $browser) use ($student) {
        $browser->visit('http://localhost:8001/_dusk/login/1/web');
        $browser->visit('http://localhost:8001/fees/collect')
            ->script("['collect-fees', 'collect-fees-take-payment', 'collect-fees-details', 'fee-setup-chart', 'fee-settings'].forEach(id => localStorage.setItem('guide:' + id, '1'));");

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 900)
                ->visit('http://localhost:8001/fees/collect?student='.$student)
                ->waitFor('@in-order-note', 15)
                ->pause(500);

            $browser->script("document.querySelector('[dusk=\"in-order-note\"]').scrollIntoView({block: 'start'});");
            $browser->pause(300)->screenshot("in-order-panel-{$band}");

            // Tick the last unpaid line: the ones before it tick themselves.
            $browser->script("const boxes = [...document.querySelectorAll('input[dusk^=\"pick-\"]')]; boxes[boxes.length - 1].click();");
            $browser->pause(2500);
            $ticked = $browser->script("return [...document.querySelectorAll('input[dusk^=\"pick-\"]')].map(b => b.checked);")[0];
            $browser->script("document.querySelector('[dusk=\"in-order-note\"]').scrollIntoView({block: 'start'});");
            $browser->pause(300)->screenshot("in-order-ticked-{$band}");

            expect(count(array_filter($ticked)))->toBeGreaterThan(1, "ticking the last line ticked only itself at $width");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0, "collect fees scrolls sideways by {$overflow}px at $width");

            // Untick the first: every line after it goes.
            $browser->script("document.querySelector('input[dusk^=\"pick-\"]').click();");
            $browser->pause(2500);
            $after = $browser->script("return [...document.querySelectorAll('input[dusk^=\"pick-\"]')].map(b => b.checked);")[0];
            expect(count(array_filter($after)))->toBeLessThan(count(array_filter($ticked)));
        }

        foreach (['mobile' => 360, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 900)
                ->visit('http://localhost:8001/fees/setup')
                ->waitFor('@open-settings', 15)
                ->click('@open-settings')
                ->waitFor('@collect-in-order', 10)
                ->pause(600);
            $browser->script("document.querySelector('[dusk=\"collect-in-order\"]').scrollIntoView({block: 'center'});");
            $browser->pause(300)->screenshot("in-order-setting-{$band}");
        }
    });
});
