<?php

use Laravel\Dusk\Browser;

/*
| Leave notes at the three widths of ADR-018: the list opens with no server
| error, the body never scrolls sideways, and a note's drawer and the approve
| question open the same way. Nothing is saved: the dialog is cancelled.
*/

dataset('child-leave-widths', [360, 768, 1280]);

it('opens Leave notes, a note and the approve question without a sideways scroll', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');
        $browser->visit('http://localhost:8001/attendance/leave-notes')->pause(1500);

        $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

        $browser->screenshot("child-leave-list-$width");
        $browser->assertDontSee('Server Error');
        expect($overflow())->toBeLessThanOrEqual(0, "list scrolls sideways at $width");

        $browser->script("document.querySelector('[dusk^=\"leave-note-\"]').click()");
        $browser->pause(2500)->screenshot("child-leave-drawer-$width");
        expect($overflow())->toBeLessThanOrEqual(0, "drawer scrolls sideways at $width");

        $browser->script("document.querySelector('[dusk=\"leave-approve\"]').click()");
        $browser->pause(2000)->screenshot("child-leave-confirm-$width");
        $browser->assertSee('Approve this leave?');
    });
})->with('child-leave-widths');
