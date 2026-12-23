<?php

use App\Livewire\Exams\MarksRegisterLog;
use App\Livewire\Exams\MarksRegisterSummary;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Marks register -> Summary and Log.
|
| Class VIII, sections A (Aarav 1, Bela 2, Chirag 3) and B (Dev 1): English
| for everyone, Sanskrit or French as a choice (Aarav and Chirag Sanskrit,
| Bela French, Dev nothing), Art graded. Class IX is not split: Esha, English
| only.
|
| Half Yearly: in VIII Periodic test 10 (from Periodic Test 1), Notebook 10,
| Term exam 80 - the graded subjects go with the Term exam; in IX Notebook and
| Term exam. Asha teaches English in VIII A only.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    // VIII runs A and B; IX has no sections.
    foreach ([$this->a, $this->b] as $section) {
        $this->eight->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->sanskrit = $subject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
    $this->french = $subject(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->english, $this->sanskrit, $this->french, $this->art] as $s) {
        $structure->assignSubject($this->eight, $s);
    }
    $structure->assignSubject($this->nine, $this->english);

    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->sanskrit, true, 'Third language');
    $options->setOptional($this->eight, $this->french, true, 'Third language');

    $enrol = function (string $name, SchoolClass $class, ?Section $section, int $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Test']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section?->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->eight, $this->a, 1);
    $this->bela = $enrol('Bela', $this->eight, $this->a, 2);
    $this->chirag = $enrol('Chirag', $this->eight, $this->a, 3);
    $this->dev = $enrol('Dev', $this->eight, $this->b, 1);
    $this->esha = $enrol('Esha', $this->nine, null, 1);

    $options->pick($this->aarav, $this->sanskrit);
    $options->pick($this->chirag, $this->sanskrit);
    $options->pick($this->bela, $this->french);

    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->teacher->id,
    ]);
    DB::table('subject_teachers')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'school_class_id' => $this->eight->id,
        'section_id' => $this->a->id, 'subject_id' => $this->english->id, 'staff_id' => $staff->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->principal = User::factory()->create(['name' => 'Priya Head', 'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);
    $this->guard = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'security'], ['name' => 'Security'])->id]);

    $this->pt1 = $exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-25', 'classes' => [$this->eight->id]]);
    $marks->save($this->pt1, [$this->eight->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']], null, '14');
    $exams->savePaper($this->pt1, $this->eight, $this->english, ['exam_on' => '2026-07-20']);
    $exams->publish($this->pt1);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eight->id, $this->nine->id]]);
    $marks->save($this->exam, [$this->eight->id], [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [$this->pt1->id]],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');
    // IX did not sit the periodic test.
    $marks->save($this->exam, [$this->nine->id], [
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');

    foreach ([[$this->english, '2026-09-14'], [$this->sanskrit, '2026-09-15'], [$this->french, '2026-09-15'], [$this->art, '2026-09-16']] as [$s, $on]) {
        $exams->savePaper($this->exam, $this->eight, $s, ['exam_on' => $on]);
    }
    $exams->savePaper($this->exam, $this->nine, $this->english, ['exam_on' => '2026-09-14']);
    $exams->publish($this->exam);

    $scale = app(GradeScaleService::class)->createFromTemplate('cbse-coscholastic-3');
    app(GradeScaleService::class)->setUses($scale, [], []);

    $part = fn (SchoolClass $class, string $title) => $marks->components($this->exam, $class)->firstWhere('title', $title)->id;
    $this->notebook = $part($this->eight, 'Notebook');
    $this->term = $part($this->eight, 'Term exam');
    $this->carried = $part($this->eight, 'Periodic test');
    $this->nineNotebook = $part($this->nine, 'Notebook');

    // Saves one subject's boxes in a section: [student => [part => value]].
    $this->save = fn (SchoolClass $class, ?Section $section, $subject, array $rows, ?User $who = null) => $this->entry->saveRows(
        $this->exam, $class, $section, $subject,
        collect($rows)->mapWithKeys(fn ($cells, $id) => [$id => $cells])->all(),
        $who ?? $this->principal,
    );

    $this->summary = fn (User $who) => Livewire::actingAs($who)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarksRegisterSummary::class);

    $this->log = fn (User $who, array $query = []) => Livewire::actingAs($who)
        ->withQueryParams(['exam' => $this->exam->id] + $query)
        ->test(MarksRegisterLog::class);
});

/** class code / part title / section => "3 left" | "done", from what the page was given. */
function chips($screen): array
{
    $out = [];

    foreach ($screen->viewData('visible') as $row) {
        foreach ($row['parts'] as $part) {
            foreach ($part['sections'] as $cell) {
                $out[$row['class']->code.' '.$part['title'].' '.($cell['section']?->name ?? 'whole')] = $cell['missing'] ? $cell['missing'].' left' : 'done';
            }
        }
    }

    return $out;
}

// ------------------------------------------------------------------ access

it('keeps both pages from somebody without the register', function () {
    $this->actingAs($this->guard)->get(route('exams.register.summary'))->assertForbidden();
    $this->actingAs($this->guard)->get(route('exams.register.log'))->assertForbidden();

    Livewire::actingAs($this->guard)->test(MarksRegisterSummary::class)->assertForbidden();
    Livewire::actingAs($this->guard)->test(MarksRegisterLog::class)->assertForbidden();

    $this->actingAs($this->teacher)->get(route('exams.register.summary', ['exam' => $this->exam->id]))->assertOk()->assertSee('Class VIII');
    $this->actingAs($this->principal)->get(route('exams.register.log', ['exam' => $this->exam->id]))->assertOk()->assertSee('Nothing has been entered');
});

it('carries the exam across the tab strip on both pages', function () {
    foreach ([$this->summary, $this->log] as $page) {
        $page($this->principal)
            ->assertSee('Marks register pages')
            ->assertSee(route('exams.register', ['exam' => $this->exam->id]))
            ->assertSee(route('exams.register.summary', ['exam' => $this->exam->id]))
            ->assertSee(route('exams.register.log', ['exam' => $this->exam->id]));
    }
});

// ----------------------------------------------------------------- summary

it('shows every class, part and section with how many are left', function () {
    $screen = ($this->summary)($this->principal)
        ->assertSee('Total marks')
        ->assertSee('with grades')
        ->assertSee('Whole class')
        ->assertSee('3 left')
        ->assertViewHas('complete', 0)
        ->assertViewHas('sectionsInAll', 3);

    // The part brought in from earlier tests is not typed, so not chased.
    expect(chips($screen))->toBe([
        'VIII Notebook A' => '3 left',
        'VIII Notebook B' => '1 left',
        'VIII Term exam A' => '3 left',
        'VIII Term exam B' => '1 left',
        'IX Notebook whole' => '1 left',
        'IX Term exam whole' => '1 left',
    ]);

    // VIII A's notebook, every subject each student takes.
    ($this->save)($this->eight, $this->a, $this->english, [$this->aarav->id => [$this->notebook => '8'], $this->bela->id => [$this->notebook => '9'], $this->chirag->id => [$this->notebook => 'A']]);
    ($this->save)($this->eight, $this->a, $this->sanskrit, [$this->aarav->id => [$this->notebook => '7'], $this->chirag->id => [$this->notebook => '6']]);
    ($this->save)($this->eight, $this->a, $this->french, [$this->bela->id => [$this->notebook => '10']]);
    // IX, the whole of it.
    $nine = app(MarkDistributionService::class)->components($this->exam, $this->nine);
    ($this->save)($this->nine, null, $this->english, [$this->esha->id => $nine->where('source', '!=', 'CARRIED')->mapWithKeys(fn ($p) => [$p->id => '8'])->all()]);

    $screen = ($this->summary)($this->principal)
        ->assertSee('done')
        ->assertViewHas('complete', 1);

    expect(chips($screen))->toMatchArray([
        'VIII Notebook A' => 'done',
        'VIII Notebook B' => '1 left',
        'IX Notebook whole' => 'done',
        'IX Term exam whole' => 'done',
    ]);

    // A section that is done goes straight to its page of the register.
    $screen->assertSee(route('exams.register', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'part' => $this->notebook]))
        ->assertSee(route('exams.register', ['exam' => $this->exam->id, 'class' => $this->nine->id, 'section' => 0, 'part' => $this->nineNotebook]));
});

it('opens who is left in a section, with the subjects still empty, and links to the register', function () {
    ($this->save)($this->eight, $this->a, $this->english, [$this->aarav->id => [$this->term => '60']]);
    ($this->save)($this->eight, $this->a, $this->art, [$this->bela->id => ['grade' => 'B']]);

    $screen = ($this->summary)($this->principal)
        ->call('open', $this->eight->id, $this->a->id, $this->term)
        ->assertSee('Open in register')
        ->assertSee('3 students still have a box empty.')
        ->assertSee(route('exams.register', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'part' => $this->term]));

    $left = $screen->viewData('panel')['students']
        ->mapWithKeys(fn ($row) => [$row['student']->first_name => $row['subjects']])->all();

    expect($left)->toBe([
        'Aarav' => ['Sanskrit', 'Art Education'],
        'Bela' => ['English', 'French'],
        'Chirag' => ['English', 'Sanskrit', 'Art Education'],
    ]);

    $screen->assertSee($this->aarav->admission_no)->call('close')->assertViewHas('panel', null);

    // A section this page does not show opens nothing.
    ($this->summary)($this->teacher)->call('open', $this->eight->id, $this->b->id, $this->term)->assertViewHas('panel', null);
});

it('gives a teacher only their own lists on the summary', function () {
    $screen = ($this->summary)($this->teacher)->assertDontSee('Class IX')->assertViewHas('sectionsInAll', 1);

    expect(chips($screen))->toBe([
        'VIII Notebook A' => '3 left',
        'VIII Term exam A' => '3 left',
    ]);

    // English alone is theirs: once it is in, the section is done for them.
    ($this->save)($this->eight, $this->a, $this->english, collect([$this->aarav, $this->bela, $this->chirag])
        ->mapWithKeys(fn ($s) => [$s->id => [$this->notebook => '8', $this->term => '60']])->all(), $this->teacher);

    expect(chips(($this->summary)($this->teacher)))->toBe(['VIII Notebook A' => 'done', 'VIII Term exam A' => 'done'])
        ->and(chips(($this->summary)($this->principal))['VIII Term exam A'])->toBe('3 left');

    $left = ($this->summary)($this->principal)->call('open', $this->eight->id, $this->a->id, $this->term)->viewData('panel')['students'];
    expect($left->firstWhere('student.id', $this->aarav->id)['subjects'])->toBe(['Sanskrit', 'Art Education']);
});

it('narrows the summary to one class', function () {
    $screen = ($this->summary)($this->principal)->set('classFilter', $this->nine->id);

    expect(array_keys(chips($screen)))->toBe(['IX Notebook whole', 'IX Term exam whole']);

    $screen->set('classFilter', 999)->assertSet('classFilter', null);
});

it('says so when there is no exam, or nothing of the teacher’s in it', function () {
    // A teacher named for no subject at all.
    $newcomer = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);
    ($this->summary)($newcomer)->assertSee('No subject list of yours is in Half Yearly');
    ($this->log)($newcomer)->assertSee('Nothing has been entered for Half Yearly yet')->assertViewHas('classOptions', []);

    DB::table('exam_subjects')->delete();

    Livewire::actingAs($this->principal)->test(MarksRegisterSummary::class)->assertSee('no exam this session is open for marks');
    Livewire::actingAs($this->principal)->test(MarksRegisterLog::class)->assertSee('no exam this session is open for marks');
});

// --------------------------------------------------------------------- log

it('lists every mark and grade entered, latest first, with who and when', function () {
    ($this->save)($this->eight, $this->a, $this->english, [$this->aarav->id => [$this->notebook => '8', $this->term => '60']], $this->teacher);

    $this->travelTo(Carbon::parse('2026-09-09 11:30'));
    ($this->save)($this->eight, $this->a, $this->art, [$this->aarav->id => ['grade' => 'A']]);
    ($this->save)($this->eight, $this->b, $this->english, [$this->dev->id => [$this->notebook => 'A']]);

    $this->travelTo(Carbon::parse('2026-09-10 09:15'));
    ($this->save)($this->eight, $this->a, $this->english, [$this->aarav->id => [$this->term => '64.5']], $this->principal);

    $screen = ($this->log)($this->principal)
        ->assertSee('4 entries')
        ->assertSee('Asha Rao')
        ->assertSee('09/09/2026 10:00')
        ->assertSee('10/09/2026 09:15')
        ->assertSee('VIII / A');

    $rows = collect($screen->viewData('page')->items())
        ->map(fn ($r) => [$r['subject'], $r['part'], $r['value'], $r['by'], $r['changed_at']?->format('d/m H:i')])->all();

    // `entered_by` is rewritten on every save, so a changed box names whoever
    // typed it last; the first value is in the Changes view.
    expect($rows)->toBe([
        ['English', 'Term exam', '64.5', 'Priya Head', '10/09 09:15'],
        ['Art Education', 'Grade', 'A', 'Priya Head', null],
        ['English', 'Notebook', 'AB', 'Priya Head', null],
        ['English', 'Notebook', '8', 'Asha Rao', null],
    ]);
});

it('narrows the log by class, section, part and subject', function () {
    ($this->save)($this->eight, $this->a, $this->english, [$this->aarav->id => [$this->notebook => '8', $this->term => '60']]);
    ($this->save)($this->eight, $this->a, $this->sanskrit, [$this->aarav->id => [$this->notebook => '7']]);
    ($this->save)($this->eight, $this->a, $this->art, [$this->aarav->id => ['grade' => 'A']]);
    ($this->save)($this->eight, $this->b, $this->english, [$this->dev->id => [$this->notebook => '5']]);
    ($this->save)($this->nine, null, $this->english, [$this->esha->id => [$this->nineNotebook => '9']]);

    $count = fn ($screen) => $screen->viewData('page')->total();
    $screen = ($this->log)($this->principal)->assertSee('Pick a class first');

    expect($count($screen))->toBe(6);

    $screen->set('classId', $this->nine->id);
    expect($count($screen))->toBe(1);

    $screen->set('classId', $this->eight->id)
        ->assertViewHas('sectionOptions', [$this->a->id => 'A', $this->b->id => 'B'])
        ->assertViewHas('partOptions', [$this->notebook => 'Notebook · out of 10', $this->term => 'Term exam · out of 80', MarkRegisterService::GRADES => 'Grades'])
        ->assertViewHas('subjectOptions', [$this->english->id => $this->english->fullLabel(), $this->sanskrit->id => $this->sanskrit->fullLabel(), $this->french->id => $this->french->fullLabel(), $this->art->id => $this->art->fullLabel()]);
    expect($count($screen))->toBe(5);

    $screen->set('sectionId', $this->b->id);
    expect($count($screen))->toBe(1);

    $screen->set('sectionId', null)->set('partId', $this->notebook);
    expect($count($screen))->toBe(3);

    $screen->set('partId', MarkRegisterService::GRADES);
    expect(collect($screen->viewData('page')->items())->pluck('value')->all())->toBe(['A']);

    $screen->set('partId', null)->set('subjectId', $this->sanskrit->id);
    expect($count($screen))->toBe(1);

    // A new class drops what belonged to the old one.
    $screen->set('classId', $this->nine->id)->assertSet('subjectId', null)->assertSet('sectionId', null);

    $screen->call('clearFilters')->assertSet('classId', null);
    expect($count($screen))->toBe(6);

    $screen->set('sectionId', $this->a->id)->assertSet('sectionId', null);

    ($this->log)($this->principal, ['class' => $this->eight->id, 'subject' => 424242])->assertSet('subjectId', null)->assertSet('classId', $this->eight->id);
});

it('shows a changed mark and a reopen with its reason on Changes', function () {
    ($this->save)($this->eight, $this->b, $this->english, [$this->dev->id => [$this->notebook => '8', $this->term => '60']]);
    ($this->save)($this->eight, $this->b, $this->english, [$this->dev->id => [$this->notebook => '7.5']]);
    $this->entry->submit($this->exam, $this->eight, $this->b, $this->english, $this->principal);
    $this->entry->reopen($this->exam, $this->eight, $this->b, $this->english, $this->principal, 'Recount of the notebook');

    $screen = ($this->log)($this->principal)
        ->set('view', 'changes')
        ->assertSee('3 changes')
        ->assertSee('Notebook: 8 → 7.5')
        ->assertSee('Reopened the list')
        ->assertSee('Recount of the notebook')
        ->assertSee('Submitted the list')
        ->assertSee('VIII / B')
        ->assertSee('Dev Test');

    expect(collect($screen->viewData('page')->items())->pluck('action')->all())->toBe(['REOPENED', 'SUBMITTED', 'CHANGED']);

    $screen->set('partId', null)->set('classId', $this->nine->id)->assertSee('Nothing matches these filters');

    // Asha teaches VIII A; none of this is hers.
    ($this->log)($this->teacher, ['view' => 'changes'])->assertSee('No mark in Half Yearly has been changed yet');
});

it('resets to the first page when a filter or the view changes', function () {
    $screen = ($this->log)($this->principal)->call('gotoPage', 3)->assertSet('paginators.page', 3);

    $screen->set('classId', $this->eight->id)->assertSet('paginators.page', 1);
    $screen->call('gotoPage', 2)->set('view', 'changes')->assertSet('paginators.page', 1);
    $screen->call('gotoPage', 2)->set('partId', $this->notebook)->assertSet('paginators.page', 1);
});

it('pages the log fifty at a time', function () {
    // 26 more students in VIII B, two boxes each: 52 entries, a page and two.
    $rows = [];
    foreach (range(1, 26) as $n) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Extra'.$n]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $this->b->id, 'roll_no' => $n + 1, 'status' => 'ACTIVE',
        ]);
        $rows[$student->id] = [$this->notebook => '5', $this->term => '40'];
    }
    ($this->save)($this->eight, $this->b, $this->english, $rows);

    $screen = ($this->log)($this->principal)->assertSee('52 entries');

    expect($screen->viewData('page')->count())->toBe(50);

    $screen->call('gotoPage', 2);
    expect($screen->viewData('page')->count())->toBe(2);
});

it('gives a teacher only their own lists on the log', function () {
    ($this->save)($this->eight, $this->a, $this->english, [$this->aarav->id => [$this->notebook => '8']], $this->teacher);
    ($this->save)($this->eight, $this->a, $this->sanskrit, [$this->aarav->id => [$this->notebook => '7']]);
    ($this->save)($this->eight, $this->b, $this->english, [$this->dev->id => [$this->notebook => '5']]);
    ($this->save)($this->nine, null, $this->english, [$this->esha->id => [$this->nineNotebook => '9']]);

    $screen = ($this->log)($this->teacher)
        ->assertSee('1 entry')
        ->assertViewHas('classOptions', [$this->eight->id => 'Class VIII']);

    expect(collect($screen->viewData('page')->items())->map(fn ($r) => $r['student']->first_name.' '.$r['subject'])->all())->toBe(['Aarav English']);

    $screen->set('classId', $this->eight->id)->assertViewHas('subjectOptions', [$this->english->id => $this->english->fullLabel()]);
});
