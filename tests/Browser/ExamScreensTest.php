<?php

use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\MarkEntryService;
use Laravel\Dusk\Browser;

/*
| Exams, Marks distribution and Exam subjects at a phone and a desktop, as the
| principal. Runs on the development database's seeded exams and saves nothing.
|
| .t-label and .t-overline are uppercased by CSS and Dusk reads what is
| rendered, so the waits on them are in capitals.
*/

function examsPrincipal(Browser $browser): Browser
{
    return $browser->loginAs(User::query()->where('email', 'principal@school.test')->firstOrFail());
}

function examsNoSidewaysScroll(Browser $browser): void
{
    expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
        ->toBeLessThanOrEqual(0);
}

it('shows the exams at both widths without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        examsPrincipal($browser)->resize(390, 844)
            ->visit('/exams')->waitForText('EXAMS THIS SESSION', 10)->pause(700);

        examsNoSidewaysScroll($browser);

        $browser->resize(390, 2600)->pause(400)->screenshot('exams-phone');

        $browser->resize(1440, 1800)->visit('/exams')->waitForText('EXAMS THIS SESSION', 10)->pause(900)
            ->screenshot('exams-desktop');
    });
});

it('sets marks one class at a time, with patterns a click away', function () {
    // The draft exam: a published one's marks are fixed.
    $exam = Exam::query()->where('name', 'Annual Exam')->firstOrFail();
    $eight = SchoolClass::query()->where('code', 'VIII')->firstOrFail();

    $this->browse(function (Browser $browser) use ($exam, $eight) {
        examsPrincipal($browser)->resize(1440, 1800)
            ->visit("/exams/marks?exam={$exam->id}&class={$eight->id}")
            ->waitForText('COUNTED AS', 10)->pause(900)
            ->assertInputValue('input[wire\\:model\\.blur="rows.1.title"]', 'Internal assessment')
            ->assertSee('Same marks for other classes?');

        examsNoSidewaysScroll($browser);

        $browser->screenshot('marks-distribution-desktop');

        // The pattern cards, without saving anything.
        $browser->press('USE A PATTERN')->waitForText('Start again from a pattern', 10)->pause(700)
            ->assertSee('SUGGESTED')
            ->screenshot('marks-distribution-patterns-desktop');

        $browser->resize(390, 844)->visit("/exams/marks?exam={$exam->id}&class={$eight->id}")
            ->waitForText('Out of', 10)->pause(700);

        examsNoSidewaysScroll($browser);

        $browser->resize(390, 2600)->pause(400)->screenshot('marks-distribution-phone');
    });
});

it('shows the marks lists and a marks grid at both widths', function () {
    $user = User::query()->where('email', 'principal@school.test')->firstOrFail();
    $entry = app(MarkEntryService::class);
    $exam = $entry->exams()->firstOrFail();
    // An open list: a submitted one is locked and has no fill row.
    $list = $entry->sheets($exam, $user)->first(fn (array $sheet) => $sheet['status'] !== 'SUBMITTED');

    $grid = '/exams/entry?'.http_build_query([
        'exam' => $exam->id, 'class' => $list['class']->id, 'section' => $list['section']?->id ?? 0, 'subject' => $list['subject']->id,
    ]);

    $this->browse(function (Browser $browser) use ($grid) {
        examsPrincipal($browser)->resize(1440, 1800)
            ->visit('/exams/entry?show=all')->waitForText('subject lists submitted', 10)->pause(800);

        examsNoSidewaysScroll($browser);
        $browser->screenshot('marks-entry-lists-desktop');

        $browser->visit($grid)->waitFor('[data-grid="0-0"]', 10)->pause(900)
            ->assertSee('Fill empty boxes with');

        examsNoSidewaysScroll($browser);
        $browser->screenshot('marks-entry-grid-desktop');

        $browser->resize(390, 844)->visit($grid)->waitFor('[data-grid="0-0"]', 10)->pause(700);

        examsNoSidewaysScroll($browser);
        $browser->resize(390, 2600)->pause(400)->screenshot('marks-entry-grid-phone');
    });
});

it('lists a class’s papers on Exam subjects, and only subjects ticked for Exams', function () {
    $exam = Exam::query()->where('name', 'Half Yearly')->firstOrFail();
    $eight = SchoolClass::query()->where('code', 'VIII')->firstOrFail();

    $this->browse(function (Browser $browser) use ($exam, $eight) {
        examsPrincipal($browser)->resize(1440, 1800)
            ->visit("/exams/subjects?exam={$exam->id}&class={$eight->id}")
            ->waitForText('IN EXAM', 10)->pause(900);

        // Every subject listed is ticked for Exams on Subjects.
        $listed = $browser->script(
            "return Array.from(document.querySelectorAll('tbody tr td[data-cell=\"identity\"] span.font-mono')).map(s => s.innerText.split(' ')[0].trim());"
        )[0];

        $ticked = $eight->subjects()->shownIn('exams')->pluck('subjects.code')->all();

        expect($listed)->not->toBeEmpty();
        foreach ($listed as $code) {
            expect($ticked)->toContain($code);
        }

        // The marks columns are the class's parts.
        $browser->assertSee('PERIODIC TEST')->assertSee('TERM EXAM');

        examsNoSidewaysScroll($browser);

        $browser->screenshot('exam-subjects-desktop');

        // Below 768px the table is cards and its header row is hidden, so wait
        // for the rows themselves.
        $browser->resize(390, 844)->visit("/exams/subjects?exam={$exam->id}&class={$eight->id}")
            ->waitFor('table[data-stack] tbody tr', 10)->pause(700);

        examsNoSidewaysScroll($browser);

        $browser->resize(390, 2600)->pause(400)->screenshot('exam-subjects-phone');
    });
});
