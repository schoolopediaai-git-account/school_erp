<?php

use Laravel\Dusk\Browser;

/*
| The date picker, driven for real. A feature test can only prove the markup
| rendered; only a browser can prove that a future date is actually refused.
*/

function signedIn(Browser $browser): Browser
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

it('opens the calendar and shows month and year dropdowns', function () {
    $this->browse(function (Browser $browser) {
        signedIn($browser->resize(1280, 1000))
            ->visit('/students/create?step=2')
            ->waitForText('Student details')
            ->click('button[aria-label="Open calendar"]')
            ->waitFor('[role="dialog"]')
            ->assertPresent('button[aria-label="Month"]')
            ->assertPresent('button[aria-label="Year"]')
            ->assertPresent('button[aria-label="Previous month"]')
            ->screenshot('date-picker-open');
    });
});

it('finds a year and a month by typing', function () {
    $this->browse(function (Browser $browser) {
        signedIn($browser->resize(1280, 1000))
            ->visit('/students/create?step=2')
            ->waitForText('Student details')
            ->click('button[aria-label="Open calendar"]')
            ->waitFor('[role="dialog"]')
            ->click('button[aria-label="Year"]')
            ->waitFor('input[aria-label="Search options"]')
            ->keys('[x-ref="pickSearch"]', '2014', '{enter}')
            ->assertSeeIn('button[aria-label="Year"]', '2014')
            ->click('button[aria-label="Month"]')
            ->keys('[x-ref="pickSearch"]', 'aug', '{enter}')
            ->assertSeeIn('button[aria-label="Month"]', 'August')
            ->screenshot('date-picker-searched');
    });
});

it('refuses a future date of birth typed into the field', function () {
    $future = now()->addYear()->format('d/m/Y');

    $this->browse(function (Browser $browser) use ($future) {
        signedIn($browser->resize(1280, 1000))
            ->visit('/students/create?step=2')
            ->waitForText('Student details')
            ->type('#form\\.dob-display', $future)
            ->click('h3')                      // blur, so commit() runs
            ->waitForText('This date cannot be in the future')
            ->screenshot('date-picker-future-blocked');

        // The hidden field the server would read stays empty.
        $value = $browser->script("return document.getElementById('form.dob').value;")[0];
        expect($value)->toBe('');
    });
});

it('accepts a past date of birth and hands the server Y-m-d', function () {
    $this->browse(function (Browser $browser) {
        signedIn($browser->resize(1280, 1000))
            ->visit('/students/create?step=2')
            ->waitForText('Student details')
            ->type('#form\\.dob-display', '14/08/2014')
            ->click('h3')
            ->pause(300);

        $value = $browser->script("return document.getElementById('form.dob').value;")[0];
        expect($value)->toBe('2014-08-14');

        $shown = $browser->script("return document.getElementById('form.dob-display').value;")[0];
        expect($shown)->toBe('14/08/2014');
    });
});

it('rejects a date that does not exist', function () {
    $this->browse(function (Browser $browser) {
        signedIn($browser->resize(1280, 1000))
            ->visit('/students/create?step=2')
            ->waitForText('Student details')
            ->type('#form\\.dob-display', '31/02/2014')
            ->click('h3')
            ->waitForText('Enter the date as dd/mm/yyyy');
    });
});

it('greys out future days in the calendar for a past-only field', function () {
    $this->browse(function (Browser $browser) {
        signedIn($browser->resize(1280, 1000))
            ->visit('/students/create?step=5')
            ->waitForText('Previous school');

        // Selenium scrolls the minimum needed, which can leave the trigger
        // under the sticky step bar. Centre it first, the way a person
        // scrolling to a field would.
        $browser->script(
            "document.querySelector('button[aria-label=\"Open calendar\"]').scrollIntoView({block: 'center'});"
        );

        // The TC date is range="past" - the previous school already issued it -
        // and the calendar opens on the current month, so tomorrow onwards is
        // disabled.
        $browser->pause(200)
            ->click('button[aria-label="Open calendar"]')
            ->waitFor('[role="dialog"]')
            ->pause(200);

        $disabled = $browser->script(
            "return document.querySelectorAll('[role=\"dialog\"] button[disabled]').length;"
        )[0];

        // Today is the 9th, so at minimum the rest of the month is blocked.
        expect($disabled)->toBeGreaterThan(0);
    });
});

it('opens on the current month, not January', function () {
    // x-model on a select whose options come from x-for reads before they
    // exist and snaps to the first option. Caught by looking at a screenshot.
    $this->browse(function (Browser $browser) {
        signedIn($browser->resize(1280, 1000))
            ->visit('/students/create?step=2')
            ->waitForText('Student details')
            ->click('button[aria-label="Open calendar"]')
            ->waitFor('[role="dialog"]')
            ->pause(200);

        $month = $browser->script("return document.querySelector('select[aria-label=\"Month\"]').value;")[0];
        $year = $browser->script("return document.querySelector('select[aria-label=\"Year\"]').value;")[0];

        expect((int) $month)->toBe(now()->month - 1);
        expect((int) $year)->toBe(now()->year);
    });
});

it('captures the open calendar full height', function () {
    $this->browse(function (Browser $browser) {
        signedIn($browser->resize(1280, 1400))
            ->visit('/students/create?step=5')
            ->waitForText('Previous school');

        $browser->script(
            "document.querySelector('button[aria-label=\"Open calendar\"]').scrollIntoView({block: 'center'});"
        );

        $browser->pause(200)
            ->click('button[aria-label="Open calendar"]')
            ->waitFor('[role="dialog"]')
            ->pause(300)
            ->screenshot('date-picker-past-only');
    });
});
