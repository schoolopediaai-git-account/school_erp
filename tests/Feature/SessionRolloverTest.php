<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Academics\Rollover;
use App\Models\AcademicSession;
use App\Models\ClassSubjectSection;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\SessionRollover;
use App\Models\SessionRolloverStudent;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ResultService;
use App\Services\RolloverService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Session rollover (M07-02 … M07-04, M07-09).
|
| A three-class school: VII, VIII and X, X being the last. Aarav passed, Bela
| has a compartment, Chirag failed, Dev has no result at all, and Esha is in
| class X. Nothing moves until somebody has read the list and approved it.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-03-20 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->from = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->to = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31',
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->ten = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 100]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    foreach ([$this->seven, $this->eight, $this->ten] as $class) {
        $class->sections()->syncWithoutDetaching([$this->a->id => ['school_id' => $this->school->id]]);
    }

    $this->enrol = function (string $name, SchoolClass $class) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->from->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = ($this->enrol)('Aarav', $this->seven);
    $this->bela = ($this->enrol)('Bela', $this->seven);
    $this->chirag = ($this->enrol)('Chirag', $this->seven);
    $this->dev = ($this->enrol)('Dev', $this->eight);
    $this->esha = ($this->enrol)('Esha', $this->ten);

    $this->setup = ResultSetup::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->from->id, 'name' => 'Annual',
        'generated_at' => now(),
    ]);

    $result = fn (Student $s, SchoolClass $c, string $status) => Result::create([
        'school_id' => $this->school->id, 'result_setup_id' => $this->setup->id, 'student_id' => $s->id,
        'school_class_id' => $c->id, 'section_id' => $this->a->id, 'status' => $status,
        'obtained' => 200, 'max' => 400, 'percent' => 50, 'subjects' => [],
    ]);

    $result($this->aarav, $this->seven, Result::PASS);
    $result($this->bela, $this->seven, Result::COMPARTMENT);
    $result($this->chirag, $this->seven, Result::FAIL);
    // Dev has no result at all.
    $result($this->esha, $this->ten, Result::PASS);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->rollovers = app(RolloverService::class);

    $this->move = fn (array $rules = []) => $this->rollovers->save($rules + [
        'from_session' => $this->from->id,
        'to_session' => $this->to->id,
        'result_setup' => $this->setup->id,
    ]);
});

it('works the list out from the result, and moves nothing', function () {
    $move = ($this->move)();

    expect($this->rollovers->preview($move))->toBe(5);

    $rows = $move->students()->get()->keyBy('student_id');

    // Passed: up a class. Compartment: the school's rule, promote by default.
    expect($rows[$this->aarav->id]->decision)->toBe(SessionRolloverStudent::PROMOTE)
        ->and($rows[$this->aarav->id]->to_class_id)->toBe($this->eight->id)
        ->and($rows[$this->aarav->id]->to_section_id)->toBe($this->a->id)
        ->and($rows[$this->bela->id]->decision)->toBe(SessionRolloverStudent::PROMOTE)
        ->and($rows[$this->chirag->id]->decision)->toBe(SessionRolloverStudent::DETAIN)
        ->and($rows[$this->chirag->id]->to_class_id)->toBe($this->seven->id)
        // No result: promoted by default, and it says why.
        ->and($rows[$this->dev->id]->decision)->toBe(SessionRolloverStudent::PROMOTE)
        ->and($rows[$this->dev->id]->reason)->toBe('No result')
        // The last class of the school: there is nowhere above it.
        ->and($rows[$this->esha->id]->decision)->toBe(SessionRolloverStudent::PASSED_OUT)
        ->and($rows[$this->esha->id]->to_class_id)->toBeNull();

    // VIII has no class above it? It has - X. Dev goes there.
    expect($rows[$this->dev->id]->to_class_id)->toBe($this->ten->id);

    // Nothing has moved.
    expect(Enrollment::where('academic_session_id', $this->to->id)->count())->toBe(0);
});

it('follows the school’s rule for a compartment and a missing result', function () {
    $move = ($this->move)(['compartment' => SessionRolloverStudent::DETAIN, 'no_result' => SessionRolloverStudent::SKIP]);
    $this->rollovers->preview($move);

    $rows = $move->students()->get()->keyBy('student_id');

    expect($rows[$this->bela->id]->decision)->toBe(SessionRolloverStudent::DETAIN)
        ->and($rows[$this->bela->id]->to_class_id)->toBe($this->seven->id)
        ->and($rows[$this->dev->id]->decision)->toBe(SessionRolloverStudent::SKIP)
        ->and($rows[$this->dev->id]->to_class_id)->toBeNull();
});

it('promotes everybody when no result decides it', function () {
    $move = $this->rollovers->save([
        'from_session' => $this->from->id, 'to_session' => $this->to->id, 'result_setup' => '',
    ]);
    $this->rollovers->preview($move);

    expect($move->students()->where('decision', SessionRolloverStudent::PROMOTE)->count())->toBe(4)
        ->and($move->students()->where('decision', SessionRolloverStudent::PASSED_OUT)->count())->toBe(1);
});

it('keeps a row changed by hand when the list is made again', function () {
    $move = ($this->move)();
    $this->rollovers->preview($move);

    $chirag = $move->students()->where('student_id', $this->chirag->id)->first();
    $this->rollovers->override($chirag, SessionRolloverStudent::PROMOTE);

    $this->rollovers->preview($move);

    $again = $move->students()->where('student_id', $this->chirag->id)->first();
    expect($again->decision)->toBe(SessionRolloverStudent::PROMOTE)
        ->and($again->to_class_id)->toBe($this->eight->id)
        ->and($again->overridden)->toBeTrue()
        // Somebody has to read and approve the changed list again.
        ->and($move->fresh()->status)->toBe(SessionRollover::DRAFT);
});

it('lets each student go where the school decides: any class, any section', function () {
    $b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->eight->sections()->syncWithoutDetaching([$b->id => ['school_id' => $this->school->id]]);

    $move = ($this->move)();
    $this->rollovers->preview($move);
    $row = fn (Student $s) => $move->students()->where('student_id', $s->id)->first();

    // A double promotion: VII straight to X.
    $this->rollovers->override($row($this->aarav), SessionRolloverStudent::PROMOTE, $this->ten->id);
    expect($row($this->aarav)->to_class_id)->toBe($this->ten->id)
        ->and($row($this->aarav)->to_section_id)->toBe($this->a->id);

    // Into VIII, section B rather than the A of the same name.
    $this->rollovers->override($row($this->bela), SessionRolloverStudent::PROMOTE, $this->eight->id, $b->id);
    expect($row($this->bela)->to_section_id)->toBe($b->id);

    // A section the class does not have falls back to the same name.
    $this->rollovers->override($row($this->bela), SessionRolloverStudent::PROMOTE, $this->eight->id, 999999);
    expect($row($this->bela)->to_section_id)->toBe($this->a->id);

    // Kept back in VII, or left out, or leaving the school.
    $this->rollovers->override($row($this->dev), SessionRolloverStudent::SKIP);
    expect($row($this->dev)->to_class_id)->toBeNull()->and($row($this->dev)->overridden)->toBeTrue();
});

it('gives several students the same decision at once, and takes it back', function () {
    $move = ($this->move)();
    $this->rollovers->preview($move);
    $ids = $move->students()->whereIn('student_id', [$this->aarav->id, $this->bela->id])->pluck('id')->all();

    expect($this->rollovers->overrideMany($move, $ids, SessionRolloverStudent::DETAIN))->toBe(2);
    expect($move->students()->whereKey($ids)->pluck('decision')->unique()->all())->toBe([SessionRolloverStudent::DETAIN])
        ->and($move->students()->whereKey($ids)->pluck('to_class_id')->unique()->all())->toBe([$this->seven->id]);

    // Back to what the result decides: both passed or got a compartment, so
    // up they go. The list is worked out again, so the rows are new rows.
    expect($this->rollovers->resetRows($move, $ids))->toBe(2);
    $again = $move->students()->whereIn('student_id', [$this->aarav->id, $this->bela->id]);
    expect((clone $again)->pluck('decision')->unique()->values()->all())->toBe([SessionRolloverStudent::PROMOTE])
        ->and((clone $again)->where('overridden', true)->exists())->toBeFalse();

    expect(fn () => $this->rollovers->overrideMany($move, [], SessionRolloverStudent::DETAIN))->toThrow(DomainRefusal::class);
});

it('changes students in their own rows on the screen, and several at once', function () {
    $this->actingAs($this->admin);
    $move = ($this->move)();
    $this->rollovers->preview($move);
    $row = fn (Student $s) => $move->students()->where('student_id', $s->id)->first();

    $screen = Livewire::test(Rollover::class, ['rolloverId' => $move->id])
        ->assertSet('classFilter', (string) $this->seven->id)   // one class at a time
        ->assertSee('Aarav')
        ->assertDontSee('Esha')                                    // class X is on another page
        ->call('setDecision', $row($this->chirag)->id, SessionRolloverStudent::PROMOTE)
        ->call('setClass', $row($this->aarav)->id, (string) $this->ten->id);

    expect($row($this->chirag)->decision)->toBe(SessionRolloverStudent::PROMOTE)
        ->and($row($this->aarav)->to_class_id)->toBe($this->ten->id);

    $screen->set('selected', [$row($this->aarav)->id, $row($this->bela)->id])
        ->set('bulk.decision', SessionRolloverStudent::DETAIN)
        ->call('applyBulk')
        ->assertSet('selected', []);

    expect($row($this->aarav)->decision)->toBe(SessionRolloverStudent::DETAIN)
        ->and($row($this->bela)->decision)->toBe(SessionRolloverStudent::DETAIN);

    $screen->call('resetRow', $row($this->aarav)->id);
    expect($row($this->aarav)->decision)->toBe(SessionRolloverStudent::PROMOTE)
        ->and($row($this->aarav)->overridden)->toBeFalse();
});

it('refuses to move anybody before the list is approved', function () {
    $move = ($this->move)();
    $this->rollovers->preview($move);

    expect(fn () => $this->rollovers->execute($move, $this->admin))->toThrow(DomainRefusal::class);
    expect(fn () => $this->rollovers->approve(($this->move)(['to_session' => $this->to->id]), $this->admin))->toThrow(DomainRefusal::class);
});

it('moves everybody once approved, and running it again changes nothing', function () {
    $move = ($this->move)();
    $this->rollovers->preview($move);
    $this->rollovers->approve($move, $this->admin);

    $counts = $this->rollovers->execute($move, $this->admin);

    expect($counts)->toBe(['moved' => 4, 'passed_out' => 1, 'left_out' => 0])
        ->and($move->fresh()->status)->toBe(SessionRollover::DONE);

    $next = Enrollment::where('academic_session_id', $this->to->id)->get()->keyBy('student_id');

    expect($next)->toHaveCount(4)
        ->and($next[$this->aarav->id]->school_class_id)->toBe($this->eight->id)
        ->and($next[$this->aarav->id]->section_id)->toBe($this->a->id)
        // Roll numbers are given out again once the class is settled.
        ->and($next[$this->aarav->id]->roll_no)->toBeNull()
        ->and($next[$this->chirag->id]->school_class_id)->toBe($this->seven->id)
        ->and($next->has($this->esha->id))->toBeFalse();

    // Esha has left the school.
    expect($this->esha->fresh()->status_code)->toBe('INACTIVE');

    // Running it again is safe: every row is already done.
    $move->update(['status' => SessionRollover::APPROVED]);
    expect($this->rollovers->execute($move, $this->admin))->toBe(['moved' => 0, 'passed_out' => 0, 'left_out' => 0])
        ->and(Enrollment::where('academic_session_id', $this->to->id)->count())->toBe(4);
});

it('copies the class teachers into the new year when asked', function () {
    $staff = Staff::factory()->create(['school_id' => $this->school->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->from->id,
        'school_class_id' => $this->seven->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);

    $move = ($this->move)(['copy_teachers' => true]);
    $this->rollovers->preview($move);
    $this->rollovers->approve($move, $this->admin);
    $this->rollovers->execute($move, $this->admin);

    expect(ClassTeacher::where('academic_session_id', $this->to->id)->where('staff_id', $staff->id)->exists())->toBeTrue();
});

it('carries subjects by section into the new year, once, unless it has its own', function () {
    $structure = app(AcademicStructureService::class);
    $b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $structure->assignSection($this->seven, $b);
    $biology = Subject::create(['school_id' => $this->school->id, 'code' => 'BIO', 'name' => 'Biology', 'category' => 'SCHOLASTIC']);
    $structure->limitSubjectToSections($this->seven, $biology, [$this->a->id], $this->from->id);

    $move = ($this->move)();
    $this->rollovers->preview($move);
    $this->rollovers->approve($move, $this->admin);
    $this->rollovers->execute($move, $this->admin);

    expect($structure->sectionIdsFor($this->seven->id, $biology->id, $this->to->id))->toBe([$this->a->id])
        ->and($structure->teaches($this->seven->id, $b->id, $biology->id, $this->to->id))->toBeFalse();

    // Changed in the new year, then run again: the new year keeps its own.
    $structure->limitSubjectToSections($this->seven, $biology, [$b->id], $this->to->id);
    $move->update(['status' => SessionRollover::APPROVED]);
    $this->rollovers->execute($move, $this->admin);

    expect($structure->sectionIdsFor($this->seven->id, $biology->id, $this->to->id))->toBe([$b->id])
        ->and($structure->sectionIdsFor($this->seven->id, $biology->id, $this->from->id))->toBe([$this->a->id])
        ->and(ClassSubjectSection::where('academic_session_id', $this->to->id)->count())->toBe(1);
});

it('clears the list when the rules change', function () {
    $move = ($this->move)();
    $this->rollovers->preview($move);
    $this->rollovers->approve($move, $this->admin);

    $again = $this->rollovers->save([
        'from_session' => $this->from->id, 'to_session' => $this->to->id,
        'result_setup' => $this->setup->id, 'compartment' => SessionRolloverStudent::DETAIN,
    ], $move);

    expect($again->students()->count())->toBe(0)
        ->and($again->previewed_at)->toBeNull()
        ->and($again->status)->toBe(SessionRollover::DRAFT);
});

it('refuses a move into the year it came from, or a year that is closed', function () {
    expect(fn () => $this->rollovers->save(['from_session' => $this->from->id, 'to_session' => $this->from->id]))
        ->toThrow(DomainRefusal::class);

    $this->to->update(['is_locked' => true]);
    expect(fn () => $this->rollovers->save(['from_session' => $this->from->id, 'to_session' => $this->to->id]))
        ->toThrow(DomainRefusal::class);
});

it('will not close the year everybody is still working in', function () {
    expect(fn () => $this->rollovers->close($this->from, $this->admin))
        ->toThrow(DomainRefusal::class);
});

it('makes a closed year read-only', function () {
    // The new year becomes the default first; then the old one is shut.
    $this->to->update(['is_current' => true]);
    $this->from->update(['is_current' => false]);
    app(SchoolContext::class)->forget();

    $this->rollovers->close($this->from, $this->admin);

    expect($this->from->fresh()->isClosed())->toBeTrue()
        ->and($this->from->fresh()->closed_by)->toBe($this->admin->id);

    // An exam of that year cannot be changed, and its results cannot be made.
    // (An exam has no days of its own to place it in a year by; it belongs to
    // the session it was set up in.)
    $annual = Exam::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->from->id,
        'name' => 'Annual', 'code' => 'ANNUAL', 'kind' => 'TERM', 'status' => 'DRAFT',
    ]);

    expect(fn () => app(ExamService::class)->saveExam([
        'name' => 'Annual Exam', 'classes' => [$this->seven->id],
    ], $annual))->toThrow(DomainRefusal::class);

    expect(fn () => app(ResultService::class)->publish($this->setup, $this->admin))
        ->toThrow(DomainRefusal::class);

    // Reopened, it works again.
    $this->rollovers->reopen($this->from);
    expect($this->from->fresh()->isClosed())->toBeFalse()
        ->and($this->from->fresh()->closed_at)->toBeNull();
});

it('walks the screen from the rules to the move', function () {
    $this->actingAs($this->admin);

    Livewire::test(Rollover::class)
        ->call('startAdding')
        ->set('form.from_session', (string) $this->from->id)
        ->set('form.to_session', (string) $this->to->id)
        ->set('form.result_setup', (string) $this->setup->id)
        ->call('save')
        ->assertHasNoErrors()
        ->call('preview')
        ->assertSee('Aarav')
        ->assertSee('Passed out')
        ->call('approve')
        ->call('execute');

    expect(Enrollment::where('academic_session_id', $this->to->id)->count())->toBe(4)
        ->and(SessionRollover::first()->status)->toBe(SessionRollover::DONE);
});

it('keeps the screen away from somebody without the permission', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get(route('academics.rollover'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('academics.rollover'))->assertOk();
});

it('judges closing on the school’s default year, not on the year the person is looking at', function () {
    // Looking at next year does not make this year closable: it is still the default.
    $this->admin->forceFill(['academic_session_id' => $this->to->id])->save();
    app(SchoolContext::class)->forget();

    expect(fn () => $this->rollovers->close($this->from, $this->admin))
        ->toThrow(DomainRefusal::class, 'Make another session the default');

    // Looking at a year that is not the default, it closes.
    $this->rollovers->close($this->to, $this->admin);
    expect($this->to->fresh()->isClosed())->toBeTrue();
});
