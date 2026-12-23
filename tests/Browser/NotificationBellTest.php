<?php

use Laravel\Dusk\Browser;

/*
| The bell in the top bar: the count, the panel, and reading one. Uses the
| notices the leave seeder left behind.
*/

function bellLogin(Browser $browser): Browser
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

it('opens the notification panel at both widths', function () {
    $this->browse(function (Browser $browser) {
        bellLogin($browser)->resize(1440, 1000)->visit('/dashboard')->waitForText('Dashboard')->pause(600);

        $browser->script("document.querySelector('button[aria-label*=\"otification\"]')?.click();");
        $browser->waitForText('NOTIFICATIONS', 10)->pause(400)->screenshot('notification-bell-desktop');

        // At a phone width the bar keeps only the account (2026-10-05): the
        // bell, theme and pencil are rows of the account menu instead.
        $browser->resize(390, 844)->visit('/dashboard')->waitForText('Dashboard')->pause(600);
        expect($browser->script("return getComputedStyle(document.querySelector('header button[aria-label*=\"otification\"]').closest('.lg\\\\:flex')).display;")[0])->toBe('none');
        $browser->click('header button[aria-label="Account"]')
            ->waitFor('[role="menu"] a[href$="/notifications"]', 10)
            ->assertVisible('[role="menu"] a[href$="/notifications"]')
            ->assertVisible('[role="menu"] button[role="menuitem"][aria-pressed]')
            ->pause(400);

        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        $browser->screenshot('notification-bell-phone');
    });
});
