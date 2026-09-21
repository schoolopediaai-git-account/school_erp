<?php

use Laravel\Dusk\Browser;

/*
| Rewording the application from the page it is on (M22-08).
|
| The feature tests prove the saving. This proves the part only a browser can:
| that turning the pencil on marks the words on screen, that clicking one opens
| the editor on the right string, and that the mode goes away again.
|
| Nothing here saves anything - this drives the development database, and a
| test that reworded a heading would leave the school's own application saying
| it afterwards.
*/

// asAdmin() is declared by SettingsScreensTest; guarded so this file runs alone.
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

it('marks the words on the screen and opens the editor on one', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1280, 1000))->visit('/dashboard')->waitForText('Dashboard');

        // Off to begin with: nothing is marked, and the page reads as it always does.
        $browser->assertMissing('[data-ui-text]');

        $browser->click('@text-edit-toggle')
            ->waitForText('Editing the wording')
            ->pause(400)
            ->screenshot('content-edit-on-desktop');

        $marked = $browser->script('return document.querySelectorAll("[data-ui-text]").length;')[0];

        expect($marked)->toBeGreaterThan(5, 'nothing on the dashboard was recognised as editable');

        // Clicking a marked thing opens the editor on that string, and does
        // not do whatever that thing normally does.
        $browser->script('document.querySelector("[data-ui-text]").click();');

        $browser->waitFor('[data-text-edit-panel]')
            ->pause(200)
            ->screenshot('content-edit-panel-desktop');

        $source = $browser->script('return document.querySelector("[data-text-edit-panel] [data-role=source]").textContent;')[0];

        expect(trim($source))->not->toBeEmpty();

        // Escape puts it away, and the pencil puts the mode away.
        $browser->script('document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape" }));');

        $browser->pause(200)
            ->assertScript('return document.querySelector("[data-text-edit-panel]").hidden;', true)
            ->click('@text-edit-toggle')
            ->waitUntilMissingText('Editing the wording')
            ->assertMissing('[data-ui-text]');
    });
});

it('keeps the pencil to the super admin', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1280, 1000))->visit('/dashboard')->waitForText('Dashboard');

        // The account this suite signs in as is the super admin, so the pencil
        // is there; the feature tests cover who else sees it.
        $browser->assertPresent('@text-edit-toggle');
    });
});
