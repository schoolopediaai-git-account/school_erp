<?php

use Laravel\Dusk\Browser;

/*
| The notice board and the dashboard panels it feeds, at both widths.
| Read-only - it publishes nothing, so the seeded board stays as it is.
|
| .t-label and .t-overline are uppercased by CSS and Dusk reads what is
| rendered, so the waits below are in capitals.
*/

function noticeLogin(Browser $browser): Browser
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

it('shows the notice board at both widths without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        noticeLogin($browser)->resize(390, 844);

        $browser->visit('/communication/notices')->waitForText('ON THE BOARD', 10)->pause(600);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        $browser->resize(390, 2600)->pause(400)->screenshot('notices-phone')->resize(390, 844);

        // The form: an event's date, time and place have to fit a phone too.
        $browser->script("[...document.querySelectorAll('button')].find(b => b.innerText.includes('WRITE A NOTICE'))?.click();");
        $browser->waitForText('SAVE AS A DRAFT', 10)->pause(400);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        $browser->resize(1440, 2400)->visit('/communication/notices')
            ->waitForText('ON THE BOARD', 10)->pause(800)->screenshot('notices-desktop');
    });
});

it('puts the board and the diary on the dashboard', function () {
    $this->browse(function (Browser $browser) {
        noticeLogin($browser)->resize(1440, 2400)->visit('/dashboard')
            ->waitForText('Dashboard')->pause(800);

        // Both panels are real now, so both carry seeded titles.
        $browser->assertSee('Notice board')->assertSee('Coming up');

        $browser->screenshot('dashboard-notices');

        $browser->resize(390, 844)->visit('/dashboard')->waitForText('Dashboard')->pause(600);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);
    });
});
