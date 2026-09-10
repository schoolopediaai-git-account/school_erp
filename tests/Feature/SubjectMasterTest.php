<?php

use App\Livewire\Settings\SubjectMaster;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    $this->classX = SchoolClass::create([
        'school_id' => $this->school->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 100,
    ]);
    $this->classVI = SchoolClass::create([
        'school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60,
    ]);

    app(SchoolContext::class)->forget();

    $this->user = User::factory()->create([
        'role_id' => Role::where('code', 'super_admin')->value('id'),
    ]);
});

/** @return array<string, mixed> */
function subjectForm(array $overrides = []): array
{
    return array_merge([
        'code' => 'SCI',
        'name' => 'Science',
        'short_name' => 'Sci',
        'type' => 'BOTH',
        'category' => 'SCHOLASTIC',
        'is_elective' => false,
        'is_active' => true,
        'theory_max' => 80,
        'theory_pass' => 26,
        'practical_max' => 20,
        'practical_pass' => 7,
        'internal_max' => 0,
        'internal_pass' => 0,
    ], $overrides);
}

it('records whether a subject is theory, practical or both', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm())
        ->call('save')
        ->assertHasNoErrors();

    $subject = Subject::first();

    expect($subject->type)->toBe('BOTH')
        ->and($subject->hasTheory())->toBeTrue()
        ->and($subject->hasPractical())->toBeTrue()
        ->and($subject->totalMax())->toBe(100)
        ->and($subject->totalPass())->toBe(33)
        ->and($subject->passPercent())->toBe(33);
});

it('zeroes the marks a subject cannot have', function () {
    // Switching from BOTH to THEORY has to actually remove the practical
    // marks, or a marksheet keeps printing a paper nobody sat.
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm())
        ->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('edit', $subject->id)
        ->set('form.type', 'THEORY')
        ->set('form.theory_max', 100)
        ->set('form.theory_pass', 33)
        ->call('save')
        ->assertHasNoErrors();

    $subject->refresh();

    expect($subject->practical_max)->toBe(0)
        ->and($subject->practical_pass)->toBe(0)
        ->and($subject->hasPractical())->toBeFalse();
});

it('refuses a pass mark above the maximum', function () {
    // A subject nobody can pass is not a validation edge case, it is a school
    // failing a whole class by typo.
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['theory_pass' => 90]))
        ->call('save')
        ->assertHasErrors(['form.theory_pass']);
});

it('marks a co-scholastic subject with nothing at all', function () {
    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm([
            'code' => 'ART', 'name' => 'Art Education',
            'category' => 'CO_SCHOLASTIC', 'type' => 'PRACTICAL',
        ]))
        ->call('save')
        ->assertHasNoErrors();

    $art = Subject::where('code', 'ART')->first();

    expect($art->isGraded())->toBeTrue()
        ->and($art->totalMax())->toBe(0)
        ->and($art->marksSummary())->toBe('Graded, not marked');
});

it('refuses two subjects with the same code', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('startAdding')
        ->set('form', subjectForm(['name' => 'General Science']))
        ->call('save')
        ->assertHasErrors(['form.code']);
});

it('puts a subject on a class and takes it off again', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    $component = Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('select', $subject->id)
        ->call('toggleClass', $this->classX->id);

    expect($this->classX->subjects()->count())->toBe(1);

    $component->call('toggleClass', $this->classX->id);

    expect($this->classX->fresh()->subjects()->count())->toBe(0);
});

it('lets one class mark a subject differently from another', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('select', $subject->id)
        ->call('toggleClass', $this->classX->id)
        ->call('toggleClass', $this->classVI->id)
        // Class VI marks Science out of 100 with no practical; Class X keeps
        // the subject's own 80 + 20.
        ->call('editScheme', $this->classVI->id)
        ->set("overrides.{$this->classVI->id}.theory_max", 100)
        ->set("overrides.{$this->classVI->id}.theory_pass", 33)
        ->set("overrides.{$this->classVI->id}.practical_max", 0)
        ->set("overrides.{$this->classVI->id}.practical_pass", 0)
        ->call('saveScheme', $this->classVI->id)
        ->assertHasNoErrors();

    $six = $this->classVI->fresh()->load('subjects')->subjects->first();
    $ten = $this->classX->fresh()->load('subjects')->subjects->first();

    expect($subject->totalMax($subject->schemeFor($six)))->toBe(100)
        ->and($subject->totalPass($subject->schemeFor($six)))->toBe(33)
        // Untouched: an override is for one class, not for the subject.
        ->and($subject->totalMax($subject->schemeFor($ten)))->toBe(100)
        ->and($subject->schemeFor($ten)['practical_max'])->toBe(20);
});

it('treats an empty override box as "use the subject\'s number"', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('select', $subject->id)
        ->call('toggleClass', $this->classX->id)
        ->call('editScheme', $this->classX->id)
        // Only the theory paper changes; the rest is left blank.
        ->set("overrides.{$this->classX->id}.theory_max", 70)
        ->set("overrides.{$this->classX->id}.theory_pass", 23)
        ->call('saveScheme', $this->classX->id)
        ->assertHasNoErrors();

    $scheme = $subject->schemeFor($this->classX->fresh()->load('subjects')->subjects->first());

    expect($scheme['theory_max'])->toBe(70)
        // Not zero - the subject's own practical numbers still apply.
        ->and($scheme['practical_max'])->toBe(20)
        ->and($scheme['practical_pass'])->toBe(7);
});

it('refuses an override that nobody could pass', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('select', $subject->id)
        ->call('toggleClass', $this->classX->id)
        ->call('editScheme', $this->classX->id)
        ->set("overrides.{$this->classX->id}.theory_max", 50)
        ->set("overrides.{$this->classX->id}.theory_pass", 60)
        ->call('saveScheme', $this->classX->id)
        ->assertHasErrors();
});

it('puts a class back on the subject default', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    $component = Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('select', $subject->id)
        ->call('toggleClass', $this->classX->id)
        ->call('editScheme', $this->classX->id)
        ->set("overrides.{$this->classX->id}.theory_max", 50)
        ->set("overrides.{$this->classX->id}.theory_pass", 20)
        ->call('saveScheme', $this->classX->id);

    $component->call('clearScheme', $this->classX->id);

    $scheme = $subject->schemeFor($this->classX->fresh()->load('subjects')->subjects->first());

    expect($scheme['theory_max'])->toBe(80)->and($scheme['theory_pass'])->toBe(26);
});

it('refuses to delete a subject a class still runs', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->call('select', $subject->id)
        ->call('toggleClass', $this->classX->id)
        ->set('confirmingDelete', $subject->id)
        ->call('delete');

    // Otherwise a marksheet silently loses a column.
    expect(Subject::find($subject->id))->not->toBeNull();
});

it('deletes a subject nobody teaches', function () {
    Livewire::actingAs($this->user)->test(SubjectMaster::class)
        ->call('startAdding')->set('form', subjectForm())->call('save');

    $subject = Subject::first();

    Livewire::actingAs($this->user)
        ->test(SubjectMaster::class)
        ->set('confirmingDelete', $subject->id)
        ->call('delete');

    expect(Subject::find($subject->id))->toBeNull()
        // Soft deleted: a past marksheet may still need to resolve it.
        ->and(Subject::withTrashed()->find($subject->id))->not->toBeNull();
});
