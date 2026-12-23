<?php

use Laravel\Dusk\Browser;

/*
| Settings -> Server check on a real browser (ADR-018): the page at 360 /
| 768 / 1280 with no sideways scroll, and Check again re-measures. Read-only:
| nothing is written. User 1 on the :8001 database must be super admin.
*/

it('shows the server check at every width', function () {
    $base = 'http://localhost:8001';

    $this->browse(function (Browser $browser) use ($base) {
        $browser->visit($base.'/_dusk/login/1/web');

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 900)
                ->visit($base.'/settings/server-check')
                ->waitFor('@server-request')
                ->assertSee('This request')
                ->assertSee('Laravel caches')
                ->pause(600)
                ->screenshot("server-check-{$band}");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0, "Sideways scroll at {$width}");
        }

        $browser->click('@server-recheck')->pause(1500)->assertSee('This request');
    });
});
