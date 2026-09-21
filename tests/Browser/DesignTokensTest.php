<?php

use Laravel\Dusk\Browser;

/*
| A full-height capture of the dashboard, which uses every surface, tint and
| accent, so colour changes can be reviewed by looking at them rather than by
| reading a hex value.
*/

it('captures the design token swatches', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 2600)
            ->visit('/login')
            ->waitForText('Sign in')
            ->type('email', 'admin@school.test')
            ->type('password', 'password')
            ->click('form button[type="submit"]')
            ->waitForLocation('/dashboard')
            ->waitForText('Dashboard')
            ->scrollIntoView('table')
            ->pause(300)
            ->screenshot('design-tokens-1280');

        // The dark surface is a client override of the reference (ADR-016 ->
        // Deliberate overrides): dark coffee brown, not the reference's
        // near-black. Assert the token so nobody reverts it silently.
        $dark = $browser->script(
            "return getComputedStyle(document.documentElement).getPropertyValue('--color-surface-dark').trim();"
        )[0];

        expect(strtolower($dark))->toBe('#362419');
    });
});
