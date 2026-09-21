<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\Attendance as ExamAttendanceScreen;
use App\Livewire\Exams\MarksEntry;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttendance;
use App\Models\ExamGrade;
use App\Models\ExamMark;
use App\Models\ExamMarkChange;
use App\Models\ExamMarkSheet;
use App\Models\ExamSubject;
use App\Models\GradeScale;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamAttendanceService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Marks entry (M11-06, M11-07).
|
| Class VIII, sections A (Aarav 1, Bela 2, Chirag 3) and B (Dev 1). English for
| everyone; Sanskrit or French as a choice - Aarav and Chirag took Sanskrit,
| Bela French, Dev nothing yet; Art is graded.
|
| Periodic Tests 1 and 2 are one paper out of 40. The Half Yearly is
| Periodic test 10 (from both tests, averaged) + Notebook 10 + Term exam 80.
| Asha teaches English in VIII A only.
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
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->sanskrit = $subject(['code' => 'SANS', 'name' => 'Sanskrit', 'type' => 'THEORY']);
    $this->french = $subject(['code' => 'FR', 'name' => 'French', 'type' => 'THEORY']);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->english, $this->sanskrit, $this->french, $this->art] as $s) {
        $structure->assignSubject($this->eight, $s);
    }

    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->sanskrit, true, 'Third language');
    $options->setOptional($this->eight, $this->french, true, 'Third language');

    $enrol = function (string $name, Section $section, int $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->a, 1);
    $this->bela = $enrol('Bela', $this->a, 2);
    $this->chirag = $enrol('Chirag', $this->a, 3);
    $this->dev = $enrol('Dev', $this->b, 1);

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

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    $test = function (string $name, string $from, array $papers) use ($exams, $marks) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => $from, 'ends_on' => Carbon::parse($from)->addDays(5)->toDateString(), 'classes' => [$this->eight->id]]);
        $marks->save($exam, [$this->eight->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']]);
        foreach ($papers as [$subject, $on]) {
            $exams->savePaper($exam, $this->eight, $subject, ['exam_on' => $on]);
        }

        return $exams->publish($exam);
    };

    $this->pt1 = $test('Periodic Test 1', '2026-07-20', [[$this->english, '2026-07-20'], [$this->sanskrit, '2026-07-21']]);
    $this->pt2 = $test('Periodic Test 2', '2026-08-17', [[$this->english, '2026-08-17']]);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eight->id]]);
    $marks->save($this->exam, [$this->eight->id], [
        ['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [$this->pt1->id, $this->pt2->id]],
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '10'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ]);

    foreach ([[$this->english, '2026-09-14'], [$this->sanskrit, '2026-09-15'], [$this->french, '2026-09-15'], [$this->art, '2026-09-16']] as [$s, $on]) {
        $exams->savePaper($this->exam, $this->eight, $s, ['exam_on' => $on]);
    }

    $exams->publish($this->exam);

    $part = fn (Exam $exam, string $title) => $marks->components($exam, $this->eight)->firstWhere('title', $title)->id;
    $this->notebook = $part($this->exam, 'Notebook');
    $this->term = $part($this->exam, 'Term exam');
    $this->carried = $part($this->exam, 'Periodic test');
    $this->pt1Paper = $part($this->pt1, 'Test paper');
    $this->pt2Paper = $part($this->pt2, 'Test paper');
});

// ------------------------------------------------------------ the lists

it('gives a teacher only the lists they teach, and a principal every list', function () {
    $mine = $this->entry->sheets($this->exam, $this->teacher);

    expect($mine)->toHaveCount(1)
        ->and($mine->first()['subject']->code)->toBe('ENG')
        ->and($mine->first()['section']->name)->toBe('A')
        ->and($mine->first()['students'])->toBe(3);

    $all = $this->entry->sheets($this->exam, $this->principal)
        ->map(fn ($s) => $s['subject']->code.' '.$s['section']->name)->all();

    // Art is graded - its list takes grades; nobody in B took Sanskrit or French.
    expect($all)->toBe(['ENG A', 'ENG B', 'SANS A', 'FR A', 'ART A', 'ART B']);
});

it('narrows the lists by class and section', function () {
    $visible = fn ($screen) => $screen->viewData('visible')->map(fn ($s) => $s['subject']->code.' '.$s['section']->name)->all();

    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarksEntry::class)
        ->assertViewHas('sectionOptions', ['A' => 'Section A', 'B' => 'Section B'])
        ->assertSee('All sections');

    $screen->set('sectionFilter', 'B');
    expect($visible($screen))->toBe(['ENG B', 'ART B']);

    $screen->set('classFilter', (string) $this->eight->id)
        ->assertSet('sectionFilter', '')
        ->set('sectionFilter', 'A');
    expect($visible($screen))->toBe(['ENG A', 'SANS A', 'FR A', 'ART A']);

    $screen->call('clearFilters')->assertSet('sectionFilter', '')->assertSet('classFilter', '');
    expect($visible($screen))->toHaveCount(6);
});

it('lists only the students who chose an optional subject', function () {
    $sheet = $this->entry->sheet($this->exam, $this->eight, $this->a, $this->sanskrit, $this->principal);

    expect($sheet['rows']->map(fn ($r) => $r['student']->first_name)->all())->toBe(['Aarav', 'Chirag']);
});

it('keeps a teacher out of a list they do not teach', function () {
    expect(fn () => $this->entry->saveRows($this->exam, $this->eight, $this->b, $this->english, [$this->dev->id => [$this->term => '50']], $this->teacher))
        ->toThrow(AuthorizationException::class);
});

it('opens no list for a draft exam or a graded subject', function () {
    app(ExamService::class)->unpublish($this->exam);

    expect(fn () => $this->entry->sheet($this->exam->fresh(), $this->eight, $this->a, $this->english, $this->principal))
        ->toThrow(DomainRefusal::class, 'once its date sheet is out');

    expect(fn () => $this->entry->sheet($this->pt1, $this->eight, $this->a, $this->art, $this->principal))
        ->toThrow(DomainRefusal::class, 'not in Periodic Test 1');
});

// ------------------------------------------------------------ the boxes

it('saves marks, half marks and absent, and refuses a row that does not fit', function () {
    $result = $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, [
        $this->aarav->id => [$this->notebook => '9.5', $this->term => '72'],
        $this->bela->id => [$this->notebook => 'a', $this->term => 'ab'],
        $this->chirag->id => [$this->notebook => '11', $this->term => '7x'],
    ], $this->teacher);

    expect($result['saved'][$this->aarav->id]['total'])->toBe(81.5)
        ->and($result['saved'][$this->aarav->id]['complete'])->toBeTrue()
        ->and($result['saved'][$this->bela->id]['absent'])->toBeTrue()
        ->and($result['errors'][$this->chirag->id][$this->notebook])->toContain('out of 10')
        ->and($result['errors'][$this->chirag->id][$this->term])->toContain('32.5')
        // Nothing from Chirag's row is kept.
        ->and(ExamMark::query()->where('student_id', $this->chirag->id)->count())->toBe(0)
        ->and(ExamMark::query()->where('is_absent', true)->count())->toBe(2);
});

it('clears a box that is emptied', function () {
    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, [$this->aarav->id => [$this->notebook => '8']], $this->teacher);
    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, [$this->aarav->id => [$this->notebook => '']], $this->teacher);

    expect(ExamMark::query()->count())->toBe(0);
});

it('holds a subject to its own marks', function () {
    // English's term paper is out of 70 in this exam.
    app(ExamService::class)->savePaper($this->exam, $this->eight, $this->english, ['marks' => [$this->term => '70'], 'exam_on' => '2026-09-14']);

    $result = $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, [$this->aarav->id => [$this->term => '75']], $this->teacher);

    expect($result['errors'][$this->aarav->id][$this->term])->toContain('out of 70')
        ->and($this->entry->sheet($this->exam, $this->eight, $this->a, $this->english, $this->teacher)['total'])->toBe(90);
});

it('works the periodic test out from the tests it comes from', function () {
    $this->entry->saveRows($this->pt1, $this->eight, $this->a, $this->english, [
        $this->aarav->id => [$this->pt1Paper => '30'],
        $this->bela->id => [$this->pt1Paper => 'A'],
    ], $this->principal);

    $this->entry->saveRows($this->pt2, $this->eight, $this->a, $this->english, [
        $this->aarav->id => [$this->pt2Paper => '40'],
        $this->bela->id => [$this->pt2Paper => '20'],
    ], $this->principal);

    $rows = $this->entry->sheet($this->exam, $this->eight, $this->a, $this->english, $this->teacher)['rows']
        ->keyBy(fn ($r) => $r['student']->first_name);

    // Aarav: 30/40 and 40/40 average 87.5% of 10. Bela: absent counts as nothing.
    expect($rows['Aarav']['carried'][$this->carried])->toBe(8.75)
        ->and($rows['Bela']['carried'][$this->carried])->toBe(2.5)
        // Chirag sat neither: nothing to bring in yet.
        ->and($rows['Chirag']['carried'][$this->carried])->toBeNull();
});

// ---------------------------------------------------------------- grades

it('asks for a grade scale before a graded subject takes grades', function () {
    expect(fn () => $this->entry->sheet($this->exam, $this->eight, $this->a, $this->art, $this->principal))
        ->toThrow(DomainRefusal::class, 'no grade scale applies');
});

it('takes a grade or AB for a graded subject, locks its scale version, and submits', function () {
    $scale = app(GradeScaleService::class)->createFromTemplate('cbse-coscholastic-3');
    app(GradeScaleService::class)->setUses($scale, [], []);

    $sheet = $this->entry->sheet($this->exam, $this->eight, $this->a, $this->art, $this->principal);
    expect($sheet['graded'])->toBeTrue()
        ->and($sheet['bands']->pluck('grade')->all())->toBe(['A', 'B', 'C']);

    $result = $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->art, [
        $this->aarav->id => ['grade' => 'a'],
        $this->bela->id => ['grade' => 'ab'],
        $this->chirag->id => ['grade' => 'Z'],
    ], $this->principal);

    expect($result['errors'][$this->chirag->id]['grade'])->toContain('A, B, C')
        ->and($result['saved'][$this->aarav->id]['grade'])->toBe('A')
        ->and($result['saved'][$this->aarav->id]['remark'])->toBe('Outstanding')
        ->and($result['saved'][$this->bela->id]['absent'])->toBeTrue()
        ->and($scale->versions()->first()->isLocked())->toBeTrue();

    expect(fn () => $this->entry->submit($this->exam, $this->eight, $this->a, $this->art, $this->principal))
        ->toThrow(DomainRefusal::class, '1 student still has no grade');

    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->art, [$this->chirag->id => ['grade' => 'C']], $this->principal);

    expect($this->entry->submit($this->exam, $this->eight, $this->a, $this->art, $this->principal)->isSubmitted())->toBeTrue()
        ->and($this->entry->sheets($this->exam, $this->principal)->firstWhere('key', MarkEntryService::key($this->eight->id, $this->a->id, $this->art->id))['status'])->toBe('SUBMITTED')
        ->and(ExamGrade::query()->count())->toBe(3);

    // Cleared again once reopened.
    $this->entry->reopen($this->exam, $this->eight, $this->a, $this->art, $this->principal, 'Wrong grade');
    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->art, [$this->chirag->id => ['grade' => '']], $this->principal);
    expect(ExamGrade::query()->count())->toBe(2);
});

it('shows the grade a total reaches for marks shown as a grade', function () {
    app(GradeScaleService::class)->createFromTemplate('percentage-five');
    app(AcademicStructureService::class)->setResultAs($this->english, 'MARKS_TO_GRADE');

    // 8 + 60 of 100, with nothing brought in yet: 68% is B.
    $result = $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english->fresh(), [
        $this->aarav->id => [$this->notebook => '8', $this->term => '60'],
        $this->bela->id => [$this->notebook => '8'],
    ], $this->principal);

    expect($result['saved'][$this->aarav->id]['grade'])->toBe('B')
        ->and($result['saved'][$this->bela->id]['grade'])->toBeNull();

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'subject' => $this->english->id])
        ->test(MarksEntry::class)
        ->assertSee('from the total')
        ->assertSee('Excellent');
});

it('opens a graded list on screen', function () {
    app(GradeScaleService::class)->createFromTemplate('cbse-coscholastic-3');
    app(GradeScaleService::class)->setUses(GradeScale::sole(), [], []);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'subject' => $this->art->id])
        ->test(MarksEntry::class)
        ->assertSee('Type the grade')
        ->assertSee('Submit grades')
        ->assertSee('Outstanding');
});

// ----------------------------------------------------------- submitting

it('submits a finished list, locks it, and reopens it', function () {
    $fill = fn (array $who) => $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english,
        collect($who)->mapWithKeys(fn ($s) => [$s->id => [$this->notebook => '8', $this->term => '60']])->all(), $this->teacher);

    $fill([$this->aarav, $this->bela]);

    expect(fn () => $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->teacher))
        ->toThrow(DomainRefusal::class, '1 student still has marks missing');

    $fill([$this->chirag]);
    $record = $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->teacher);

    expect($record->isSubmitted())->toBeTrue()
        ->and($this->entry->sheets($this->exam, $this->teacher)->first()['status'])->toBe('SUBMITTED');

    expect(fn () => $fill([$this->aarav]))->toThrow(DomainRefusal::class, 'were submitted by Asha Rao');

    $this->entry->reopen($this->exam, $this->eight, $this->a, $this->english, $this->principal, 'Aarav re-checked');
    $fill([$this->aarav]);

    expect(ExamMarkSheet::query()->first()->status)->toBe('DRAFT');
});

// ------------------------------------------------------------ change log

it('logs a mark changed or cleared after it had a value, and every submit and reopen', function () {
    $save = fn (array $cells, $who = null) => $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english,
        [$this->aarav->id => $cells], $who ?? $this->teacher);

    // A first entry is not a change.
    $save([$this->notebook => '8', $this->term => '60']);
    expect(ExamMarkChange::query()->count())->toBe(0);

    // The same value again is not one either.
    $save([$this->notebook => '8']);
    $save([$this->notebook => '7.5', $this->term => 'A']);
    $save([$this->notebook => '']);

    $log = $this->entry->changes($this->exam, $this->eight, $this->a, $this->english);

    expect($log->map(fn ($c) => [$c->action, $c->old_value, $c->new_value])->all())->toBe([
        ['CLEARED', '7.5', null],
        ['CHANGED', '60', 'AB'],
        ['CHANGED', '8', '7.5'],
    ])->and($log->first()->user->is($this->teacher))->toBeTrue()
        ->and($log->last()->description())->toBe('Notebook: 8 → 7.5');

    $save([$this->notebook => '8']);
    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, [
        $this->bela->id => [$this->notebook => '8', $this->term => '60'],
        $this->chirag->id => [$this->notebook => '8', $this->term => '60'],
    ], $this->teacher);
    $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->teacher);

    expect(fn () => $this->entry->reopen($this->exam, $this->eight, $this->a, $this->english, $this->principal, '  '))
        ->toThrow(DomainRefusal::class, 'Say why');

    $this->entry->reopen($this->exam, $this->eight, $this->a, $this->english, $this->principal, 'Recount of the term paper');
    $save([$this->term => '64'], $this->principal);

    $log = $this->entry->changes($this->exam, $this->eight, $this->a, $this->english);

    expect($log->take(3)->map(fn ($c) => [$c->action, $c->note, $c->new_value])->all())->toBe([
        ['CHANGED', null, '64'],
        ['REOPENED', 'Recount of the term paper', null],
        ['SUBMITTED', null, null],
    ]);
});

it('logs a grade changed after it was given', function () {
    app(GradeScaleService::class)->createFromTemplate('cbse-coscholastic-3');
    app(GradeScaleService::class)->setUses(GradeScale::sole(), [], []);

    $save = fn (string $grade) => $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->art,
        [$this->aarav->id => ['grade' => $grade]], $this->principal);

    $save('A');
    $save('b');
    $save('AB');

    expect($this->entry->changes($this->exam, $this->eight, $this->a, $this->art)
        ->map(fn ($c) => $c->description())->all())->toBe(['Grade: B → AB', 'Grade: A → B']);
});

it('asks for a reason before reopening on screen, and shows the log', function () {
    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, collect([$this->aarav, $this->bela, $this->chirag])
        ->mapWithKeys(fn ($s) => [$s->id => [$this->notebook => '8', $this->term => '60']])->all(), $this->teacher);
    $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->teacher);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'subject' => $this->english->id])
        ->test(MarksEntry::class)
        ->assertSee('Why reopen?')
        ->assertSee('Submitted the list')
        ->call('reopen')
        ->assertHasErrors('reopenReason')
        ->set('reopenReason', 'Parent query')
        ->call('reopen')
        ->assertHasNoErrors()
        ->assertSee('Reopened the list')
        ->assertSee('Parent query');

    expect(ExamMarkSheet::query()->first()->status)->toBe('DRAFT');
});

it('closes a whole exam once every list is in, and opens it again with a reason', function () {
    expect(fn () => $this->entry->close($this->exam, $this->principal))
        ->toThrow(DomainRefusal::class, '6 subject lists are not submitted yet');

    // English A is complete and submitted; the other lists are not.
    $this->entry->saveRows($this->exam, $this->eight, $this->a, $this->english, collect([$this->aarav, $this->bela, $this->chirag])
        ->mapWithKeys(fn ($s) => [$s->id => [$this->notebook => '8', $this->term => '60']])->all(), $this->principal);
    $this->entry->submit($this->exam, $this->eight, $this->a, $this->english, $this->principal);

    expect(fn () => $this->entry->close($this->exam, $this->principal))
        ->toThrow(DomainRefusal::class, 'subject lists are not submitted yet');

    // Hand in every other list.
    foreach ($this->entry->sheets($this->exam, $this->principal) as $sheet) {
        if ($sheet['status'] === 'SUBMITTED' || $sheet['subject']->isGraded()) {
            continue;
        }
        $data = $this->entry->sheet($this->exam, $sheet['class'], $sheet['section'], $sheet['subject'], $this->principal);
        $this->entry->saveRows($this->exam, $sheet['class'], $sheet['section'], $sheet['subject'],
            $data['rows']->mapWithKeys(fn ($r) => [$r['student']->id => collect($data['entry'])->mapWithKeys(fn ($p) => [$p->id => 'A'])->all()])->all(),
            $this->principal);
        $this->entry->submit($this->exam, $sheet['class'], $sheet['section'], $sheet['subject'], $this->principal);
    }

    // Art is graded and needs a scale before its lists can be handed in.
    $scale = app(GradeScaleService::class)->createFromTemplate('cbse-coscholastic-3');
    app(GradeScaleService::class)->setUses($scale, [], []);
    foreach ([[$this->a, [$this->aarav, $this->bela, $this->chirag]], [$this->b, [$this->dev]]] as [$section, $who]) {
        $this->entry->saveRows($this->exam, $this->eight, $section, $this->art, collect($who)->mapWithKeys(fn ($s) => [$s->id => ['grade' => 'B']])->all(), $this->principal);
        $this->entry->submit($this->exam, $this->eight, $section, $this->art, $this->principal);
    }

    expect($this->entry->close($this->exam, $this->principal))->toBe(6)
        ->and($this->exam->fresh()->marksClosed())->toBeTrue();

    $exam = $this->exam->fresh();

    expect(fn () => $this->entry->reopen($exam, $this->eight, $this->a, $this->english, $this->principal, 'Late correction'))
        ->toThrow(DomainRefusal::class, 'is closed');

    expect(fn () => $this->entry->open($exam, $this->principal, ''))->toThrow(DomainRefusal::class, 'Say why');

    $this->entry->open($exam, $this->principal, 'Board asked for a recheck');
    $exam->refresh();

    expect($exam->marksClosed())->toBeFalse()
        ->and($this->entry->changes($exam, $this->eight, $this->a, $this->english)->take(2)->map(fn ($c) => [$c->action, $c->note])->all())
        ->toBe([['OPENED', 'Board asked for a recheck'], ['CLOSED', null]]);

    // Open again, a list can be reopened as before.
    $this->entry->reopen($exam, $this->eight, $this->a, $this->english, $this->principal, 'Late correction');
    expect(ExamMarkSheet::query()->where('subject_id', $this->english->id)->where('section_id', $this->a->id)->value('status'))->toBe('DRAFT');
});

it('closes marks entry from the screen, and keeps it from a teacher', function () {
    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarksEntry::class)
        ->assertSee('Once every list is submitted')
        ->call('closeExam')
        ->assertSee('Marks entry'); // refused: nothing submitted - a toast, nothing closed

    expect($this->exam->fresh()->marksClosed())->toBeFalse();

    $this->exam->update(['marks_closed_at' => now(), 'marks_closed_by' => $this->principal->id]);

    Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarksEntry::class)
        ->assertSee('Nothing in it can change')
        ->call('openExam')
        ->assertHasErrors('openReason')
        ->set('openReason', 'Recheck')
        ->call('openExam')
        ->assertHasNoErrors();

    expect($this->exam->fresh()->marksClosed())->toBeFalse();

    Livewire::actingAs($this->teacher)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(MarksEntry::class)
        ->call('closeExam')
        ->assertForbidden();
});

// ------------------------------------------------------- exam attendance

it('takes attendance for a paper on its day, and flags the absent on marks entry', function () {
    $attendance = app(ExamAttendanceService::class);
    $paper = ExamSubject::query()->where(['exam_id' => $this->exam->id, 'subject_id' => $this->english->id])->sole();

    // 9 September: the paper is on the 14th.
    expect(fn () => $attendance->save($paper, $this->a, [$this->bela->id], [], $this->principal))
        ->toThrow(DomainRefusal::class, 'Attendance is taken on the day');

    $this->travelTo(Carbon::parse('2026-09-14 11:00'));

    expect($attendance->days($this->exam)->all())->toBe(['2026-09-14', '2026-09-15', '2026-09-16'])
        ->and($attendance->sheets($this->exam, '2026-09-14')->map(fn ($s) => $s['paper']->subject->code.' '.$s['section']->name.' '.$s['students'])->all())
        ->toBe(['ENG A 3', 'ENG B 1']);

    expect(fn () => $attendance->save($paper, $this->a, [$this->dev->id], [], $this->principal))
        ->toThrow(DomainRefusal::class, 'not on this list');

    $attendance->save($paper, $this->a, [$this->bela->id], [$this->bela->id => 'Fever'], $this->principal);

    $sheets = $attendance->sheets($this->exam, '2026-09-14');
    expect($sheets->first()['taken'])->toBeTrue()
        ->and($sheets->first()['absent'])->toBe(1)
        ->and(ExamAttendance::query()->count())->toBe(3)
        ->and(ExamAttendance::query()->where('student_id', $this->bela->id)->value('remark'))->toBe('Fever');

    $sheet = $this->entry->sheet($this->exam, $this->eight, $this->a, $this->english, $this->teacher);
    expect($sheet['missed'])->toBe([$this->bela->id])
        // The term paper is sat in the hall; the notebook is not.
        ->and($sheet['sat'])->toBe([$this->term]);

    // Marked again: Bela came after all.
    $attendance->save($paper, $this->a, [], [], $this->principal);
    expect($this->entry->sheet($this->exam, $this->eight, $this->a, $this->english, $this->teacher)['missed'])->toBe([]);
});

it('takes exam attendance on screen', function () {
    $this->travelTo(Carbon::parse('2026-09-15 09:00'));
    $paper = ExamSubject::query()->where(['exam_id' => $this->exam->id, 'subject_id' => $this->sanskrit->id])->sole();

    $screen = Livewire::actingAs($this->teacher)
        ->withQueryParams(['exam' => $this->exam->id])
        ->test(ExamAttendanceScreen::class)
        ->assertSet('day', '2026-09-15')
        ->assertSee('Sanskrit')
        ->assertSee('Not taken')
        ->call('open', $paper->id, $this->a->id)
        ->assertSee('Aarav')
        ->assertDontSee('Bela') // took French
        ->set('absent.'.$this->chirag->id, true)
        ->set('remarks.'.$this->chirag->id, 'Wedding')
        ->call('save')
        ->assertSet('paperId', null)
        ->assertSee('Taken');

    expect(ExamAttendance::query()->where('is_present', false)->pluck('student_id')->all())->toBe([$this->chirag->id]);

    $this->actingAs($this->teacher)->get('/exams/attendance')->assertOk();
});

// -------------------------------------------------------------- screens

it('opens Marks entry for a teacher and saves a row from the grid', function () {
    $this->actingAs($this->teacher)->get('/exams/entry')->assertOk()->assertSee('English');

    $screen = Livewire::actingAs($this->teacher)
        ->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'subject' => $this->english->id])
        ->test(MarksEntry::class)
        ->assertSee('Aarav')
        ->assertSee('Fill empty boxes with');

    $result = $screen->instance()->saveRows([
        $this->aarav->id => [$this->notebook => '7', $this->term => '65.5'],
        $this->bela->id => [$this->notebook => '12'],
    ], app(MarkEntryService::class));

    expect($result['ok'])->toBeTrue()
        ->and($result['saved'][$this->aarav->id]['total'])->toBe('72.5')
        ->and($result['errors'][$this->bela->id][$this->notebook])->toContain('out of 10');

    $screen->call('submit');
    expect(ExamMarkSheet::query()->where('status', 'SUBMITTED')->exists())->toBeFalse();
});

it('lets a teacher list, read, save and submit over the API', function () {
    Sanctum::actingAs($this->teacher, ['exam.marks.enter']);

    $this->getJson("/api/v1/marks/sheets?exam={$this->exam->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subject.code', 'ENG')
        ->assertJsonPath('data.0.status', 'NOT_STARTED');

    $this->getJson("/api/v1/marks/sheet?exam={$this->exam->id}&class=VIII&section=A&subject=ENG")
        ->assertOk()
        ->assertJsonPath('data.out_of', 100)
        ->assertJsonPath('data.parts.2.typed', false)
        ->assertJsonCount(3, 'data.rows');

    $query = ['exam' => $this->exam->id, 'class' => 'VIII', 'section' => 'A', 'subject' => 'ENG'];

    $this->postJson('/api/v1/marks/sheet', $query + ['rows' => [
        $this->aarav->id => [$this->notebook => '9', $this->term => '70'],
        $this->bela->id => [$this->notebook => '99'],
    ]])
        ->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal')
        ->assertJsonPath('data.saved.0.total', 79)
        ->assertJsonStructure(['errors' => ["rows.{$this->bela->id}.{$this->notebook}"]]);

    $this->postJson('/api/v1/marks/sheet/submit', $query)->assertStatus(422)->assertJsonPath('code', 'domain_refusal');

    // Not their list.
    $this->getJson("/api/v1/marks/sheet?exam={$this->exam->id}&class=VIII&section=B&subject=ENG")->assertForbidden();
});
