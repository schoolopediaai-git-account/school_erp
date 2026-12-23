<?php

use Laravel\Dusk\Browser;

/*
| Salary setup opens on Staff salaries: a plain list with a monthly box per
| person. Looked at, not changed - nothing here saves (Dusk runs on the dev
| database, and only localhost carries the licence).
*/

it('shows the Staff salaries tab at phone, tablet and desktop width', function () {
    $base = rtrim((string) env('SALARY_SETUP_URL', 'http://localhost:8001'), '/');

    $this->browse(function (Browser $browser) use ($base) {
        $browser->visit("{$base}/_dusk/login/1/web");
        $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

        foreach ([360 => 1600, 768 => 1400, 1280 => 1200] as $width => $height) {
            $browser->resize($width, $height)
                ->visit("{$base}/payroll/setup")
                ->waitFor('[dusk="salary-note"]')
                ->pause(800)
                ->screenshot("salary-setup-staff-{$width}");

            expect($overflow())->toBeLessThanOrEqual(0, "Staff salaries at {$width} scrolls sideways");
        }

        $browser->resize(1280, 1200)
            ->click('[dusk="tab-advanced"]')
            ->waitFor('[data-guide="components"]')
            ->pause(500)
            ->screenshot('salary-setup-advanced-1280');
    });
});
