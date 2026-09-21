<?php

use Laravel\Dusk\Browser;

/*
| The routine screens in a real browser: the week grid on a desktop, one day
| at a time on a phone, the teacher view, and the generator's readiness and
| draft. Read-only - it never starts a run or publishes anything.
*/

function routineLogin(Browser $browser): Browser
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

function routineNoSidewaysScroll(Browser $browser): void
{
    $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];

    expect($overflow)->toBeLessThanOrEqual(0);
}

it('reads the routine on a phone', function () {
    $this->browse(function (Browser $browser) {
        routineLogin($browser)->resize(390, 844);

        $browser->visit('/timetable')->waitForText('Timetable', 10)->pause(500);
        routineNoSidewaysScroll($browser);
        $browser->resize(390, 1800)->pause(400)->screenshot('routine-class-phone')->resize(390, 844);

        // The same week, read by teacher.
        $browser->script("document.querySelector('[aria-label=\"Read by\"] button:nth-child(2)').click();");
        $browser->pause(1200);
        routineNoSidewaysScroll($browser);
        $browser->resize(390, 1800)->pause(400)->screenshot('routine-teacher-phone')->resize(390, 844);

        $browser->visit('/timetable/generate')->waitForText('Generate the timetable', 10)->pause(400);
        routineNoSidewaysScroll($browser);
        $browser->resize(390, 2000)->pause(400)->screenshot('routine-generate-phone');
    });
});

it('reads the routine on a desktop', function () {
    $this->browse(function (Browser $browser) {
        routineLogin($browser)->resize(1440, 1200);

        $browser->visit('/timetable')->waitForText('PERIOD', 10)->pause(800)
            ->screenshot('routine-class-desktop');

        $browser->script("document.querySelector('[aria-label=\"Read by\"] button:nth-child(2)').click();");
        $browser->pause(1500)->screenshot('routine-teacher-desktop');

        $browser->visit('/timetable/generate')->waitForText('RUNNING NOW', 10)->pause(600)
            ->resize(1440, 1500)->screenshot('routine-generate-desktop');
    });
});
