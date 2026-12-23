<?php

use App\Models\FeeDemand;
use Laravel\Dusk\Browser;

/*
| The fees module on a real browser (M08-20, ADR-018).
|
| Four screens against the seeded demonstration school - 310 students, a year
| part paid - at 360 / 768 / 1280. The feature tests prove the arithmetic; this
| proves the screens hold up with a school's worth of data in them, which is
| when a table that only works at desktop width gives itself away.
*/

// asAdmin() and assertNoSidewaysScroll() are declared by SettingsScreensTest
// and ResponsiveSmokeTest. Guarded so this file also runs on its own.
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

if (! function_exists('assertNoSidewaysScroll')) {
    function assertNoSidewaysScroll(Browser $browser, string $where): void
    {
        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1, "{$where}: body scrolls sideways by {$overflow}px");
    }
}

it('holds up on the fee dues screen at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            asAdmin($browser->resize($width, 1100))
                ->visit('/fees/dues')
                ->waitForText('Fee dues')
                ->pause(700)
                // The aging tiles are the point of the screen. Labels are
                // uppercased by .t-overline, and innerText reflects that.
                ->assertSee(mb_strtoupper('0-30 days'))
                ->assertSee(mb_strtoupper('90+ days'))
                ->screenshot("fees-dues-{$band}");

            assertNoSidewaysScroll($browser, "fee dues at {$width}");
        }
    });
});

it('holds up on the collect screen at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            asAdmin($browser->resize($width, 1100))
                ->visit('/fees/collect')
                ->waitForText('Collect fees')
                ->pause(500)
                ->screenshot("fees-collect-empty-{$band}");

            assertNoSidewaysScroll($browser, "collect fees at {$width}");
        }

        // With a student chosen, the outstanding table is the widest thing in
        // the module - it has to scroll inside itself, not push the page. The
        // student is named in the URL rather than typed, because a typeahead
        // that has not opened yet is not something to drive a layout test with.
        $student = FeeDemand::query()->value('student_id');

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resize($width, 1100)
                ->visit('/fees/collect?student='.$student)
                ->waitForText('What is owed')
                ->pause(600)
                ->screenshot("fees-collect-student-{$band}");

            assertNoSidewaysScroll($browser, "collect fees with a student at {$width}");
        }
    });
});

it('holds up on the concession register at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            asAdmin($browser->resize($width, 1100))
                ->visit('/fees/concessions')
                ->waitForText('Concession setup')
                ->pause(600)
                ->assertSee(mb_strtoupper('Given up this session'))
                ->screenshot("fees-concessions-{$band}");

            assertNoSidewaysScroll($browser, "concessions at {$width}");
        }
    });
});

it('holds up on the activity log at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            asAdmin($browser->resize($width, 1100))
                ->visit('/settings/activity')
                ->waitForText('Activity log')
                ->pause(600)
                ->screenshot("activity-log-{$band}");

            assertNoSidewaysScroll($browser, "activity log at {$width}");
        }
    });
});
