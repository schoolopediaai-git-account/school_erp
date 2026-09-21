<?php

use App\Models\Subject;
use App\Models\User;
use Laravel\Dusk\Browser;

/*
| Subjects at 360 / 768 / 1280 (ADR-018). Runs against the development
| database and changes nothing in it.
|
| A subject keeps one pass percentage and a result - marks, grade, or marks
| shown as a grade - that the admin or principal sets on the list. What each
| paper is marked out of is set with each exam (M11-02).
*/

function subjectsAdmin(Browser $browser): Browser
{
    // Dusk's loginAs, so this file runs on its own as well as in the suite.
    return $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());
}

it('shows the subject master at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach ([[360, 900, 'phone'], [768, 1000, 'tablet'], [1280, 1000, 'desktop']] as [$w, $h, $name]) {
            subjectsAdmin($browser->resizeViewport($w, $h))
                ->visit('/settings/subjects?show=BOARD')
                ->waitForText('What the school teaches')
                ->waitFor('tbody tr')
                ->pause(500)
                ->screenshot("subjects-{$name}");

            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1);
        }
    });
});

it('lists each subject with how it is examined, its result and what it takes to pass', function () {
    $this->browse(function (Browser $browser) {
        subjectsAdmin($browser->resizeViewport(1280, 1100))
            ->visit('/settings/subjects')
            ->waitForText('Science')
            ->pause(400);

        $row = fn (string $name) => "return Array.from(document.querySelectorAll('tbody tr'))"
            .".find(r => r.innerText.includes('{$name}')).innerText;";

        $science = $browser->script($row('Science'))[0];

        // Science: theory and practical, marked, passes at 33%.
        expect($science)->toContain('THEORY')->toContain('PRACTICAL')->toContain('33% to pass')
            ->not->toContain('80 + 20');

        // The admin gets the three choices on the row, with Science's own ticked.
        $chosen = $browser->script(
            "const r = Array.from(document.querySelectorAll('tbody tr')).find(r => r.innerText.includes('Science'));"
            ."return Array.from(r.querySelectorAll('input[type=\"radio\"]:checked')).map(i => i.value);"
        )[0];

        expect($chosen)->toBe(['MARKS']);

        // And the row's buttons are on screen at 1280, not pushed off the side
        // of the table the way a three-button switch pushed them.
        $clipped = $browser->script(
            "const t = document.querySelector('tbody tr [data-cell=\"actions\"]').getBoundingClientRect();"
            ."const box = document.querySelector('table').parentElement.getBoundingClientRect();"
            .'return t.right - box.right;'
        )[0];

        expect($clipped)->toBeLessThanOrEqual(1);

        // A graded subject has no pass mark to show.
        expect($browser->script($row('Art Education'))[0])->not->toContain('to pass');
    });
});

it('asks only for the pass mark when a subject is added', function () {
    $this->browse(function (Browser $browser) {
        subjectsAdmin($browser->resizeViewport(1280, 1300))
            ->visit('/settings/subjects')
            ->waitForText('Science')
            ->pressLabel('Add subject')
            ->waitFor('input[name="form.pass_percent"]')
            ->assertMissing('input[name="form.theory_max"]')
            ->assertMissing('input[name="form.practical_pass"]')
            ->assertMissing('input[name="form.internal_max"]')
            ->pause(300)
            ->screenshot('subjects-add');
    });
});

it('refuses a pass mark above 100', function () {
    $this->browse(function (Browser $browser) {
        subjectsAdmin($browser->resizeViewport(1280, 1300))
            ->visit('/settings/subjects')
            ->waitForText('Science')
            ->pressLabel('Add subject')
            ->waitFor('input[name="form.pass_percent"]')
            ->type('form.name', 'Test subject')
            ->type('form.code', 'TESTX')
            ->type('form.pass_percent', '150')
            ->pressLabel('Add subject')
            ->waitForText('Pass marks are a percentage — no more than 100.')
            ->screenshot('subjects-validation');
    });

    expect(Subject::where('code', 'TESTX')->exists())->toBeFalse();
});
