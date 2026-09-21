<?php

use App\Models\Enrollment;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| The month report on a phone: people as cards that open into a calendar, the
| group's month as a calendar that lists who was away, staff behind one tap -
| and never a page that scrolls sideways. Read-only, so it touches no data.
*/

function monthReportLogin(Browser $browser): Browser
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

function monthReportNoSidewaysScroll(Browser $browser): void
{
    $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];

    expect($overflow)->toBeLessThanOrEqual(0);
}

it('reads the month on a phone as people and calendar, students and staff apart', function () {
    $this->browse(function (Browser $browser) {
        monthReportLogin($browser)
            ->resize(390, 844)
            ->visit('/reports/attendance/students?report=month&view=people&sort=roll')
            ->waitForText('SEE THE MONTH')
            ->assertSee('WORKING DAYS');

        monthReportNoSidewaysScroll($browser);

        // A card opens into that person's month.
        $browser->script("document.querySelector('ol > li button[aria-expanded]').click();");
        $browser->waitForText('HIDE THE MONTH')
            ->resize(390, 2200)
            ->screenshot('month-report-people-phone');

        // The group's month, a day picked.
        $browser->resize(390, 844)
            ->script("document.querySelector('[aria-label=\"View\"] button:nth-child(2)').click();");
        $browser->waitForText('90% and up', 10);
        monthReportNoSidewaysScroll($browser);
        $browser->resize(390, 2400)->screenshot('month-report-calendar-phone');

        // Staff: a screen of its own.
        $browser->resize(390, 844)
            ->visit('/reports/attendance/staff?view=calendar')
            ->waitForText('Staff attendance reports', 10)
            ->waitForText('90% and up', 10);
        monthReportNoSidewaysScroll($browser);
        $browser->resize(390, 1600)->screenshot('month-report-staff-phone');
    });
});

it('reads the year month by month on a phone, and opens a section', function () {
    $this->browse(function (Browser $browser) {
        monthReportLogin($browser)
            ->resize(390, 844)
            ->visit('/reports/attendance/students?report=year')
            ->waitForText('MONTH BY MONTH', 10)
            ->assertSee('YEAR AVERAGE');

        monthReportNoSidewaysScroll($browser);
        $browser->resize(390, 2600)->pause(1500)->screenshot('year-report-sections-phone');

        // Tap a section card: its students, month by month.
        $browser->resize(390, 844)
            ->script("document.querySelector('ol > li button').click();");
        $browser->waitForText('WHOLE SECTION', 10);
        monthReportNoSidewaysScroll($browser);
        $browser->resize(390, 2600)->pause(1500)->screenshot('year-report-students-phone');

        $browser->resize(390, 844)
            ->visit('/reports/attendance/staff?report=year')
            ->waitForText('ALL STAFF', 10);
        monthReportNoSidewaysScroll($browser);
    });
});

it('keeps the sheet and the year table for a wide screen', function () {
    $this->browse(function (Browser $browser) {
        monthReportLogin($browser)
            ->resize(1440, 1000)
            ->visit('/reports/attendance/students?report=month&view=sheet')
            ->waitForText('SUNDAY OR HOLIDAY')
            ->screenshot('month-report-sheet-desktop');

        $browser->visit('/reports/attendance/students?report=year')
            ->waitForText('MONTH BY MONTH', 10)
            ->resize(1440, 1900)
            ->pause(1500)
            ->screenshot('year-report-sections-desktop');

        $browser->resize(1440, 1000)
            ->visit('/reports/attendance/students?report=year&scope='.urlencode(
                Enrollment::query()->whereNotNull('section_id')->orderBy('school_class_id')->value(DB::raw("concat(school_class_id, '-', section_id)"))
            ))
            ->waitForText('WHOLE SECTION', 10)
            ->resize(1440, 1900)
            ->pause(1500)
            ->screenshot('year-report-students-desktop');
    });
});
