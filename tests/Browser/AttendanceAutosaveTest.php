<?php

use App\Models\Enrollment;
use App\Models\StaffAttendance;
use App\Models\StudentAttendance;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| The marking grids save themselves: no Save button, a short pause after a
| tap, one request, and a "Saved" the teacher can see. A staff time is set on
| a clock that opens on the current time.
|
| These run against the development database, so each test puts back exactly
| the rows it found for today when it is done - real marks are never lost.
*/

function attendanceAutosaveLogin(Browser $browser): Browser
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

/**
 * Run $test with today's rows of $query set aside, and put them back after.
 */
function withTodaySetAside(string $table, callable $scope, callable $test): void
{
    $query = fn () => $scope(DB::table($table)->whereDate('date', today()));
    $saved = $query()->get()->map(fn ($row) => (array) $row)->all();

    $query()->delete();

    try {
        $test();
    } finally {
        $query()->delete();

        if ($saved !== []) {
            DB::table($table)->insert($saved);
        }
    }
}

it('saves a tap by itself and says so', function () {
    if (today()->isSunday()) {
        $this->markTestSkipped('Sunday: nothing can be marked today.');
    }

    $enrollment = Enrollment::query()->where('status', 'ACTIVE')->whereNotNull('section_id')->orderBy('id')->firstOrFail();
    $scope = fn ($q) => $q->where('school_class_id', $enrollment->school_class_id)->where('section_id', $enrollment->section_id);

    withTodaySetAside('student_attendances', $scope, function () use ($enrollment, $scope) {
        $this->browse(function (Browser $browser) use ($enrollment) {
            attendanceAutosaveLogin($browser->resize(1280, 900))
                ->visit("/attendance?class={$enrollment->school_class_id}&section={$enrollment->section_id}")
                // Labels are uppercased by CSS, and Dusk reads what is on screen.
                ->waitForText('EVERYONE PRESENT — SAVE')
                // No Save button to press.
                ->assertDontSee('SAVE ATTENDANCE')
                // Tap the first name: absent. A script click, because Dusk
                // scrolls the row under the sticky header before clicking.
                ->script('document.querySelector(\'button[aria-label^="Switch "]\').click()');

            $browser->waitForText('SAVED', 10)->waitForText('saved for', 10);
        });

        $today = $scope(StudentAttendance::query()->whereDate('date', today()));

        // The whole section went in with the one tap, and exactly one is absent.
        expect((clone $today)->count())->toBeGreaterThan(0)
            ->and((clone $today)->where('status', 'A')->count())->toBe(1);
    });
});

it('sets a staff time from the clock, opened on the current time', function () {
    if (today()->isSunday()) {
        $this->markTestSkipped('Sunday: nothing can be marked today.');
    }

    withTodaySetAside('staff_attendances', fn ($q) => $q, function () {
        $clock = null;

        $this->browse(function (Browser $browser) use (&$clock) {
            // A phone: the clock rises from the bottom of the screen.
            attendanceAutosaveLogin($browser->resize(390, 844))
                ->visit('/attendance/staff')
                ->waitFor('ol button[aria-label="In time"]')
                // Open the first person's In clock (not the "same time for
                // everyone" one above the list); it starts on the current
                // time, so one press of Set is the whole job.
                ->script("document.querySelector('ol button[aria-label=\"In time\"]').click()");

            // The clock reads the device's own time (IST on a school phone),
            // so compare with the browser's clock, not the server's.
            $clock = $browser->script('const d = new Date(); return d.getHours() * 60 + d.getMinutes();')[0];

            $browser->waitForText('Tap the hour')
                ->pause(300)
                ->screenshot('staff-clock-phone')
                ->script(<<<'JS'
                    // offsetParent is null for a fixed element, which the phone sheet is.
                    const dialog = [...document.querySelectorAll('[role=dialog]')].find(d => d.getClientRects().length > 0);
                    [...dialog.querySelectorAll('button')].find(b => b.textContent.trim() === 'Set').click();
                JS);

            $browser->waitForText('SAVED', 10);
        });

        $time = StaffAttendance::query()->whereDate('date', today())->whereNotNull('check_in')->value('check_in');

        [$h, $m] = array_map('intval', explode(':', (string) $time));

        expect($time)->not->toBeNull()
            ->and(abs($h * 60 + $m - $clock))->toBeLessThanOrEqual(2);
    });
});
