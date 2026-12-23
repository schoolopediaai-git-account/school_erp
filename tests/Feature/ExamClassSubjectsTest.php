<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\ExamList;
use App\Livewire\Exams\ExamSubjects;
use App\Livewire\Exams\MarkDistribution;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamClassSubject;
use App\Models\ExamSubject;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSubjectListService;
use App\Services\MarkDistributionService;
use App\Services\MarkRegisterService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\ExamSubjectOrder;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Exam setup in three steps (owner, 2026-12-04): a name; exams, classes and
| marks together; a class's subjects set once for every exam it sits.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $this->exams = app(ExamService::class);
    $this->lists = app(ExamSubjectListService::class);
    $this->marks = app(MarkDistributionService::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);

    foreach (['english' => 'ENG', 'maths' => 'MATH'] as $name => $code) {
        $this->{$name} = $structure->saveSubject(['code' => $code, 'name' => ucfirst($name), 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
        $structure->assignSubject($this->six, $this->{$name});
        $structure->assignSubject($this->eight, $this->{$name});
    }

    $this->one = $this->exams->saveExam(['name' => 'Term 1']);
    $this->two = $this->exams->saveExam(['name' => 'Term 2']);
    $this->exams->saveDistribution([$this->one->id, $this->two->id], [$this->six->id, $this->eight->id], [['part' => 'THEORY', 'marks' => '80'], ['part' => 'INTERNAL', 'marks' => '20']]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->codes = fn (Exam $exam, SchoolClass $class) => $this->exams->papersFor($exam, $class)->whereNotNull('paper')->map(fn ($r) => $r['subject']->code)->values()->all();

    $this->typeMark = function (Exam $exam, SchoolClass $class, $subject) {
        $student = Student::factory()->create(['school_id' => $this->school->id]);
        DB::table('exam_marks')->insert([
            'school_id' => $this->school->id, 'exam_id' => $exam->id, 'school_class_id' => $class->id,
            'subject_id' => $subject->id, 'student_id' => $student->id,
            'exam_component_id' => $this->marks->components($exam, $class)->first()->id, 'marks' => 10,
        ]);
    };
});

it('adds an exam by name only and saves marks for several exams and classes at once', function () {
    Livewire::actingAs($this->admin)->test(ExamList::class)
        ->call('compose')->set('form.name', 'Pre-Board')->call('save')->assertHasNoErrors();
    $new = Exam::where('name', 'Pre-Board')->sole();
    expect($new->classes)->toBeEmpty()->and($new->academic_session_id)->toBe($this->session->id);

    Livewire::actingAs($this->admin)->test(MarkDistribution::class)
        ->set('examIds', [(string) $new->id, (string) $this->two->id])
        ->set('classIds', [(string) $this->six->id])
        ->set('rows.0.part', 'THEORY')->set('rows.0.marks', '50')
        ->call('save')->assertHasNoErrors()
        ->assertSee('Pre-Board');

    foreach ([$new, $this->two] as $exam) {
        expect($this->marks->components($exam, $this->six)->pluck('marks')->all())->toBe([50]);
    }
    expect(DB::table('exam_classes')->where('exam_id', $new->id)->value('school_id'))->toBe($this->school->id);
});

it('saves all or nothing when one of the classes is refused', function () {
    ($this->typeMark)($this->two, $this->six, $this->english);

    expect(fn () => $this->exams->saveDistribution([$this->one->id, $this->two->id], [$this->six->id], [['part' => 'THEORY', 'marks' => '50']]))
        ->toThrow(DomainRefusal::class);
    expect($this->marks->components($this->one, $this->six))->toHaveCount(2);
});

it('sets a class’s subjects once for every exam, linked to the school and session', function () {
    // The class's first exam (Term 1) stands for the class's list.
    Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->six->id, 'exam' => $this->one->id])->test(ExamSubjects::class)
        ->assertSet('scope', 'all')
        ->assertSee('Select all subjects')
        ->call('selectAll')
        // Every exam looks the same (owner, 2026-12-14): no exam cards.
        ->assertDontSee('Same as class')
        ->set("orders.{$this->maths->id}", '1')->call('saveOrder', $this->maths->id)
        ->set("orders.{$this->english->id}", '2')->call('saveOrder', $this->english->id);

    foreach ([$this->one, $this->two] as $exam) {
        expect(($this->codes)($exam, $this->six))->toBe(['MATH', 'ENG']);
    }

    expect(ExamClassSubject::pluck('school_id')->unique()->all())->toBe([$this->school->id])
        ->and(ExamClassSubject::pluck('academic_session_id')->unique()->all())->toBe([$this->session->id]);

    // A class put into a new exam brings its subjects.
    $new = $this->exams->saveExam(['name' => 'Pre-Board', 'classes' => [$this->six->id]]);
    expect(($this->codes)($new, $this->six))->toBe(['MATH', 'ENG']);

    // Copied to another class, in the same order, in its exams too.
    $this->lists->copyTo($this->six, [$this->eight->id]);
    expect(($this->codes)($this->one, $this->eight))->toBe(['MATH', 'ENG']);
});

it('keeps an exam’s own subjects until it is put back on the class’s', function () {
    $this->lists->addAll($this->six);

    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'exam' => $this->two->id, 'for' => 'exam'])->test(ExamSubjects::class)
        ->call('toggle', $this->maths->id);
    expect(($this->codes)($this->two, $this->six))->toBe(['ENG'])
        ->and(($this->codes)($this->one, $this->six))->toHaveCount(2);

    // The class's change leaves it alone.
    $this->lists->remove($this->six, $this->english);
    expect(($this->codes)($this->two, $this->six))->toBe(['ENG'])
        ->and(($this->codes)($this->one, $this->six))->toBe(['MATH']);

    // Term 2 picked: its note offers to put it back on the class's list.
    $screen->assertSee('This exam has its own subjects')->assertSee('Use class subjects')
        // The class's first exam (Term 1) stands for the class's list.
        ->set('target', (string) $this->one->id)->assertSet('scope', 'all')
        ->assertDontSee('This exam has its own subjects')
        ->set('target', (string) $this->two->id)->call('useClassList', $this->two->id);
    expect(($this->codes)($this->two, $this->six))->toBe(['MATH']);
});

it('never takes a subject out, or copies over it, once its marks are entered', function () {
    $this->lists->addAll($this->six);
    $this->lists->addAll($this->eight);
    ($this->typeMark)($this->one, $this->six, $this->english);

    expect(fn () => $this->exams->excludePaper($this->one, $this->six, $this->english))->toThrow(DomainRefusal::class, 'Marks are already entered');
    expect(fn () => $this->exams->removeClass($this->one, $this->six))->toThrow(DomainRefusal::class);

    // From the class's list it leaves only the exams with no marks.
    $this->lists->remove($this->six, $this->english);
    expect(($this->codes)($this->one, $this->six))->toContain('ENG')
        ->and(($this->codes)($this->two, $this->six))->not->toContain('ENG');

    // Copying another class's own split leaves the marked subject as it is.
    $part = $this->marks->components($this->one, $this->eight)->first();
    $this->exams->savePaper($this->one, $this->eight, $this->english, ['marks' => [$part->id => '60']]);
    $this->exams->copyPapers($this->one, $this->eight, [$this->six->id], false);
    expect(ExamSubject::where(['exam_id' => $this->one->id, 'school_class_id' => $this->six->id, 'subject_id' => $this->english->id])->first()->marks)->toBeNull();
});

it('copies subjects without giving them the other class’s split', function () {
    $this->lists->addAll($this->eight);
    $this->marks->save($this->one, [$this->six->id], [['part' => 'THEORY', 'marks' => '70'], ['part' => 'INTERNAL', 'marks' => '30']]);
    $this->exams->copyPapers($this->one, $this->eight, [$this->six->id], false);

    expect(ExamSubject::where(['exam_id' => $this->one->id, 'school_class_id' => $this->six->id])->get()->every(fn ($p) => $p->marks === null))->toBeTrue();
});

it('takes a class out of an exam', function () {
    $this->lists->addAll($this->six);
    $this->marks->clear($this->one, $this->six);

    Livewire::actingAs($this->admin)->test(MarkDistribution::class)
        ->assertSeeHtml('remove('.$this->six->id.', '.$this->one->id.')')
        ->call('remove', $this->six->id, $this->one->id);

    expect($this->one->classes()->whereKey($this->six->id)->exists())->toBeFalse()
        ->and(($this->codes)($this->one, $this->six))->toBe([]);
});

it('shows only the subjects taught in the section picked, and empties it when the class changes', function () {
    $structure = app(AcademicStructureService::class);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $structure->assignSection($this->six, $a);
    $structure->assignSection($this->six, $b);
    // English only in section A.
    $structure->limitSubjectToSections($this->six, $this->english, [$a->id], $this->session->id);

    $names = fn ($component) => $component->viewData('rows')->map(fn ($r) => $r['subject']->code)->values()->all();

    $page = Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->six->id])->test(ExamSubjects::class);
    expect($names($page))->toBe(['ENG', 'MATH'])
        ->and($page->viewData('sectionOptions'))->toHaveKeys([$a->id, $b->id]);

    $page->set('sectionId', $b->id);
    expect($names($page))->toBe(['MATH']);

    $page->set('sectionId', $a->id);
    expect($names($page))->toBe(['ENG', 'MATH']);

    $page->set('classId', $this->eight->id)->assertSet('sectionId', null);
});

it('offers Stream only where the class has streams, and shows the core subjects plus the ones the stream chose', function () {
    $science = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'SCI_ES', 'name' => 'Science']);
    $commerce = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'COM_ES', 'name' => 'Commerce']);
    app(LookupCatalogue::class)->forget();
    $options = app(StudentSubjectService::class);
    // Maths is optional in VI; English is everybody's.
    $options->setOptional($this->six, $this->maths, true);

    $enrol = function (?Lookup $stream) {
        $student = Student::factory()->create(['school_id' => $this->school->id]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->six->id, 'roll_no' => 1, 'status' => 'ACTIVE', 'stream_id' => $stream?->id,
        ]);

        return $student;
    };

    $names = fn ($component) => $component->viewData('rows')->map(fn ($r) => $r['subject']->code)->values()->all();

    // No streams yet: no Stream dropdown.
    $page = Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->six->id])->test(ExamSubjects::class)
        ->assertViewHas('streams', [])
        ->assertDontSee('All streams');

    $options->pick($enrol($science), $this->maths);
    $enrol($commerce);

    $page->set('classId', $this->eight->id)->set('classId', $this->six->id)
        ->assertViewHas('streams', [$commerce->id => 'Commerce', $science->id => 'Science'])
        ->assertSee('All streams');
    expect($names($page))->toBe(['ENG', 'MATH']);

    $page->set('streamId', $science->id);
    expect($names($page))->toBe(['ENG', 'MATH']);

    $page->set('streamId', $commerce->id);
    expect($names($page))->toBe(['ENG']);

    // Another class empties the stream.
    $page->set('classId', $this->eight->id)->assertSet('streamId', null);
});

it('shows the register’s subjects as Exam subjects shows the exam: the class list, or the exam’s own', function () {
    $hindi = app(AcademicStructureService::class)->saveSubject(['code' => 'HIN', 'name' => 'Hindi', 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    app(AcademicStructureService::class)->assignSubject($this->eight, $hindi);

    $this->lists->add($this->eight, $this->maths);
    $this->lists->add($this->eight, $this->english);
    $this->lists->order($this->eight, $this->english, '1');
    $this->lists->order($this->eight, $this->maths, '2');

    // Term 2 keeps its own papers: Hindi too, Maths first. (Term 1, the
    // class's first exam, is the class list on Exam subjects.)
    $this->lists->forExamOnly($this->two, $this->eight, function () use ($hindi) {
        $this->exams->includePaper($this->two, $this->eight, $hindi);
        $this->exams->orderPaper($this->two, $this->eight, $this->maths, '1');
        $this->exams->orderPaper($this->two, $this->eight, $this->english, '2');
    });

    $codes = fn (Exam $exam) => app(MarkRegisterService::class)->subjects($exam, $this->eight, $this->admin)->pluck('code')->all();
    $page = fn (Exam $exam) => Livewire::actingAs($this->admin)->test(ExamSubjects::class)
        ->set('classId', $this->eight->id)->set('target', (string) $exam->id)
        ->viewData('rows')->filter(fn ($r) => $r['paper'])->map(fn ($r) => $r['subject']->code)->values()->all();

    // Term 2 keeps its own: Maths first, Hindi too - as its Exam subjects page.
    expect($codes($this->two))->toBe(['MATH', 'ENG', 'HIN'])
        ->and($page($this->two))->toBe(['MATH', 'ENG', 'HIN'])
        // Term 1 follows the class list - on Exam subjects it is the class
        // list itself: the ticked rows, in their order numbers.
        ->and($codes($this->one))->toBe(['ENG', 'MATH'])
        ->and(collect(Livewire::actingAs($this->admin)->test(ExamSubjects::class)
            ->set('classId', $this->eight->id)->set('target', (string) $this->one->id)
            ->assertSet('scope', 'all')->get('orders'))->sort()->keys()
            ->map(fn ($id) => Subject::find($id)->code)->all())->toBe(['ENG', 'MATH']);

    $places = app(ExamSubjectOrder::class)->places($this->eight->id, $this->session->id);
    expect($places)->toBe([$this->english->id => 1, $this->maths->id => 2]);
});

it('saves the order rows are dragged into, for the class list or one exam', function () {
    $hindi = app(AcademicStructureService::class)->saveSubject(['code' => 'HIN', 'name' => 'Hindi', 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    app(AcademicStructureService::class)->assignSubject($this->eight, $hindi);
    foreach ([$this->english, $this->maths, $hindi] as $s) {
        $this->lists->add($this->eight, $s);
    }

    $listed = fn () => $this->lists->rows($this->eight)->whereNotNull('entry')->map(fn ($r) => $r['subject']->code.':'.$r['entry']->sort_order)->all();

    // The class list (its first exam, Term 1): Hindi dragged to the top; Term 2 follows the list.
    Livewire::actingAs($this->admin)->test(ExamSubjects::class)
        ->set('classId', $this->eight->id)->set('target', (string) $this->one->id)
        ->call('reorder', [$hindi->id, $this->english->id, $this->maths->id])->assertDispatched('toast', message: 'Order saved.')
        ->assertHasNoErrors();
    expect($listed())->toBe(['HIN:1', 'ENG:2', 'MATH:3'])
        ->and(($this->codes)($this->two, $this->eight))->toBe(['HIN', 'ENG', 'MATH']);

    // Only the rows shown move: Maths before English, Hindi stays first.
    $this->lists->reorder($this->eight, [$this->maths->id, $this->english->id]);
    expect($listed())->toBe(['HIN:1', 'MATH:2', 'ENG:3']);

    // One other exam: its own order, the class list untouched.
    Livewire::actingAs($this->admin)->test(ExamSubjects::class)
        ->set('classId', $this->eight->id)->set('target', (string) $this->two->id)
        ->call('reorder', [$this->english->id, $this->maths->id, $hindi->id]);
    expect(($this->codes)($this->two, $this->eight))->toBe(['ENG', 'MATH', 'HIN'])
        ->and($this->lists->isOwn($this->two, $this->eight))->toBeTrue()
        ->and($listed())->toBe(['HIN:1', 'MATH:2', 'ENG:3']);
});

it('offers in Subjects for only the exams the class sits, none picked, and no All exams', function () {
    $nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $pre = $this->exams->saveExam(['name' => 'Pre-Board']);
    $this->exams->saveDistribution([$pre->id], [$nine->id], [['part' => 'THEORY', 'marks' => '100']]);

    // Owner, 2026-12-14: no "All exams"; the exams in the order they were
    // added, none picked ("Select exam") until one is chosen. The first
    // one's subjects are the class's.
    Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->six->id])->test(ExamSubjects::class)
        ->assertViewHas('exams', fn ($exams) => $exams->pluck('name')->all() === ['Term 1', 'Term 2'])
        ->assertViewHas('classes', fn ($classes) => $classes->contains('id', $nine->id))
        ->assertSet('target', '')
        ->assertSee('Select an exam above to see its subjects.')
        ->assertDontSee('All exams')
        ->set('target', (string) $this->one->id)
        ->assertSet('scope', 'all')
        ->set('target', (string) $this->two->id)
        ->assertSet('scope', 'exam')
        // A new class: only Pre-Board is offered, and nothing is picked.
        ->set('classId', $nine->id)
        ->assertSet('target', '')
        ->assertViewHas('exams', fn ($exams) => $exams->pluck('name')->all() === ['Pre-Board'])
        // "Select exam" (blank) shows nothing until an exam is picked.
        ->set('target', '')
        ->assertSee('Select an exam above to see its subjects.')
        ->assertSet('target', '');
});

it('shows nothing until a class is picked', function () {
    Livewire::actingAs($this->admin)->test(ExamSubjects::class)
        ->assertSet('classId', null)
        ->assertSee('Choose a class above to see its subjects.');
});

it('shows the first exam like any other while it keeps its own subjects', function () {
    $this->lists->addAll($this->six);
    // Term 1, the class's first exam, keeps its own list (left from before).
    $this->lists->forExamOnly($this->one, $this->six, fn () => $this->exams->excludePaper($this->one, $this->six, $this->maths));

    Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->six->id, 'exam' => $this->one->id])->test(ExamSubjects::class)
        ->assertSet('scope', 'exam')
        ->assertSee('This exam has its own subjects')
        // The app's own box, not the browser's.
        ->call('askClassList', $this->one->id)
        ->assertSee('Use class subjects?')
        ->call('useClassList', $this->one->id)
        ->assertSet('classListExamId', null)
        ->assertSet('scope', 'all')
        ->assertDontSee('This exam has its own subjects');

    expect(($this->codes)($this->one, $this->six))->toHaveCount(2);
});
