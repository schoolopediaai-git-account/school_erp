<?php

use Laravel\Dusk\Browser;

/*
| Library setup at 360, 768 and 1280 (L-06, ADR-018): the empty page, the
| drawer, a saved library's card, and removing it again through the app's
| own confirm - so the dev database is left with no library (a soft-deleted
| row stays, as every Remove does).
*/

it('holds up at phone, tablet and laptop widths', function () {
    $this->browse(function (Browser $browser) {
        $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];

        $browser->resize(1280, 900)->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit('http://localhost:8001/library/setup')
            ->waitForText('Library setup', 10)
            ->pause(500);

        foreach ([360, 768, 1280] as $width) {
            $browser->resizeViewport($width, 900)->pause(400);
            $browser->screenshot("library-setup-empty-{$width}");
            expect($overflow())->toBeLessThanOrEqual(0);
        }

        // The drawer, with every free class ticked for the first library.
        $browser->resizeViewport(1280, 900)
            ->click('@add-first-library')
            ->waitFor('[role="dialog"] aside', 10)->pause(900);

        foreach ([360, 768, 1280] as $width) {
            $browser->resizeViewport($width, 900)->pause(400);
            $browser->screenshot("library-setup-drawer-{$width}");
            expect($overflow())->toBeLessThanOrEqual(0);
        }

        $browser->resizeViewport(1280, 900)
            ->click('@save-library')
            ->waitUntilMissing('[role="dialog"] aside', 10)
            ->pause(800);

        foreach ([360, 768, 1280] as $width) {
            $browser->resizeViewport($width, 900)->pause(400);
            $browser->screenshot("library-setup-card-{$width}");
            expect($overflow())->toBeLessThanOrEqual(0);
        }

        // Remove it again through the confirm dialog.
        $browser->resizeViewport(1280, 900)
            ->press(mb_strtoupper('Remove'))
            ->waitFor('[role="alertdialog"]', 5)->pause(300)
            ->screenshot('library-setup-confirm-1280')
            ->press(mb_strtoupper('Remove library'))
            ->waitForText('No library yet', 10);

        // A placeholder page, with the library menu.
        $browser->visit('http://localhost:8001/library/counter')->waitForText('Coming soon', 10)->pause(400);

        foreach ([360, 1280] as $width) {
            $browser->resizeViewport($width, 900)->pause(400);
            $browser->screenshot("library-counter-{$width}");
            expect($overflow())->toBeLessThanOrEqual(0);
        }
    });
});
