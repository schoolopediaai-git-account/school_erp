<?php

use Laravel\Dusk\Browser;

/*
| Late books and the library on the dashboard (L-14, L-16), at the three
| widths (ADR-018): the librarian's late list and full dashboard section,
| and the admin's compact box per library. Read-only - nothing is saved;
| the reminder dialog is opened and cancelled.
*/

it('draws the late books list at 360, 768 and 1280 without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        // A librarian of the dev data's Primary Library. Only localhost is licensed.
        $browser->visit('http://localhost:8001/_dusk/login/4/web');

        foreach ([360, 768, 1280] as $width) {
            $browser->resize($width, 2000)
                ->visit('http://localhost:8001/library/overdue')
                ->waitForText('Late books')
                ->pause(800)
                ->screenshot("library-overdue-{$width}");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0, "late books at {$width} scrolls sideways");
        }

        // The reminder asks first, in the app's own dialog, and Cancel sends nothing.
        $browser->resize(1280, 2000)
            ->visit('http://localhost:8001/library/overdue?band=alert')
            ->waitForText('Late books');
        $browser->script("document.querySelector('[data-cell=actions] button').click()");
        $browser->waitForText('Remind the parent about 1 book?')
            ->screenshot('library-overdue-confirm-1280');
        $browser->script("document.querySelector('[role=alertdialog] button').click()");
        $browser->waitUntilMissingText('Remind the parent about 1 book?');

        $browser->visit('http://localhost:8001/_dusk/logout/web');
    });
});

it('draws the library on the dashboard for the librarian and the admin', function () {
    $this->browse(function (Browser $browser) {
        foreach ([4 => 'librarian', 1 => 'admin'] as $id => $who) {
            $browser->visit("http://localhost:8001/_dusk/login/{$id}/web");

            foreach ([360, 768, 1280] as $width) {
                $browser->resize($width, 3200)
                    ->visit('http://localhost:8001/dashboard')
                    ->waitFor('[data-section="dashboard.library"]')
                    ->pause(1500)
                    ->script('document.querySelector(\'[data-section="dashboard.library"]\').scrollIntoView()');
                $browser->pause(300)->screenshot("library-dashboard-{$who}-{$width}");

                $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
                expect($overflow)->toBeLessThanOrEqual(0, "{$who} dashboard at {$width} scrolls sideways");
            }

            $browser->visit('http://localhost:8001/_dusk/logout/web');
        }
    });
});
