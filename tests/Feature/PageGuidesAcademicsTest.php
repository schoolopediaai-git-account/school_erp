<?php

use App\Livewire\Academics\ClassTeachers;
use App\Livewire\Academics\OptionalSubjects;
use App\Livewire\Academics\Rollover;
use App\Livewire\Attendance\StudentAttendance;
use App\Livewire\Timetable\Routine;
use App\Livewire\Timetable\TimetableSetup;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Timetable;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\RolloverService;
use App\Services\StudentSubjectService;
use App\Services\TeacherAssignmentService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\SchoolSeeder;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| "Show me how" on the Academics, Attendance and Timetable pages: every page
| hands its view a walk-through, shows the button, and every balloon points
| at something that is really on the page. The four questions on Promotion
| carry a walk-through of their own.
|
| A step may point at something only some states show (the guide skips it
| when it is not there). Each test names those it leaves out, and another
| test opens the state that shows them where that is easy.
*/

if (! function_exists('guideTargetsOnPage')) {
    /**
     * Assert the page has a walk-through with the given id, the "Show me how"
     * button, and every step's `data-guide` target in its HTML - except the
     * ones listed as shown only in another state.
     *
     * @param  list<string>  $conditional
     * @param  ?list<array{target?: string, title: string, body: string}>  $guide  the page's own when null
     * @return list<string> the targets the guide names
     */
    function guideTargetsOnPage(Testable $page, string $id, array $conditional = [], ?array $guide = null): array
    {
        $guide ??= $page->viewData('guide');

        expect($guide)->toBeArray()->not->toBeEmpty()
            ->and(count($guide))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10);

        $page->assertSee('Show me how')->assertSeeHtml('guide:'.$id);

        $targets = [];

        foreach ($guide as $step) {
            expect($step['title'] ?? '')->not->toBe('')
                ->and($step['body'] ?? '')->not->toBe('');

            if (! isset($step['target'])) {
                continue;
            }

            expect(preg_match('/\[data-guide="([^"]+)"\]/', $step['target'], $m))->toBe(1);
            $targets[] = $m[1];

            if (! in_array($m[1], $conditional, true)) {
                $page->assertSeeHtml('data-guide="'.$m[1].'"');
            }
        }

        // The first balloon is about the page, or at something always there.
        expect($guide[0]['target'] ?? null)->not->toBeIn(array_map(fn ($t) => '[data-guide="'.$t.'"]', $conditional));

        return $targets;
    }
}

// ------------------------------------------------------- class teachers

describe('Class teachers', function () {
    beforeEach(function () {
        $this->seed(SchoolSeeder::class);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        $structure = app(AcademicStructureService::class);
        $this->six = SchoolClass::create(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
        $this->a = Section::create(['name' => 'A']);
        $this->b = Section::create(['name' => 'B']);
        $structure->assignSection($this->six, $this->a);
        $structure->assignSection($this->six, $this->b);
        $this->maths = $structure->saveSubject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
        $structure->assignSubject($this->six, $this->maths);
        $this->anita = Staff::factory()->create(['first_name' => 'Anita', 'status' => 'ACTIVE', 'is_teaching' => true]);

        $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    });

    it('walks through picking a section and its teachers', function () {
        // Arranging needs two subjects; "Same for every section" and "Copy" need a subject teacher.
        $page = Livewire::actingAs($this->admin)->test(ClassTeachers::class);
        $targets = guideTargetsOnPage($page, 'class-teachers', conditional: ['arrange', 'spread-one', 'copy']);

        expect($targets)->toBe(['pick', 'sections', 'class-teacher', 'subjects', 'arrange', 'save', 'spread-one', 'copy', 'next']);
    });

    it('shows the copying buttons once a subject has a teacher', function () {
        app(TeacherAssignmentService::class)->setSubjectTeacher($this->six, $this->a, $this->maths, $this->anita);

        $page = Livewire::actingAs($this->admin)
            ->withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
            ->test(ClassTeachers::class);

        guideTargetsOnPage($page, 'class-teachers', conditional: ['arrange']);
    });

    it('does not tell somebody who can only look about copying', function () {
        app(TeacherAssignmentService::class)->setSubjectTeacher($this->six, $this->a, $this->maths, $this->anita);
        $head = User::factory()->create(['role_id' => Role::where('code', 'vice_principal')->value('id')]);

        $page = Livewire::actingAs($head)
            ->withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
            ->test(ClassTeachers::class);

        expect(guideTargetsOnPage($page, 'class-teachers'))->toBe(['pick', 'sections', 'class-teacher', 'subjects', 'next']);
        $page->assertDontSee('Copy to the other sections')->assertDontSee('Same for every section');
    });
});

// ----------------------------------------------------- optional subjects

describe('Optional subjects', function () {
    beforeEach(function () {
        $this->seed(SchoolSeeder::class);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        $structure = app(AcademicStructureService::class);
        $this->class = SchoolClass::create(['code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
        $this->a = Section::create(['name' => 'A']);
        $this->b = Section::create(['name' => 'B']);
        $structure->assignSection($this->class, $this->a);
        $structure->assignSection($this->class, $this->b);

        $sanskrit = $structure->saveSubject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
        $french = $structure->saveSubject(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
        $structure->assignSubject($this->class, $sanskrit);
        $structure->assignSubject($this->class, $french);
        app(StudentSubjectService::class)->setOptional($this->class, $sanskrit, true, 'Third language');
        app(StudentSubjectService::class)->setOptional($this->class, $french, true, 'Third language');

        Enrollment::create([
            'academic_session_id' => app(SchoolContext::class)->sessionId(),
            'student_id' => Student::factory()->create(['first_name' => 'Asha'])->id,
            'school_class_id' => $this->class->id,
            'section_id' => $this->a->id,
            'roll_no' => 1,
            'status' => 'ACTIVE',
        ]);

        $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    });

    it('walks through picking a section and assigning', function () {
        // Most of the page shows once a class and a section are picked.
        $page = Livewire::actingAs($this->admin)->test(OptionalSubjects::class);
        $targets = guideTargetsOnPage($page, 'optional-subjects', conditional: ['picks']);

        expect($targets)->toBe(['pick', 'picks', 'tab-list', 'subjects-link']);
    });

    it('points at real things once a section is picked', function () {
        $page = Livewire::actingAs($this->admin)
            ->withQueryParams(['class' => $this->class->id, 'section' => $this->a->id])
            ->test(OptionalSubjects::class);

        guideTargetsOnPage($page, 'optional-subjects');
    });
});

// ---------------------------------------------------- student attendance

describe('Student attendance', function () {
    beforeEach(function () {
        // A Wednesday, so "today" can be marked.
        $this->travelTo(Carbon::parse('2026-09-09 10:00'));

        $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
        $session = AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2026-27',
            'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);
        $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
        $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        foreach (['Aarav', 'Bela'] as $roll => $first) {
            Enrollment::create([
                'school_id' => $this->school->id,
                'academic_session_id' => $session->id,
                'student_id' => Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first])->id,
                'school_class_id' => $this->class->id,
                'section_id' => $this->section->id,
                'roll_no' => $roll + 1,
                'status' => 'ACTIVE',
            ]);
        }

        $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    });

    it('walks through picking the day, the class and the section', function () {
        // The holiday form shows once "Declare holiday" is pressed;
        // "Not a holiday" only on a declared holiday.
        $page = Livewire::actingAs($this->admin)->test(StudentAttendance::class);

        expect(guideTargetsOnPage($page, 'student-attendance', conditional: ['holiday-form', 'not-holiday']))
            ->toBe(['day', 'declare-holiday', 'holiday-form', 'not-holiday', 'pick', 'day-list']);

        $page->set('declaring', true);
        guideTargetsOnPage($page, 'student-attendance', conditional: ['not-holiday']);
    });

    it('points at "Not a holiday" on a declared holiday', function () {
        Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-09', 'name' => 'Rain']);

        $page = Livewire::actingAs($this->admin)->test(StudentAttendance::class);

        // On a closed day there is nothing to declare.
        guideTargetsOnPage($page, 'student-attendance', conditional: ['declare-holiday', 'holiday-form']);
    });

    it('walks through marking a register once a section is open', function () {
        $page = Livewire::actingAs($this->admin)
            ->withQueryParams(['class' => $this->class->id, 'section' => $this->section->id])
            ->test(StudentAttendance::class);

        expect(guideTargetsOnPage($page, 'student-attendance-mark'))
            ->toBe(['find', 'not-present', 'all-present', 'all-prep', 'all-absent', 'register', 'status', 'save-bar', 'back']);
    });

    it('walks through reading a register on a day that cannot be marked', function () {
        $page = Livewire::actingAs($this->admin)
            ->withQueryParams(['date' => '2026-09-06', 'class' => $this->class->id, 'section' => $this->section->id])
            ->test(StudentAttendance::class);

        expect(guideTargetsOnPage($page, 'student-attendance-view'))->toBe(['find', 'not-present', 'register', 'back']);
    });
});

// ------------------------------------------------------- timetable setup

describe('Timetable setup', function () {
    beforeEach(function () {
        $this->seed(SchoolSeeder::class);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        $this->structure = app(AcademicStructureService::class);
        $this->class = SchoolClass::create(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
        $this->structure->assignSection($this->class, Section::create(['name' => 'A']));
        $this->maths = $this->structure->saveSubject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
        $this->structure->assignSubject($this->class, $this->maths);
        // A subject with periods, so its row has a teacher.
        app(TimetableSetupService::class)->setLoad($this->class, $this->maths, ['periods_per_week' => 4]);

        $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    });

    it('walks through the steps, a class and its subjects', function () {
        $page = Livewire::actingAs($this->admin)->test(TimetableSetup::class);

        expect(guideTargetsOnPage($page, 'timetable-setup'))
            ->toBe(['steps', 'teacher-load', 'classes', 'week', 'quick-start', 'head', 'periods', 'teacher', 'more', 'next']);
    });

    it('points at the Quick start box once another class has periods to copy', function () {
        $seven = SchoolClass::create(['code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
        $this->structure->assignSubject($seven, $this->maths);
        app(TimetableSetupService::class)->setLoad($seven, $this->maths, ['periods_per_week' => 3]);

        $page = Livewire::actingAs($this->admin)
            ->withQueryParams(['class' => $this->class->id])
            ->test(TimetableSetup::class);

        guideTargetsOnPage($page, 'timetable-setup');
        $page->assertSeeHtml('aria-label="Copy from class"');
    });
});

// ------------------------------------------------------------- timetable

describe('Timetable', function () {
    beforeEach(function () {
        $this->seed(SchoolSeeder::class);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        $class = SchoolClass::create(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
        app(AcademicStructureService::class)->assignSection($class, Section::create(['name' => 'A']));

        $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    });

    it('points at Generate and Timetable setup before there is a timetable', function () {
        // Everything else needs a timetable to show.
        $page = Livewire::actingAs($this->admin)->test(Routine::class);

        expect(guideTargetsOnPage($page, 'timetable', conditional: ['read-by', 'pick', 'version', 'week']))
            ->toBe(['read-by', 'pick', 'version', 'week', 'generate', 'setup-link']);
        $page->assertDontSeeHtml('data-guide="week"');
    });

    it('walks through reading the week once there are two versions', function () {
        Timetable::create(['name' => 'First draft']);
        Timetable::create(['name' => 'Second draft']);

        $page = Livewire::actingAs($this->admin)->test(Routine::class);

        // Timetable setup is offered only while there is no timetable.
        guideTargetsOnPage($page, 'timetable', conditional: ['setup-link']);
    });
});

// ------------------------------------------------------------- promotion

describe('Promotion', function () {
    beforeEach(function () {
        $this->travelTo(Carbon::parse('2027-03-20 10:00'));

        $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
        $this->from = AcademicSession::create([
            'school_id' => $school->id, 'name' => '2026-27',
            'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);
        $this->to = AcademicSession::create([
            'school_id' => $school->id, 'name' => '2027-28',
            'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31',
        ]);

        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        $seven = SchoolClass::create(['school_id' => $school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
        SchoolClass::create(['school_id' => $school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
        $a = Section::create(['school_id' => $school->id, 'name' => 'A']);
        $seven->sections()->syncWithoutDetaching([$a->id => ['school_id' => $school->id]]);

        $student = Student::factory()->create(['school_id' => $school->id, 'first_name' => 'Aarav']);
        Enrollment::create([
            'school_id' => $school->id, 'academic_session_id' => $this->from->id, 'student_id' => $student->id,
            'school_class_id' => $seven->id, 'section_id' => $a->id, 'status' => 'ACTIVE',
        ]);

        $this->setup = ResultSetup::create([
            'school_id' => $school->id, 'academic_session_id' => $this->from->id, 'name' => 'Annual', 'generated_at' => now(),
        ]);
        Result::create([
            'school_id' => $school->id, 'result_setup_id' => $this->setup->id, 'student_id' => $student->id,
            'school_class_id' => $seven->id, 'section_id' => $a->id, 'status' => Result::PASS,
            'obtained' => 200, 'max' => 400, 'percent' => 50, 'subjects' => [],
        ]);

        $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
        $this->actingAs($this->admin);

        $this->move = fn () => app(RolloverService::class)->save([
            'from_session' => $this->from->id,
            'to_session' => $this->to->id,
            'result_setup' => $this->setup->id,
        ]);
    });

    it('walks through starting a move when there is none', function () {
        $page = Livewire::test(Rollover::class);

        expect(guideTargetsOnPage($page, 'promotion-start'))->toBe(['new-move', 'sessions']);
    });

    it('walks through the rules of a new move', function () {
        // The compartment rules show once a result is chosen.
        $page = Livewire::test(Rollover::class)->call('startAdding');

        expect(guideTargetsOnPage($page, 'promotion-rules', conditional: ['result-rules']))
            ->toBe(['years', 'result', 'result-rules', 'copy-teachers', 'cancel-rules', 'save-rules']);

        $page->set('form.result_setup', (string) $this->setup->id);
        guideTargetsOnPage($page, 'promotion-rules');
    });

    it('walks through making, checking, approving and moving the list', function () {
        $move = ($this->move)();

        // Before the list is made: no list, nothing to tick, approve or move
        // yet; one move, so no row of moves to pick from.
        $page = Livewire::test(Rollover::class, ['rolloverId' => $move->id]);
        expect(guideTargetsOnPage($page, 'promotion', conditional: ['moves', 'list', 'tick-all', 'approve', 'move-all']))
            ->toBe(['new-move', 'moves', 'move', 'make-list', 'list', 'tick-all', 'approve', 'move-all', 'sessions']);

        // The list made: it, its ticks and "Approve the list" are on screen.
        $page->call('preview');
        guideTargetsOnPage($page, 'promotion', conditional: ['moves', 'move-all']);

        // Approved: "Move everybody" takes its place.
        $page->call('approve');
        guideTargetsOnPage($page, 'promotion', conditional: ['moves', 'approve']);
        $page->assertSeeHtml('data-guide="back-draft"');
    });

    it('points at the row of moves once there are two', function () {
        $move = ($this->move)();
        // A second move: from the next year on to the one after it.
        $later = AcademicSession::create([
            'school_id' => $this->to->school_id, 'name' => '2028-29',
            'starts_on' => '2028-04-01', 'ends_on' => '2029-03-31',
        ]);
        app(RolloverService::class)->save(['from_session' => $this->to->id, 'to_session' => $later->id, 'result_setup' => '']);

        $page = Livewire::test(Rollover::class, ['rolloverId' => $move->id]);
        guideTargetsOnPage($page, 'promotion', conditional: ['list', 'tick-all', 'approve', 'move-all']);
    });

    it('walks through each question the page asks', function () {
        $move = ($this->move)();
        $page = Livewire::test(Rollover::class, ['rolloverId' => $move->id])->call('preview')->call('approve');

        $dialogs = [
            'execute' => ['confirmingExecute', true, 'promotion-move-everybody', 'execute-dialog'],
            'delete' => ['confirmingDelete', $move->id, 'promotion-remove', 'delete-dialog'],
            'close' => ['confirmingClose', $this->to->id, 'promotion-close-year', 'close-dialog'],
            'reopen' => ['confirmingReopen', $this->to->id, 'promotion-reopen-year', 'reopen-dialog'],
        ];

        foreach ($dialogs as $key => [$property, $value, $id, $marker]) {
            $page->set($property, $value);

            $steps = $page->viewData('dialogGuides')[$key];
            expect(guideTargetsOnPage($page, $id, guide: $steps))->toBe([$marker, $marker])
                ->and(array_column($steps, 'target'))->toBe([
                    '[data-guide="'.$marker.'"] + div > button:last-child',
                    '[data-guide="'.$marker.'"] + div > button:first-child',
                ]);
            // Its own button, answering only its own id.
            $page->assertSeeHtml("{ id: '".$id."' }");

            $page->set($property, $property === 'confirmingExecute' ? false : null);
        }
    });

    it('gives no question a walk-through for somebody who may only look', function () {
        $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]));

        // Built from the abilities alone, so it can be read without the screen.
        $guides = (new ReflectionMethod(Rollover::class, 'dialogGuides'))->invoke(new Rollover);

        expect($guides)->toBe(['execute' => [], 'delete' => [], 'close' => [], 'reopen' => []]);
    });
});
