<?php

use App\Models\Enrollment;
use App\Models\Student;
use App\Models\User;
use Laravel\Dusk\Browser;

/*
| Students -> Incomplete data on a real browser (ADR-018): the count grid and
| the list behind a count, at 360 / 768 / 1280, and one blood group picked
| in a row - the searchable select writing through to the server and the row
| turning green.
|
| Against the dev database. The blood group it fills is put back to blank at
| the end, so a run leaves nothing behind.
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

it('holds up on the incomplete data grid and its list at every width', function () {
    $this->browse(function (Browser $browser) {
        $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 1100)
                ->visit('/students/incomplete')
                ->waitForText('Incomplete data')
                ->pause(600)
                ->screenshot("incomplete-grid-{$band}");
            assertNoSidewaysScroll($browser, "incomplete grid @ {$width}");

            $browser->visit('/students/incomplete/students?field=blood_group')
                ->waitForText('Missing data: Blood group')
                ->pause(600)
                ->screenshot("incomplete-list-{$band}");
            assertNoSidewaysScroll($browser, "incomplete list @ {$width}");

            // The other editors: a phone number, the address with its PIN, a photograph.
            foreach (['father_mobile' => 'Father’s mobile', 'address' => 'Permanent address + PIN', 'photo' => 'Photograph'] as $field => $label) {
                $browser->visit("/students/incomplete/students?field={$field}")
                    ->waitForText("Missing data: {$label}")
                    ->pause(500)
                    ->screenshot("incomplete-list-{$field}-{$band}")
                    // And the first row's editor itself, wherever the row put it.
                    ->scrollIntoView('table tbody tr:first-child td:last-child')
                    ->pause(300)
                    ->screenshot("incomplete-list-{$field}-{$band}-row");
                assertNoSidewaysScroll($browser, "incomplete {$field} @ {$width}");
            }
        }
    });
});

it('saves a blood group picked in a row and turns the row green', function () {
    // A student on the roll with no blood group.
    $student = Student::query()
        ->whereNull('blood_group_id')
        ->where('status', 'ACTIVE')
        ->whereIn('id', Enrollment::query()->where('status', 'ACTIVE')->select('student_id'))
        ->orderBy('id')
        ->first();

    expect($student)->not->toBeNull();
    $classId = Enrollment::query()->where('student_id', $student->id)->where('status', 'ACTIVE')->latest('academic_session_id')->value('school_class_id');
    $updatedBy = $student->updated_by;

    try {
        $this->browse(function (Browser $browser) use ($student, $classId) {
            $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail())
                ->resizeViewport(1280, 1100)
                ->visit("/students/incomplete/students?field=blood_group&class={$classId}")
                ->waitForText($student->fullName())
                ->pause(500);

            // Open the row's list and pick the first blood group.
            $browser->script(<<<JS
                const row = document.querySelector('[wire\\\\:key="missing-blood_group-{$student->id}"]');
                row.querySelector('button[role="combobox"]').click();
            JS);
            $browser->pause(300);
            $browser->script(<<<JS
                const row = document.querySelector('[wire\\\\:key="missing-blood_group-{$student->id}"]');
                row.querySelector('button[role="option"]').click();
            JS);

            $browser->waitForText('Blood group saved for')
                ->pause(400)
                ->screenshot('incomplete-list-saved');

            $saved = $browser->script(<<<JS
                const row = document.querySelector('[wire\\\\:key="missing-blood_group-{$student->id}"]');
                return [row.className, row.innerText];
            JS)[0];

            expect($saved[0])->toContain('bg-success-fill')
                ->and(mb_strtoupper($saved[1]))->toContain('SAVED');
        });

        expect($student->fresh()->blood_group_id)->not->toBeNull();
    } finally {
        // Back as it was: this ran against the dev database.
        Student::query()->whereKey($student->id)->update(['blood_group_id' => null, 'updated_by' => $updatedBy]);
    }
});

it('saves a date of birth typed into a row', function () {
    // A student on the roll, their date of birth taken away for the test.
    $student = Student::query()
        ->whereNotNull('dob')
        ->where('status', 'ACTIVE')
        ->whereIn('id', Enrollment::query()->where('status', 'ACTIVE')->select('student_id'))
        ->orderBy('id')
        ->first();

    expect($student)->not->toBeNull();
    $before = ['dob' => $student->dob->format('Y-m-d'), 'updated_by' => $student->updated_by];
    Student::query()->whereKey($student->id)->update(['dob' => null]);

    try {
        $this->browse(function (Browser $browser) use ($student, $before) {
            $typed = Carbon\Carbon::parse($before['dob'])->format('d/m/Y');

            $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail())
                ->resizeViewport(360, 1100)
                ->visit('/students/incomplete/students?field=dob')
                ->waitForText($student->fullName())
                ->pause(500)
                ->type("[id='values.{$student->id}.value-display']", $typed)
                ->keys("[id='values.{$student->id}.value-display']", '{enter}')
                ->waitForText('Date of birth saved for')
                ->pause(400)
                ->scrollIntoView("[id='values.{$student->id}.value-display']")
                ->screenshot('incomplete-list-dob-saved-mobile');
        });

        expect($student->fresh()->dob?->format('Y-m-d'))->toBe($before['dob']);
    } finally {
        Student::query()->whereKey($student->id)->update($before);
    }
});
