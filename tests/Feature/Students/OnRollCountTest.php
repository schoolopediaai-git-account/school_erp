<?php

use App\Livewire\Settings\ClassMaster;
use App\Livewire\Settings\SectionMaster;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Services\AttendanceService;
use App\Services\StudentService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Every student count agrees across pages, and a removed (soft-deleted),
| LWTC or TC-taken (TRANSFERRED) student never counts or gets marked
| (owner, 2026-11-24). The rule is Enrollment::onRoll.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->class->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $this->enrol = function (string $first, int $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->class->id,
            'section_id' => $this->section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->asha = ($this->enrol)('Asha', 1);
    $this->bina = ($this->enrol)('Bina', 2);
    $this->chetan = ($this->enrol)('Chetan', 3);
    $this->dev = ($this->enrol)('Dev', 4);
    $this->esha = ($this->enrol)('Esha', 5);

    $this->transferred = app(LookupCatalogue::class)->firstMappedTo('student_status', 'TRANSFERRED');
    $this->active = app(LookupCatalogue::class)->firstMappedTo('student_status', 'ACTIVE');

    // Removed, LWTC and TC taken: three of the five are off the roll.
    app(StudentService::class)->delete($this->bina);
    $this->chetan->update(['status_code' => 'LWTC']);
    $this->dev->update(['status_code' => $this->transferred]);

    $this->attendance = app(AttendanceService::class);
});

it('counts only the children on the roll in rollSize and daySheet', function () {
    expect($this->attendance->rollSize())->toBe(2);

    $sheet = $this->attendance->daySheet(Carbon::parse('2026-09-09'));
    expect($sheet)->toHaveCount(1)
        ->and($sheet->first()['total'])->toBe(2);
});

it('leaves a removed student off the roll although their enrolment stays ACTIVE', function () {
    // Remove only soft-deletes the student; the enrolment row is untouched.
    expect(Enrollment::query()->where('student_id', $this->bina->id)->value('status'))->toBe('ACTIVE')
        ->and(Enrollment::query()->onRoll($this->session->id)->where('student_id', $this->bina->id)->exists())->toBeFalse();
});

it('writes no attendance row for a removed, LWTC or transferred student', function () {
    $this->attendance->saveSection($this->class, $this->section, Carbon::parse('2026-09-09'), [
        $this->bina->id => ['status' => 'P'],
        $this->chetan->id => ['status' => 'P'],
        $this->dev->id => ['status' => 'P'],
    ], $this->admin->id);

    expect(StudentAttendance::query()->whereDate('date', '2026-09-09')->pluck('student_id')->sort()->values()->all())
        ->toBe(collect([$this->asha->id, $this->esha->id])->sort()->values()->all());
});

it('shows this session\'s on-roll count on Class master and Section master', function () {
    Livewire::test(ClassMaster::class)
        ->assertViewHas('classes', fn ($classes) => $classes->firstWhere('id', $this->class->id)->enrollments_count === 2);

    Livewire::test(SectionMaster::class)
        ->assertViewHas('sections', fn ($sections) => $sections->firstWhere('id', $this->section->id)->enrollments_count === 2);
});

it('takes the enrolment off the roll when Edit student sets a Transferred status, and back when it is undone', function () {
    $enrolment = fn () => Enrollment::query()->where('student_id', $this->esha->id)->firstOrFail();

    $this->esha->update(['status_code' => $this->transferred]);
    expect($enrolment()->status)->toBe('LEFT')
        ->and($this->attendance->rollSize())->toBe(1);

    $this->esha->refresh()->update(['status_code' => $this->active]);
    expect($enrolment()->status)->toBe('ACTIVE')
        ->and($this->attendance->rollSize())->toBe(2);
});
