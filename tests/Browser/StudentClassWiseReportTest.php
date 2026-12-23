<?php

use Laravel\Dusk\Browser;

/*
| Reports -> Students · class-wise at a laptop, a tablet and a phone: no
| sideways scroll at any level, and a number in the table goes down a level.
| On the dev database: read-only.
*/

it('lays the class-wise report out at every width and drills down from the table', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([[1280, 1400, 'laptop'], [768, 2000, 'tablet'], [360, 3000, 'phone']] as [$width, $height, $shot]) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001/reports/students/class-wise')
                ->waitFor('h1', 10)->pause(1500);

            expect(strtolower($browser->text('h1')))->toContain('class-wise');
            $browser->screenshot('students-classwise-'.$shot);
            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);

            // A class name opens the class: a donut and a bar per section.
            $browser->click('table[data-breakdown-table] tbody th button')
                ->waitForText('Section by section', 10)->pause(1500)
                ->screenshot('students-classwise-class-'.$shot);
            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);

            // A number opens the students behind it.
            $browser->click('table[data-breakdown-table] tbody td button')
                ->waitFor('table[data-breakdown-students]', 10)->pause(800)
                ->screenshot('students-classwise-list-'.$shot);
            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
        }
    });
});

it('lays the filter card out as one even grid for every report, at every width', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach (['details', 'attendance', 'result', 'subject', 'fees', 'library'] as $report) {
            foreach ([[1280, 1400, 'laptop'], [768, 2000, 'tablet'], [360, 3000, 'phone']] as [$width, $height, $shot]) {
                $browser->resize($width, $height)
                    ->visit('http://localhost:8001/reports/students/class-wise?report='.$report)
                    ->waitFor('[data-guide="breakdown-filters"]', 10)->pause(1200)
                    ->screenshot('students-classwise-'.$report.'-'.$shot);

                expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);

                // Every field in the grid is the same width.
                $widths = $browser->script('return [...document.querySelectorAll(\'[data-filter-field]\')].map(e => Math.round(e.getBoundingClientRect().width));')[0];
                expect(count(array_unique($widths)))->toBe(1);
            }
        }
    });
});

it('lays the filter card out as one even grid for every report, at every width', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach (['details', 'attendance', 'result', 'subject', 'fees', 'library'] as $report) {
            foreach ([[1280, 1400, 'laptop'], [768, 2000, 'tablet'], [360, 3000, 'phone']] as [$width, $height, $shot]) {
                $browser->resize($width, $height)
                    ->visit('http://localhost:8001/reports/students/class-wise?report='.$report)
                    ->waitFor('[data-guide="breakdown-filters"]', 10)->pause(1200)
                    ->screenshot('students-classwise-'.$report.'-'.$shot);

                expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);

                // Every field in the grid is the same width.
                $widths = $browser->script('return [...document.querySelectorAll('[data-guide="breakdown-filters"] > div')].map(e => Math.round(e.getBoundingClientRect().width));')[0];
                expect(count(array_unique($widths)))->toBe(1);
            }
        }
    });
});

