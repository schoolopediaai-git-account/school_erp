<?php

use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Laravel\Dusk\Browser;

/*
| Fee setup → Who pays what, on a real browser (ADR-018).
|
| Read only: the figures, the filters (class, then section, cleared when the
| class changes), the table as cards on a phone and scrolling in its own box
| on a tablet - at 360, 768 and 1280, with no sideways scroll at any of them.
|
| Nothing is written, but run it against a throwaway database all the same -
| a server started with its own DB_DATABASE and APP_URL, and this file run
| with the same two:
|
|   cd public && DB_DATABASE=school_erp_test_x APP_URL=http://127.0.0.1:8016 php -S 127.0.0.1:8016 \
|       ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
|   DB_DATABASE=school_erp_test_x APP_URL=http://127.0.0.1:8016 vendor/bin/pest tests/Browser/FeeOverviewScreenTest.php
|
| The database needs the seeded school with fees assigned to somebody this
| session (FeeSeeder does it).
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

/**
 * Nothing in this screen's own area is wider than the screen. At 360 the
 * app's header (the icons at its right end) is itself 25px too wide on every
 * page - a layout fault outside this screen, reported separately - so the
 * body check alone cannot tell this screen's fault from that one.
 */
function foAssertFits(Browser $browser, string $where): void
{
    $overflow = $browser->script(
        "const m = document.querySelector('main'); return m.scrollWidth - m.clientWidth;"
    )[0];

    expect($overflow)->toBeLessThanOrEqual(1, "{$where}: the page content is wider than the screen by {$overflow}px");
}

/**
 * The page laid out at exactly this width. Headless Chrome will not make its
 * window narrower than about 480px, so below that resizeViewport() alone
 * lays the page out wider than asked; Chrome's own device emulation does not.
 */
function foBrowserWidth(Browser $browser, int $width): void
{
    $browser->resizeViewport(max($width, 500), 900);
    $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
        'cmd' => 'Emulation.setDeviceMetricsOverride',
        'params' => ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => true],
    ]);
}

/** Pick the n-th option of a searchable select through its visible control. */
function foBrowserPick(Browser $browser, string $id, int $nth = 0): void
{
    $browser->script("document.getElementById('{$id}').closest('[x-data]').querySelector('button[role=combobox]').click()");
    $browser->pause(250);
    $browser->script("Array.from(document.getElementById('{$id}').closest('[x-data]').querySelectorAll('[role=option]')).filter(o => o.offsetParent !== null)[{$nth}].click()");
    $browser->pause(1200);
}

/** Position in the Class dropdown of a class that runs sections and has fees. */
function foBrowserClassWithSections(): int
{
    $session = app(SchoolContext::class)->session();
    $withFees = FeeAssignment::query()->where('academic_session_id', $session->id)->active()->pluck('student_id');
    $classIds = Enrollment::query()->where('academic_session_id', $session->id)->whereIn('student_id', $withFees)
        ->whereNotNull('section_id')->pluck('school_class_id')->map(fn ($id) => (int) $id)->unique()->all();

    $ordered = array_keys(SchoolClass::ordered()->pluck('name', 'id')->all());

    foreach ($ordered as $i => $id) {
        if (in_array($id, $classIds, true)) {
            return $i;
        }
    }

    throw new RuntimeException('The seeded school needs a class with sections and fees assigned.');
}

it('shows who pays what, filters by class and section, at every width', function () {
    $nth = foBrowserClassWithSections();

    $this->browse(function (Browser $browser) use ($nth) {
        $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            foBrowserWidth($browser, $width);
            $browser->visit('/fees/setup?tab=overview')
                ->waitFor('@totals', 30)
                ->waitFor('@overview-table', 30)
                ->pause(600);

            expect($browser->script('return document.querySelector("[dusk=tab-overview]").getAttribute("aria-selected")')[0])->toBe('true');
            expect($browser->script('return document.documentElement.clientWidth')[0])->toBeLessThanOrEqual($width);
            foAssertFits($browser, "all students at {$width}");
            if ($width >= 768) {
                assertNoSidewaysScroll($browser, "all students at {$width}");
            }
            $browser->screenshot("fee-overview-all-{$band}");

            // The section waits for a class.
            expect($browser->script("return document.getElementById('section').closest('[x-data]').querySelector('button[role=combobox]').disabled")[0])->toBeTrue();

            foBrowserPick($browser, 'class', $nth);
            $browser->waitUntil("! document.getElementById('section').closest('[x-data]').querySelector('button[role=combobox]').disabled", 30)
                ->waitFor('@overview-table', 30)->pause(400);
            expect($browser->script('return new URLSearchParams(location.search).get("class")')[0])->not->toBeNull();

            foBrowserPick($browser, 'section', 0);
            $browser->waitUntil('new URLSearchParams(location.search).get("section") !== null', 30)->pause(600);

            // The rows: cards on a phone, a table that scrolls in its own box
            // with the student pinned on a tablet, the full table on a laptop.
            $display = $browser->script('return getComputedStyle(document.querySelector("[dusk=overview-table] tbody tr")).display')[0];
            if ($width < 768) {
                expect($display)->toBe('flex');
            } else {
                expect($display)->toBe('table-row');
            }
            if ($width >= 768 && $width < 1024) {
                expect($browser->script('return getComputedStyle(document.querySelector("[dusk=overview-table] tbody td")).position')[0])->toBe('sticky');
            }

            foAssertFits($browser, "one section at {$width}");
            if ($width >= 768) {
                assertNoSidewaysScroll($browser, "one section at {$width}");
            }
            $browser->screenshot("fee-overview-section-{$band}");
            $browser->scrollIntoView('@overview-table')->pause(300)->screenshot("fee-overview-rows-{$band}");

            // Another class lets the section go.
            foBrowserPick($browser, 'class', $nth === 0 ? 1 : 0);
            $browser->waitUntil('new URLSearchParams(location.search).get("section") === null', 30);
            expect($browser->text('#section-label ~ * button[role=combobox], [aria-labelledby=section-label]'))->not->toBe('A');

            // "No fees yet": the students who still have nothing.
            $browser->visit('/fees/setup?tab=overview&show=none')->waitFor('@totals', 30)->pause(600);
            foAssertFits($browser, "no fees at {$width}");
            if ($width >= 768) {
                assertNoSidewaysScroll($browser, "no fees at {$width}");
            }
            $browser->screenshot("fee-overview-none-{$band}");
        }
    });
});
