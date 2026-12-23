<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| The marks register in a real browser: type down a subject with Enter, the
| row saves itself, a reload shows the marks, a mark above the part's "out of"
| turns red and is not sent, a view tab hides the other columns, and a block
| pasted from Excel fills down and across. At 1280, 768 and 360.
|
| NOT on the development database. It writes marks, so it runs against a
| throwaway one served by its own `php -S` (see the report of 2026-09-30):
|
|   cd public && DB_DATABASE=school_erp_test_reg_grid_dusk APP_URL=http://localhost:8011 \
|       php -S 127.0.0.1:8011 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
|   DB_DATABASE=school_erp_test_reg_grid_dusk APP_URL=http://localhost:8011 vendor/bin/pest tests/Browser/MarksRegisterTest.php
|
| `localhost`, not 127.0.0.1: the licence is bound to that host (any port).
| The fixture below builds itself once on an empty database and clears the
| exam's marks before every test, so each run starts from blank boxes.
*/

/**
 * Class VIII A: eight students; English for all, Sanskrit for the odd rolls
 * (a choice), Art graded. Half Yearly: Notebook 10 + Term exam 80.
 *
 * @return array{user: int, url: string, english: int, sanskrit: int, art: int}
 */
function registerGridFixture(): array
{
    if (! str_contains((string) config('database.connections.mysql.database'), 'dusk')) {
        throw new RuntimeException('Run this against the throwaway Dusk database, never the development one.');
    }

    if (! School::query()->exists()) {
        $school = School::create(['name' => 'Register Test School', 'board_code' => 'CBSE']);
        $session = AcademicSession::create(['school_id' => $school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        $structure = app(AcademicStructureService::class);
        $exams = app(ExamService::class);
        $options = app(StudentSubjectService::class);

        $eight = SchoolClass::create(['school_id' => $school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
        $a = Section::create(['school_id' => $school->id, 'name' => 'A']);

        $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
        $english = $subject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
        $sanskrit = $subject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
        $art = $subject(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

        foreach ([$english, $sanskrit, $art] as $s) {
            $structure->assignSubject($eight, $s);
        }
        $options->setOptional($eight, $sanskrit, true, 'Third language');

        foreach (['Aarav', 'Bela', 'Chirag', 'Divya', 'Esha', 'Farhan', 'Gauri', 'Harsh'] as $i => $name) {
            $student = Student::factory()->create(['school_id' => $school->id, 'first_name' => $name, 'last_name' => 'Kumar']);
            Enrollment::create([
                'school_id' => $school->id, 'academic_session_id' => $session->id, 'student_id' => $student->id,
                'school_class_id' => $eight->id, 'section_id' => $a->id, 'roll_no' => $i + 1, 'status' => 'ACTIVE',
            ]);
            if ($i % 2 === 0) {
                $options->pick($student, $sanskrit);
            }
        }

        $exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$eight->id]]);
        app(MarkDistributionService::class)->save($exam, [$eight->id], [
            ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
            ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
        ], null, '33');
        foreach ([$english, $sanskrit, $art] as $s) {
            $exams->savePaper($exam, $eight, $s, ['exam_on' => '2026-09-14']);
        }
        $exams->publish($exam);

        $scale = app(GradeScaleService::class)->createFromTemplate('cbse-coscholastic-3');
        app(GradeScaleService::class)->setUses($scale, [], []);

        User::factory()->create(['email' => 'register-principal@school.test', 'role_id' => Role::where('code', 'principal')->value('id')]);
    }

    // Blank boxes at the start of every test.
    foreach (['exam_marks', 'exam_grades', 'exam_mark_changes', 'exam_mark_sheets'] as $table) {
        DB::table($table)->delete();
    }

    $exam = DB::table('exams')->where('name', 'Half Yearly')->first();
    $class = SchoolClass::query()->where('code', 'VIII')->firstOrFail();
    $term = DB::table('exam_components')->where('exam_id', $exam->id)->where('title', 'Term exam')->value('id');

    return [
        'user' => (int) User::query()->where('email', 'register-principal@school.test')->value('id'),
        'url' => '/exams/register?'.http_build_query([
            'exam' => $exam->id, 'class' => $class->id,
            'section' => Section::query()->where('name', 'A')->value('id'), 'part' => $term,
        ]),
        'english' => (int) Subject::query()->where('code', 'ENG')->value('id'),
        'sanskrit' => (int) Subject::query()->where('code', 'SANS')->value('id'),
        'art' => (int) Subject::query()->where('code', 'ART')->value('id'),
    ];
}

function registerBox(Browser $browser, string $at): ?string
{
    return $browser->script("return document.querySelector('[data-grid=\"{$at}\"]')?.value ?? null;")[0];
}

/** Bring a box to the middle of the screen first: the status bar pins to the bottom. */
function registerClick(Browser $browser, string $at): Browser
{
    $browser->script('document.querySelector(\'[data-grid="'.$at.'"]\').scrollIntoView({ block: "center" });');

    return $browser->pause(150)->click("[data-grid=\"{$at}\"]");
}

function registerFocused(Browser $browser): ?string
{
    return $browser->script('return document.activeElement?.dataset?.grid ?? null;')[0];
}

function registerOpen(Browser $browser, array $fixture, int $width, int $height): Browser
{
    return $browser->loginAs($fixture['user'])
        ->resizeViewport($width, $height)
        ->visit($fixture['url'])
        ->waitFor('[data-grid="0-0"]', 20)
        ->pause(500);
}

it('types down a subject, saves, and keeps the marks after a reload', function () {
    $fixture = registerGridFixture();

    $this->browse(function (Browser $browser) use ($fixture) {
        registerOpen($browser, $fixture, 1280, 900);

        // Enter goes down the same subject.
        registerClick($browser, '0-0')->keys('[data-grid="0-0"]', '45', '{enter}')->pause(120);
        expect(registerFocused($browser))->toBe('1-0');
        $browser->keys('[data-grid="1-0"]', '46', '{enter}')->pause(120);
        $browser->keys('[data-grid="2-0"]', 'a', '{enter}')->pause(120);
        expect(registerFocused($browser))->toBe('3-0')
            ->and(registerBox($browser, '2-0'))->toBe('AB');

        // ↑ goes back.
        $browser->keys('[data-grid="3-0"]', '{arrow_up}')->pause(120);
        expect(registerFocused($browser))->toBe('2-0');

        // At the last student, Enter goes to the top of the next subject.
        registerClick($browser, '7-0')->keys('[data-grid="7-0"]', '{enter}')->pause(120);
        expect(registerFocused($browser))->toBe('0-1');

        $browser->waitForText('SAVED', 10)->pause(300);
        $browser->screenshot('marks-register-1280-typed');

        $browser->refresh()->waitFor('[data-grid="0-0"]', 20)->pause(500);
        expect([registerBox($browser, '0-0'), registerBox($browser, '1-0'), registerBox($browser, '2-0')])->toBe(['45', '46', 'AB']);

        // The progress line counts what is filled.
        expect($browser->script("return document.querySelector('[x-text=\"progress.filled\"]').innerText;")[0])->toBe('3');
    });
});

it('turns a mark above the maximum red and does not send it', function () {
    $fixture = registerGridFixture();

    $this->browse(function (Browser $browser) use ($fixture) {
        registerOpen($browser, $fixture, 1280, 900);

        registerClick($browser, '0-0')->keys('[data-grid="0-0"]', '95', '{tab}')->pause(1500);

        expect($browser->script("return document.querySelector('[data-grid=\"0-0\"]').className;")[0])->toContain('border-error');
        $browser->assertSee('English: This box is out of 80.')
            ->assertSee('Fix the red boxes — they are not saved');
        $browser->screenshot('marks-register-1280-red-box');

        expect(DB::table('exam_marks')->count())->toBe(0);

        // Put right, it goes.
        registerClick($browser, '0-0')->keys('[data-grid="0-0"]', '75', '{tab}')->waitForText('SAVED', 10);
        expect((float) DB::table('exam_marks')->where('subject_id', $fixture['english'])->value('marks'))->toBe(75.0);
    });
});

it('hides columns with a view tab and fills a pasted block down and across', function () {
    $fixture = registerGridFixture();

    $this->browse(function (Browser $browser) use ($fixture) {
        registerOpen($browser, $fixture, 1280, 900);

        $shown = fn (int $subject) => $browser->script("return getComputedStyle(document.getElementById('rg-h{$subject}')).display !== 'none';")[0];

        // The second tab is the co-scholastic subjects: Art only.
        $browser->script('document.querySelectorAll(\'[role="group"] button\')[2].click();');
        $browser->pause(300);
        expect($shown($fixture['english']))->toBeFalse()
            ->and($shown($fixture['art']))->toBeTrue()
            ->and($browser->script("return getComputedStyle(document.getElementById('rg-hatt')).display;")[0])->toBe('none');
        $browser->script('document.querySelector("table.u-register").scrollIntoView({ block: "start" }); window.scrollBy(0, -160);');
        $browser->pause(200)->screenshot('marks-register-1280-co-scholastic');

        // All again.
        $browser->script('document.querySelectorAll(\'[role="group"] button\')[0].click();');
        $browser->pause(300);
        expect($shown($fixture['english']))->toBeTrue();

        // One subject from the Subject dropdown; the All tab puts every one back.
        $browser->script("const s = document.getElementById('registerSubject'); s.value = '{$fixture['sanskrit']}'; s.dispatchEvent(new Event('change'));");
        $browser->pause(300);
        expect($shown($fixture['english']))->toBeFalse()
            ->and($shown($fixture['sanskrit']))->toBeTrue()
            ->and($shown($fixture['art']))->toBeFalse();
        $browser->script('document.querySelectorAll(\'[role="group"] button\')[0].click();');
        $browser->pause(300);
        expect($shown($fixture['english']))->toBeTrue()
            ->and($browser->script("return document.getElementById('registerSubject').value;")[0])->toBe('');

        // English then Sanskrit, two students. Bela (row 2) does not take
        // Sanskrit: her second cell is dropped, the rest keep their places.
        $browser->script(<<<'JS'
            const box = document.querySelector('[data-grid="0-0"]');
            box.focus();
            const data = new DataTransfer();
            data.setData('text', '10\t20\n11\t21\n');
            box.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
        JS);
        $browser->pause(300);

        expect([registerBox($browser, '0-0'), registerBox($browser, '0-1'), registerBox($browser, '1-0'), registerBox($browser, '1-1')])
            ->toBe(['10', '20', '11', null]);

        $browser->waitForText('SAVED', 10)->pause(300);
        $browser->refresh()->waitFor('[data-grid="0-0"]', 20)->pause(500);
        expect([registerBox($browser, '0-0'), registerBox($browser, '0-1'), registerBox($browser, '1-0')])->toBe(['10', '20', '11']);

        // Nothing sideways on the page itself: the table scrolls in its box.
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
    });
});

it('stores a mark typed just before the part is changed', function () {
    $fixture = registerGridFixture();

    $this->browse(function (Browser $browser) use ($fixture) {
        registerOpen($browser, $fixture, 1280, 900);

        // Typed, and the part changed at once - well inside the save delay.
        registerClick($browser, '0-0')->keys('[data-grid="0-0"]', '12');
        $browser->script(<<<'JS'
            const s = document.getElementById('registerPart');
            s.value = Array.from(s.options).find((o) => o.text.startsWith('Notebook')).value;
            s.dispatchEvent(new Event('change', { bubbles: true }));
        JS);

        $browser->waitUsing(15, 200, fn () => str_contains((string) $browser->script('return location.search;')[0], 'part=')
            && $browser->script('return document.querySelector("[data-register-grid] h2 + p")?.innerText ?? "";')[0] === 'Half Yearly · Notebook');

        expect((float) DB::table('exam_marks')->where('subject_id', $fixture['english'])->value('marks'))->toBe(12.0)
            ->and(registerBox($browser, '0-0'))->toBe('');
    });
});

it('holds up on a tablet and a phone', function () {
    $fixture = registerGridFixture();

    $this->browse(function (Browser $browser) use ($fixture) {
        foreach ([768 => 1000, 360 => 800] as $width => $height) {
            registerOpen($browser, $fixture, $width, $height);

            $browser->script('document.querySelector(\'[data-grid="0-0"]\').scrollIntoView({ block: "center" });');
            $browser->pause(200)->click('[data-grid="0-0"]')->keys('[data-grid="0-0"]', '33', '{enter}')->pause(150);
            expect(registerFocused($browser))->toBe('1-0');
            $browser->waitForText('SAVED', 10)->pause(300);

            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
                ->toBeLessThanOrEqual(0, "the page scrolls sideways at {$width}px");

            $browser->script('window.scrollTo(0, 0);');
            $browser->pause(200)->screenshot("marks-register-{$width}-top");
            $browser->script('document.querySelector(\'[data-grid="0-0"]\').scrollIntoView({ block: "start" });');
            $browser->pause(200)->screenshot("marks-register-{$width}-grid");
        }

        // A narrow desktop: the table scrolls in its box, the student stays put.
        registerOpen($browser, $fixture, 1024, 800);
        $browser->script('const t = document.querySelector("table.u-register"); t.scrollIntoView({ block: "start" }); window.scrollBy(0, -120); t.parentElement.scrollLeft = 400;');
        $browser->pause(300)->screenshot('marks-register-1024-scrolled');
        expect($browser->script('const w = document.querySelector("table.u-register").parentElement; return w.scrollWidth > w.clientWidth;')[0])->toBeTrue()
            ->and($browser->script('return getComputedStyle(document.querySelector("table.u-register tbody td")).position;')[0])->toBe('sticky');

        // Back at a desktop, for the record: the whole page.
        registerOpen($browser, $fixture, 1280, 900);
        $browser->script('window.scrollTo(0, 0);');
        $browser->pause(200)->screenshot('marks-register-1280-top');
    });
});
