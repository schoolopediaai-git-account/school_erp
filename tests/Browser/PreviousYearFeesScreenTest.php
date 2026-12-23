<?php

use Laravel\Dusk\Browser;

/*
| "Previous year fees" on Collect fees (owner 2026-10-24) at 360 / 768 / 1280
| (ADR-018), against the dev school: the button on the side panel, the drawer
| it opens, and - when a dev line is there - the line in the fees list with
| its red Remove. Nothing is saved: the drawer is only opened and cancelled.
|
| The student is DUSK_PREV_STUDENT (default 31).
*/

it('shows the previous year fees button, drawer and line at every width', function () {
    $student = (int) (getenv('DUSK_PREV_STUDENT') ?: 31);

    $this->browse(function (Browser $browser) use ($student) {
        $browser->visit('http://localhost:8001/_dusk/login/1/web');
        // The walk-throughs open by themselves the first time; marked as seen
        // so a balloon does not cover what is being looked at.
        $browser->visit('http://localhost:8001/fees/collect')
            ->script("['collect-fees', 'collect-fees-take-payment', 'collect-fees-details'].forEach(id => localStorage.setItem('guide:' + id, '1'));");

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 900)
                ->visit('http://localhost:8001/fees/collect?student='.$student)
                ->waitFor('@open-previous-dues', 15)
                ->pause(500);

            $browser->script("document.querySelector('[dusk=\"fee-actions\"]').scrollIntoView({block: 'center'});");
            $browser->pause(300)->screenshot("prev-dues-panel-{$band}");

            // The line in the list, scrolled into view, when one is there.
            $browser->script("document.querySelector('[dusk^=\"previous-dues-line-\"]')?.scrollIntoView({block: 'center'});");
            $browser->pause(300)->screenshot("prev-dues-line-{$band}");

            $browser->click('@open-previous-dues')
                ->waitFor('@previous-dues-amount', 10)
                ->pause(600)
                ->screenshot("prev-dues-drawer-{$band}");

            // "Remove" on the line asks in the app's own dialog; only looked at, then Cancel.
            $browser->visit('http://localhost:8001/fees/collect?student='.$student)
                ->waitFor('@open-previous-dues', 15);
            if ($browser->script("return !!document.querySelector('[dusk^=\"remove-previous-dues-\"]');")[0]) {
                $browser->script("document.querySelector('[dusk^=\"remove-previous-dues-\"]').click();");
                $browser->waitFor('@previous-dues-remove-reason', 10)->pause(300)->screenshot("prev-dues-remove-{$band}");
                $browser->script("[...document.querySelectorAll('[role=alertdialog] button')].find(b => b.textContent.trim() === 'Cancel').click();");
                $browser->pause(800);
            }

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0, "sideways scroll at {$width}");
        }
    });
});
