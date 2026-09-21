<?php

use App\Models\SchoolClass;
use Laravel\Dusk\Browser;

/*
| The timetable set-up screens on a phone and a desktop: nothing scrolls
| sideways on a phone, the clock opens on a bell row, the setup matrix shows
| one section at a time on a phone, and a teacher opens in the side panel.
| Read-only: nothing is saved.
*/

function timetableLogin(Browser $browser): Browser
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

function timetableNoSidewaysScroll(Browser $browser): void
{
    $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];

    expect($overflow)->toBeLessThanOrEqual(0);
}

it('holds up on a phone', function () {
    $this->browse(function (Browser $browser) {
        timetableLogin($browser)->resize(390, 844);

        $browser->visit('/settings/bell-timings')->waitForText('THE DAY, TOP TO BOTTOM');
        timetableNoSidewaysScroll($browser);
        $browser->resize(390, 2400)->pause(600)->screenshot('tt-bell-phone')->resize(390, 844);

        $browser->visit('/timetable/setup')->waitForText('Periods per week', 10);
        timetableNoSidewaysScroll($browser);
        $browser->resize(390, 3600)->pause(800)->screenshot('tt-setup-phone')->resize(390, 844);

        $browser->visit('/timetable/teachers')->waitForText('TEACHERS', 10);
        timetableNoSidewaysScroll($browser);
        $browser->script("document.querySelector('[data-teacher]').click();");
        $browser->waitForText('NEVER FREE', 10)->pause(500)->screenshot('tt-teacher-drawer-phone');

        $browser->visit('/settings/rooms')->waitForText('Add a room', 10);
        timetableNoSidewaysScroll($browser);
        $browser->resize(390, 1800)->screenshot('tt-rooms-phone');
    });
});

it('lays out on a desktop', function () {
    $this->browse(function (Browser $browser) {
        timetableLogin($browser)->resize(1440, 1000);

        $browser->visit('/settings/bell-timings')->waitForText('THE DAY, TOP TO BOTTOM')
            ->resize(1440, 1500)->pause(600)->screenshot('tt-bell-desktop');

        // The clock opens on a bell time.
        $browser->resize(1440, 1000)->script("document.querySelector('button[aria-label=\"Starts time\"]').click();");
        $browser->pause(500)->screenshot('tt-bell-clock-desktop');

        $browser->visit('/timetable/setup?class='.SchoolClass::where('code', 'IX')->value('id'))->waitForText('Teachers and rooms', 10)
            ->resize(1440, 2600)->pause(900)->screenshot('tt-setup-desktop');

        $browser->resize(1440, 1000)->visit('/timetable/teachers')->waitForText('TEACHERS', 10)
            ->resize(1440, 1600)->pause(800)->screenshot('tt-teachers-desktop');
    });
});
