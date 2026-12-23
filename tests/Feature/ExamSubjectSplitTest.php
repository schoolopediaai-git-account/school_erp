<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\ExamSubjects;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\ExamComponent;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSubjectListService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\MarkRegisterService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| A subject's own marks split in an exam (Exam subjects -> Marks split): IX's
| "All" is PT 5 + SE 15 + Annual exam 80 for every subject, but IT is Theory
| 50 + Practical 50. Theory and Practical become parts of IX's split worth 0
| - only IT has them - so English is marked exactly as before.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $this->exams = app(ExamService::class);
    $this->marks = app(MarkDistributionService::class);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'IX', 'sequence' => 90]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $structure->assignSection($this->nine, $this->a);

    $subject = fn (string $code, string $name) => $structure->saveSubject(['code' => $code, 'name' => $name, 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'type' => 'BOTH']);
    $this->english = $subject('ENG', 'English');
    $this->it = $subject('IT', 'Information Technology');
    $structure->assignSubject($this->nine, $this->english);
    $structure->assignSubject($this->nine, $this->it);

    $this->exam = $this->exams->saveExam(['name' => 'All', 'classes' => [$this->nine->id]]);
    $this->marks->save($this->exam, [$this->nine->id], [
        ['title' => 'PT', 'source' => 'INTERNAL', 'marks' => '5'],
        ['title' => 'SE', 'source' => 'INTERNAL', 'marks' => '15'],
        ['title' => 'Annual Exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ]);
    $this->exams->includePaper($this->exam, $this->nine, $this->english);
    $this->exams->includePaper($this->exam, $this->nine, $this->it);

    $this->student = Student::factory()->create(['school_id' => $this->school->id]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $session->id, 'student_id' => $this->student->id,
        'school_class_id' => $this->nine->id, 'section_id' => $this->a->id, 'roll_no' => 1, 'status' => 'ACTIVE',
    ]);

    // Every class part to 0 for IT, then its own Theory and Practical.
    $this->itOnly = function () {
        $none = $this->marks->components($this->exam, $this->nine)->mapWithKeys(fn ($p) => [$p->id => '0'])->all();

        return $this->exams->saveSubjectSplit($this->exam, $this->nine, $this->it, $none, ['THEORY' => '50', 'PRACTICAL' => '50']);
    };

    $this->split = fn ($subject) => collect($this->exams->subjectSplit($this->exam, $this->nine, $subject)['parts'])
        ->where('marks', '>', 0)->mapWithKeys(fn ($p) => [$p['title'] => $p['marks']])->all();
});

it('gives one subject its own parts and leaves the others as the class is', function () {
    ($this->itOnly)();

    expect(($this->split)($this->it))->toBe(['Theory' => 50, 'Practical' => 50])
        ->and(($this->split)($this->english))->toBe(['PT' => 5, 'SE' => 15, 'Annual Exam' => 80])
        // The class's split gains the two parts, worth 0 for everyone else.
        ->and($this->marks->components($this->exam, $this->nine)->pluck('marks', 'title')->all())
        ->toMatchArray(['Theory' => 0, 'Practical' => 0, 'Annual Exam' => 80]);

    $entry = app(MarkEntryService::class);
    expect($entry->scores($this->exam, $this->nine, $this->it, collect())['max'])->toBe(100)
        ->and($entry->scores($this->exam, $this->nine, $this->english, collect())['max'])->toBe(100)
        ->and($entry->sheet($this->exam, $this->nine, $this->a, $this->it, $this->admin)['entry']->pluck('title')->all())->toBe(['Theory', 'Practical']);

    // The register offers Theory out of what IT is marked out of in it.
    $parts = app(MarkRegisterService::class)->parts($this->exam, $this->nine)->pluck('marks', 'title')->all();
    expect($parts['Theory'])->toBe(50)->and($parts['Annual Exam'])->toBe(80);
});

it('refuses two exam papers in one subject, a subject out of nothing, and a change once marks are in', function () {
    // Annual exam kept at 80 beside Theory: both are the written paper.
    expect(fn () => $this->exams->saveSubjectSplit($this->exam, $this->nine, $this->it, [], ['THEORY' => '50']))
        ->toThrow(DomainRefusal::class, 'Only one part of a subject can be its exam paper');

    $none = $this->marks->components($this->exam, $this->nine)->mapWithKeys(fn ($p) => [$p->id => '0'])->all();
    expect(fn () => $this->exams->saveSubjectSplit($this->exam, $this->nine, $this->it, $none))
        ->toThrow(DomainRefusal::class, 'out of 1 to 999');

    ($this->itOnly)();
    $theory = $this->marks->components($this->exam, $this->nine)->firstWhere('title', 'Theory');
    app(MarkEntryService::class)->saveRows($this->exam, $this->nine, $this->a, $this->it, [$this->student->id => [$theory->id => '40']], $this->admin);

    expect(fn () => $this->exams->resetSubjectSplit($this->exam, $this->nine, $this->it))
        ->toThrow(DomainRefusal::class, 'Marks are already entered for Information Technology');
});

it('puts a subject back on the class’s split and drops the parts nobody has', function () {
    ($this->itOnly)();
    $this->exams->resetSubjectSplit($this->exam, $this->nine, $this->it);

    expect(($this->split)($this->it))->toBe(['PT' => 5, 'SE' => 15, 'Annual Exam' => 80])
        ->and($this->marks->components($this->exam, $this->nine)->pluck('title')->all())->toBe(['PT', 'SE', 'Annual Exam']);
});

it('keeps a part worth 0 when the class’s split is saved again, but not a split worth nothing', function () {
    ($this->itOnly)();

    $rows = $this->marks->components($this->exam, $this->nine)->map(fn (ExamComponent $p) => [
        'part' => app(LookupCatalogue::class)->code($p->part_id), 'title' => $p->title, 'source' => $p->source, 'marks' => (string) $p->marks,
    ])->all();
    $this->marks->save($this->exam, [$this->nine->id], $rows);

    expect(($this->split)($this->it))->toBe(['Theory' => 50, 'Practical' => 50]);

    expect(fn () => $this->marks->save($this->exam, [$this->nine->id], [['part' => 'THEORY', 'marks' => '0']]))
        ->toThrow(DomainRefusal::class, 'At least one part needs marks');
});

it('sets a subject’s split from the side panel on Exam subjects', function () {
    // The class's only exam is its first: Exam subjects shows the class list
    // with that exam's marks split (owner, 2026-12-14).
    app(ExamSubjectListService::class)->addAll($this->nine);

    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['exam' => $this->exam->id, 'for' => 'exam', 'class' => $this->nine->id])
        ->test(ExamSubjects::class)
        ->assertSee('As the class · out of 100')
        ->call('openSplit', $this->it->id)
        ->assertSee('Marks split of Information Technology');

    foreach (array_keys($screen->get('splitMarks')) as $partId) {
        $screen->set("splitMarks.{$partId}", '0');
    }

    $screen->set('newPart', 'THEORY')->set('newMarks', '50')->call('addSplitPart')
        ->set('newPart', 'PRACTICAL')->set('newMarks', '50')->call('addSplitPart')
        ->assertSet('splitAdd', ['THEORY' => '50', 'PRACTICAL' => '50'])
        ->call('saveSplit')
        ->assertSet('splitSubjectId', null)
        ->assertSee('Theory 50 + Practical 50 = 100');

    expect(($this->split)($this->it))->toBe(['Theory' => 50, 'Practical' => 50]);
});
