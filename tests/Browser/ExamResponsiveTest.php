<?php

use App\Models\Exam;
use App\Models\ExamAttendance;
use App\Models\ExamSeatPlan;
use App\Models\ExamSubject;
use App\Models\GradeScale;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\User;
use Laravel\Dusk\Browser;

/*
| The exam screens ExamScreensTest does not reach - Grade scales, Seat plan,
| Exam attendance, Results - and Promotion, at the three widths ADR-018 names:
| 360, 768 and 1280. As the principal, on the development database's seeded
| exam term (ResultSeeder). Nothing is saved.
|
| The one rule checked everywhere: the page never scrolls sideways. A table
| that is a matrix may scroll inside itself; the page may not.
*/

function examWidthsPrincipal(Browser $browser): Browser
{
    return $browser->loginAs(User::query()->where('email', 'principal@school.test')->firstOrFail());
}

/** Visit a page at each width, wait for it, check it, keep a screenshot. */
function atEveryWidth(Browser $browser, string $url, string $waitFor, string $name): void
{
    foreach ([360 => 800, 768 => 1024, 1280 => 900] as $width => $height) {
        $browser->resizeViewport($width, $height)->visit($url)->waitFor($waitFor, 15)->pause(700);

        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0, "{$name} scrolls sideways at {$width}px");

        $browser->resizeViewport($width, 2400)->pause(300)->screenshot("{$name}-{$width}");
    }
}

it('shows grade scales and their bands at every width', function () {
    $scale = GradeScale::query()->firstOrFail();

    $this->browse(function (Browser $browser) use ($scale) {
        examWidthsPrincipal($browser);
        atEveryWidth($browser, "/exams/grades?scale={$scale->id}", 'input[wire\\:model="bands.0.grade"]', 'grade-scales');

        // On a phone each band is a card, its headings beside the boxes.
        $browser->resizeViewport(360, 800)->visit("/exams/grades?scale={$scale->id}")
            ->waitFor('table[data-stack] tbody tr', 15);

        expect($browser->script("return getComputedStyle(document.querySelector('table[data-stack] tbody tr')).display;")[0])
            ->toBe('flex');
    });
});

it('shows the seat plan at every width', function () {
    $plan = ExamSeatPlan::query()->firstOrFail();

    $this->browse(function (Browser $browser) use ($plan) {
        examWidthsPrincipal($browser);

        $base = "/exams/seating?exam={$plan->exam_id}&day={$plan->exam_on->toDateString()}";
        atEveryWidth($browser, $base.'&view=rooms', 'table[data-stack]', 'seat-plan-rooms');
        atEveryWidth($browser, $base.'&view=seats', '[data-print-hide]', 'seat-plan-seats');
        atEveryWidth($browser, $base.'&view=classes', 'table[data-stack]', 'seat-plan-classes');
    });
});

it('shows exam attendance, the papers and one list, at every width', function () {
    $taken = ExamAttendance::query()->firstOrFail();
    $paper = ExamSubject::query()->findOrFail($taken->exam_subject_id);

    $this->browse(function (Browser $browser) use ($paper, $taken) {
        examWidthsPrincipal($browser);

        $day = $paper->exam_on->toDateString();
        atEveryWidth($browser, "/exams/attendance?exam={$paper->exam_id}&day={$day}", 'button[wire\\:click^="open("]', 'exam-attendance-papers');

        $list = "/exams/attendance?exam={$paper->exam_id}&day={$day}&paper={$paper->id}&section=".($taken->section_id ?? 0);
        atEveryWidth($browser, $list, 'input[type="checkbox"][wire\\:model\\.live^="absent."]', 'exam-attendance-list');

        // The Save button stays on screen however long the list is.
        $browser->resizeViewport(360, 700)->visit($list)->waitForText('SAVE ATTENDANCE', 15);
        expect($browser->script("const r = [...document.querySelectorAll('button')].find(b => b.innerText.includes('SAVE ATTENDANCE')).getBoundingClientRect(); return r.bottom <= window.innerHeight;")[0])
            ->toBeTrue();
    });
});

it('shows results and the tabulation at every width', function () {
    $setup = ResultSetup::query()->whereNotNull('generated_at')->firstOrFail();
    $classId = Result::query()->where('result_setup_id', $setup->id)->value('school_class_id');

    $this->browse(function (Browser $browser) use ($setup, $classId) {
        examWidthsPrincipal($browser);
        atEveryWidth($browser, '/exams/results', 'main', 'results-setups');
        atEveryWidth($browser, "/exams/results?result={$setup->id}&class={$classId}", 'table[data-pin] tbody tr', 'results-tabulation');

        // The class summary, opened, on a phone.
        $browser->resizeViewport(360, 800)->visit("/exams/results?result={$setup->id}&class={$classId}")
            ->waitForText('CLASS SUMMARY', 15)
            ->script("document.querySelector('details').open = true;");
        $browser->pause(400);

        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
        $browser->resizeViewport(360, 2400)->pause(300)->screenshot('results-summary-360');
    });
});

it('shows board rules at every width', function () {
    $this->browse(function (Browser $browser) {
        examWidthsPrincipal($browser);
        atEveryWidth($browser, '/settings/board', 'main', 'board-rules');
    });
});

it('shows student and staff ID cards at every width', function () {
    $classId = SchoolClass::query()->where('code', 'VI')->value('id');

    $this->browse(function (Browser $browser) use ($classId) {
        examWidthsPrincipal($browser);
        atEveryWidth($browser, "/students/id-cards?class={$classId}", 'main', 'student-id-cards');

        // The preview's details read at 14 px or more, on a phone and a desk.
        foreach ([360 => 800, 1280 => 900] as $width => $height) {
            $browser->resizeViewport($width, $height)->visit("/students/id-cards?class={$classId}")->waitFor('main', 15)->pause(1200);
            $px = $browser->script("
                const line = document.querySelector('[x-ref=card] div[style*=\"white-space: nowrap\"] span');
                const box = line.getBoundingClientRect(), size = parseFloat(getComputedStyle(line).fontSize);
                return size * (document.querySelector('[x-ref=card]').getBoundingClientRect().width / document.querySelector('[x-ref=card]').offsetWidth);
            ")[0];
            expect($px)->toBeGreaterThanOrEqual(14.0, "details read at {$px}px at {$width}px");
        }
        atEveryWidth($browser, '/staff/id-cards', 'main', 'staff-id-cards');
    });
});

it('shows promotion at every width', function () {
    $this->browse(function (Browser $browser) {
        examWidthsPrincipal($browser);
        atEveryWidth($browser, '/academics/promotion', 'main', 'promotion');
    });
});

it('opens the exam card menu with the screens the exam leads to', function () {
    $exam = Exam::query()->whereNotNull('published_at')->orderBy('starts_on')->firstOrFail();

    $this->browse(function (Browser $browser) use ($exam) {
        examWidthsPrincipal($browser)->resizeViewport(360, 800)->visit('/exams')->waitForText('EXAMS THIS SESSION', 15)->pause(500);

        // The card's footer is one row at 360, not three.
        $height = $browser->script("return document.querySelector('[wire\\\\:key=\"exam-{$exam->id}\"] .bg-surface-alt').getBoundingClientRect().height;")[0];
        expect($height)->toBeLessThan(90);

        $browser->within("[wire\\:key=\"exam-{$exam->id}\"]", function (Browser $card) {
            $card->press('MORE');
        });

        // Every card teleports its own menu to <body>; read the one that is open.
        $open = $browser->pause(400)->script(
            "return [...document.querySelectorAll('[role=\"menu\"]')].filter(m => m.getClientRects().length > 0).map(m => m.innerText).join('|');"
        )[0];

        expect(mb_strtoupper($open))->toContain('SEAT PLAN')->toContain('EXAM ATTENDANCE')->toContain('RESULTS');
    });
});
