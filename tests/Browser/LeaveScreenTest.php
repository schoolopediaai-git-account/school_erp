<?php

use Laravel\Dusk\Browser;

/*
| The leave screen on a phone and a desktop: the queue, the balances and the
| kinds of leave. Read-only on the applications - it approves nothing, so the
| seeded queue stays as it is for the next run.
*/

function leaveLogin(Browser $browser): Browser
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

it('shows leave at both widths without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        leaveLogin($browser)->resize(390, 844);

        $browser->visit('/staff/leave')->waitForText('WAITING ON A DECISION', 10)->pause(600);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        $browser->resize(390, 2400)->pause(400)->screenshot('leave-phone')->resize(390, 844);

        // Buttons wear .t-label, which CSS uppercases, and Dusk reads what is
        // rendered - so every wait below is in capitals.
        // The apply panel: every field has to fit the phone too.
        $browser->script("[...document.querySelectorAll('button')].find(b => b.innerText.includes('APPLY FOR LEAVE'))?.click();");
        $browser->waitForText('SEND FOR APPROVAL', 10)->pause(400);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        // Balances, one person at a time.
        $browser->visit('/staff/leave?tab=balances')->waitForText('GIVE EVERYBODY THE YEAR', 10)->pause(600);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);
        $browser->resize(390, 1800)->pause(400)->screenshot('leave-balances-phone')->resize(390, 844);

        $browser->visit('/staff/leave?tab=types')->waitForText('ADD A KIND', 10)->pause(600);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        $browser->resize(1440, 2000)->visit('/staff/leave')->waitForText('WAITING ON A DECISION', 10)
            ->pause(800)->screenshot('leave-desktop');

        $browser->visit('/staff/leave?tab=balances')->waitForText('TAKEN', 10)->pause(800)
            ->screenshot('leave-balances-desktop');

        $browser->visit('/staff/leave?tab=types')->waitForText('ADD A KIND', 10)->pause(800)
            ->screenshot('leave-types-desktop');
    });
});
