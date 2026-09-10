<?php

use Laravel\Dusk\Browser;

/*
| The account menu: sign out lives under the person it signs out.
*/

it('keeps sign out behind the avatar until it is asked for', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1000))
            ->visit('/dashboard')
            ->waitForText('Dashboard')
            ->pause(400)
            // Closed, the action is not merely hidden by opacity - it is not
            // reachable, so a stray Enter cannot fire it.
            ->assertDontSee(mb_strtoupper('Sign out'))
            ->click('button[aria-label="Account"]')
            ->waitForText(mb_strtoupper('Signed in as'))
            ->assertSee('School Admin')
            ->screenshot('account-menu-open');

        // Escape and a click outside both put it away.
        // Dusk prefixes selectors with `body`, so the key goes to the trigger -
        // the handler listens on the window, so anything that bubbles will do.
        $browser->keys('button[aria-label="Account"]', ['{escape}'])
            ->pause(300)
            ->assertDontSee(mb_strtoupper('Sign out'))
            ->click('button[aria-label="Account"]')
            ->waitForText(mb_strtoupper('Signed in as'))
            ->click('main')
            ->pause(300)
            ->assertDontSee(mb_strtoupper('Sign out'));
    });
});

it('signs out from the menu', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1000))
            ->visit('/dashboard')
            ->waitForText('Dashboard')
            ->pause(400)
            ->click('button[aria-label="Account"]')
            ->waitForText(mb_strtoupper('Sign out'))
            ->pressLabel('Sign out')
            ->waitForText('Sign in')
            ->assertPathIs('/login');
    });
});
