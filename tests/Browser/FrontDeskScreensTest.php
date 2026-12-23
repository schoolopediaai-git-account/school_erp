<?php

use Laravel\Dusk\Browser;

/*
| Every front desk page at the three widths of ADR-018 (M23-38): it opens with
| no server error, the body never scrolls sideways, and the "new" drawer opens
| the same way. Nothing is saved.
*/

dataset('front-desk-widths', [360, 768, 1280]);

it('opens every front desk page without a sideways scroll', function (int $width) {
    $pages = [
        'enquiries' => ['/admissions/enquiries', 'add-enquiry'],
        'enquiry-report' => ['/admissions/enquiries/report', null],
        'visitors' => ['/front-desk/visitors', 'visitor-in'],
        'complaints' => ['/front-desk/complaints', 'complaint-new'],
        'dashboard' => ['/dashboard', null],
    ];

    $this->browse(function (Browser $browser) use ($width, $pages) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ($pages as $name => [$path, $drawer]) {
            $browser->visit('http://localhost:8001'.$path)->pause(1500);

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            $browser->screenshot("front-desk-$name-$width");

            $browser->assertDontSee('Server Error')->assertDontSee('not active on this web address');
            expect($overflow)->toBeLessThanOrEqual(0, "$path scrolls sideways by {$overflow}px at $width");

            if ($drawer) {
                $browser->script("document.querySelector('[dusk=\"$drawer\"]').click()");
                $browser->pause(6000);
                $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
                $browser->screenshot("front-desk-$name-drawer-$width");
                expect($overflow)->toBeLessThanOrEqual(0, "$path drawer scrolls sideways by {$overflow}px at $width");
            }
        }
    });
})->with('front-desk-widths');
