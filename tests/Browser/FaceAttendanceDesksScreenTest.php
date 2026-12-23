<?php

use Laravel\Dusk\Browser;

/*
| Staff -> Face attendance desks on a real browser (ADR-018), at 360 / 768 /
| 1280: the desks card, How to start and the staff still to register. Run
| against the dev server on localhost:8001 (the licensed address) as user 1;
| it only reads the page, so a run leaves nothing behind.
*/

if (! function_exists('assertNoSidewaysScroll')) {
    function assertNoSidewaysScroll(Browser $browser, string $where): void
    {
        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1, "{$where}: body scrolls sideways by {$overflow}px");
    }
}

it('holds up on Face attendance desks at every width', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('http://localhost:8001/_dusk/login/1/web');

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 1100)
                ->visit('http://localhost:8001/attendance/face-qr')
                ->waitFor('@face-desks')
                ->pause(600)
                ->assertPresent('@face-desks')
                ->assertPresent('@face-desk-to-register')
                ->screenshot("face-desks-{$band}");

            assertNoSidewaysScroll($browser, "Face attendance desks at {$width}");
        }
    });
});
