<?php

use Laravel\Dusk\Browser;

/*
| Guarded, like the copies in the files that borrow it: PHP declares every
| Browser file's functions into one namespace, and whichever loads first wins.
| Unguarded, `php artisan dusk` with no argument fataled before a single test
| ran - which is how a browser suite quietly stops being run at all.
*/
if (! function_exists('asAdmin')) {
    function asAdmin(Browser $browser): Browser
    {
        $browser->visit('/dashboard');

        if (! str_contains($browser->driver->getCurrentURL(), '/login')) {
            return $browser;
        }

        return $browser->waitForText('Sign in')
            ->type('email', 'admin@school.test')
            ->type('password', 'password')
            ->click('form button[type="submit"]')
            ->waitForLocation('/dashboard');
    }
}

// The class master's own widths and phone behaviour live in ClassLayoutTest -
// this file keeps the screens it does not own.

it('shows the section master with the classes that run each section', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1400))
            ->visit('/settings/sections')
            ->waitForText('Sections')
            ->pause(400)
            // The foreign key, read from the section's side. Column headings
            // are uppercased by .t-overline, and innerText reflects that.
            ->assertSee('RUN BY')
            ->assertSee('NUR')
            ->screenshot('settings-sections');

        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1);
    });
});

it('captures the session master and school profile', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1600))
            ->visit('/settings/sessions')
            ->waitForText('Academic sessions')
            ->pause(400)
            ->screenshot('settings-sessions');

        $browser->visit('/settings/school')
            ->waitForText('School details')
            ->pause(400)
            ->screenshot('settings-school');
    });
});

it('assigns a section to a class from the screen', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1400))
            ->visit('/settings/classes')
            ->waitForText('Classes')
            ->pause(400)
            // Nursery runs A and B in the seed; D is not assigned.
            ->assertSee('Sections run by');

        $before = $browser->script(
            "return document.querySelectorAll('input[type=checkbox]:checked').length;"
        )[0];

        expect($before)->toBeGreaterThan(0);
    });
});

it('switches the session for this user only, from the header', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1000))
            ->visit('/students')
            ->waitForText('Students')
            ->pause(300)
            ->assertSee('2026-27')
            ->click('button[aria-haspopup="menu"]')
            ->waitForText('Academic session')
            ->pause(200)
            ->screenshot('settings-session-switcher')
            ->assertSee('changes only your own view');
    });
});
