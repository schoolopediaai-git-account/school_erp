<?php

use Laravel\Dusk\Browser;

/*
| Responsive smoke harness - ADR-018.
|
| Every page works at 360 / 768 / 1280. This is an acceptance condition, not a
| later pass, so it is checked by machine on every primary screen:
|   - the body must not scroll sideways at any width
|   - the primary action must be present and clickable
|
| It also writes a screenshot per screen per width into tests/Browser/screenshots,
| so "does it look right" is answered by looking, not by remembering.
*/

/** @var array<string, int> */
const WIDTHS = [
    'mobile' => 360,
    'tablet' => 768,
    'desktop' => 1280,
];

/**
 * The body may never scroll horizontally. Wide content scrolls inside its own
 * container instead.
 *
 * Guarded, like the copies in the fee screens' files: three Browser files want
 * this and PHP declares them all into one namespace, so `php artisan dusk`
 * with no argument fataled on the second declaration.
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

it('holds up on the sign-in screen at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach (WIDTHS as $band => $width) {
            $browser->resize($width, 900)
                ->visit('/login')
                ->waitForText('Sign in')
                ->assertPresent('input[name="email"]')
                ->assertPresent('input[name="password"]')
                ->assertPresent('button[type="submit"]')
                ->screenshot("login-{$band}-{$width}");

            assertNoSidewaysScroll($browser, "login @ {$width}");
        }
    });
});

it('holds up on the dashboard at every width', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)
            ->visit('/login')
            ->waitForText('Sign in')
            ->type('email', 'admin@school.test')
            ->type('password', 'password')
            // Buttons are uppercased by CSS, so match the element, not the text.
            ->click('form button[type="submit"]')
            ->waitForLocation('/dashboard')
            ->waitForText('Dashboard');

        foreach (WIDTHS as $band => $width) {
            $browser->resize($width, 1100)
                ->visit('/dashboard')
                ->waitForText('Dashboard')
                // innerText reflects CSS text-transform, and labels are
                // uppercased by .t-overline - assert on untransformed copy.
                ->assertSee('are placeholders until the Fees module lands')
                ->screenshot("dashboard-{$band}-{$width}");

            assertNoSidewaysScroll($browser, "dashboard @ {$width}");
        }
    });
});

it('opens and closes the navigation drawer on a phone', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(360, 900)
            ->visit('/dashboard')
            ->waitForText('Dashboard')
            // Below lg the sidebar is a drawer, so the trigger must be there.
            ->assertPresent('button[aria-label="Open navigation"]')
            ->click('button[aria-label="Open navigation"]')
            ->pause(400)
            ->screenshot('dashboard-mobile-drawer-open')
            ->assertVisible('button[aria-label="Close navigation"]')
            ->click('button[aria-label="Close navigation"]')
            ->pause(400);

        assertNoSidewaysScroll($browser, 'dashboard drawer @ 360');
    });
});
