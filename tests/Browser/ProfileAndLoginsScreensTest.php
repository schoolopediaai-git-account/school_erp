<?php

use Laravel\Dusk\Browser;

/*
| My profile and Staff logins at the three widths of ADR-018: each opens with
| no server error and the body never scrolls sideways. Read-only.
*/

dataset('profile-logins-widths', [360, 768, 1280]);

it('opens My profile and Staff logins without a sideways scroll', function (int $width) {
    $pages = ['profile' => '/profile', 'staff-logins' => '/staff/logins', 'appearance' => '/settings/appearance'];

    $this->browse(function (Browser $browser) use ($width, $pages) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ($pages as $name => $path) {
            $browser->visit('http://localhost:8001'.$path)->pause(1500);

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            $browser->screenshot("profile-logins-$name-$width");

            $browser->assertDontSee('Server Error')->assertDontSee('not active on this web address');
            expect($overflow)->toBeLessThanOrEqual(0, "$path scrolls sideways by {$overflow}px at $width");
        }
    });
})->with('profile-logins-widths');
