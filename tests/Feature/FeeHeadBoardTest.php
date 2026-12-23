<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeHeadBoardService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| A fee head kept to one board (owner, 2026-12-08): the CBSE registration
| fee is billed to CBSE students only - never to an RBSE student, nor to one
| with no board - now and for every head given a board later.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $this->fees = app(FeeStructureService::class);
    $this->ledger = app(FeeLedgerService::class);

    $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->cbse = $this->fees->saveHead(['code' => 'CBSE_REG', 'name' => 'CBSE Registration Fee', 'kind_code' => 'OTHER', 'board_code' => 'CBSE']);

    $plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($plan, $this->session, '2026-04-20');

    $structure = $this->fees->saveStructure(['code' => 'IX', 'name' => 'Class IX', 'fee_plan_id' => $plan->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'CBSE_REG', 'amount' => 1500, 'instalment_seq' => 1],
    ]);
    $this->fees->setScopes($version, [['school_class_id' => $this->class->id]]);
    $this->fees->publish($version);
});

function onBoard(?string $board): Student
{
    $student = Student::factory()->admittedOn('2025-04-01')->create(['school_id' => test()->school->id, 'board_code' => $board]);

    Enrollment::create([
        'school_id' => test()->school->id,
        'academic_session_id' => test()->session->id,
        'student_id' => $student->id,
        'school_class_id' => test()->class->id,
        'status' => 'ACTIVE',
    ]);

    test()->ledger->raiseDemands(test()->ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

    return $student;
}

/** The student's CBSE registration line, standing (not cancelled). */
function registrationLine(Student $student): ?FeeDemand
{
    return FeeDemand::where('student_id', $student->id)
        ->where('fee_head_id', test()->cbse->id)
        ->where('status', '!=', FeeDemand::CANCELLED)
        ->first();
}

it('bills a head kept to a board only to that board\'s students', function () {
    $cbse = onBoard('CBSE');
    $rbse = onBoard('STATE');
    $none = onBoard(null);

    expect($this->cbse->fresh()->board_code)->toBe('CBSE')
        ->and(registrationLine($cbse))->not->toBeNull()
        ->and(registrationLine($rbse))->toBeNull()
        ->and(registrationLine($none))->toBeNull();

    // Tuition is every board's.
    expect(FeeDemand::where('student_id', $rbse->id)->where('fee_head_id', '!=', $this->cbse->id)->count())->toBe(4);
});

it('takes the head off students of another board when a board is given later, keeping a paid line', function () {
    $this->cbse = $this->fees->saveHead(['code' => 'CBSE_REG', 'name' => 'CBSE Registration Fee', 'kind_code' => 'OTHER', 'board_code' => ''], $this->cbse);

    $cbse = onBoard('CBSE');
    $rbse = onBoard('STATE');
    $paid = onBoard('STATE');
    $this->ledger->payment(registrationLine($paid), 1500, '2026-04-10');

    expect(registrationLine($rbse))->not->toBeNull();

    $head = $this->fees->saveHead(['code' => 'CBSE_REG', 'name' => 'CBSE Registration Fee', 'kind_code' => 'OTHER', 'board_code' => 'CBSE'], $this->cbse);
    $result = app(FeeHeadBoardService::class)->applyBoard($head);

    expect($result['removed_lines'])->toBe(1)
        ->and($result['removed'])->toBe(1500.0)
        ->and($result['kept_paid'])->toHaveCount(1)
        ->and(registrationLine($cbse))->not->toBeNull()
        ->and(registrationLine($rbse))->toBeNull()
        ->and(registrationLine($paid))->not->toBeNull();

    // Saved again with the same board: nothing left to do but the paid line.
    expect(app(FeeHeadBoardService::class)->studentsToBillAgain($head->fresh(), false))->toBe([$paid->id]);
});

it('bills the head again when a student moves onto its board, and takes it off when they leave', function () {
    $student = onBoard('STATE');
    expect(registrationLine($student))->toBeNull();

    app(StudentService::class)->updateDetails($student, ['board_code' => 'CBSE']);
    expect(registrationLine($student))->not->toBeNull();

    app(StudentService::class)->updateDetails($student->fresh(), ['board_code' => 'STATE']);
    expect(registrationLine($student))->toBeNull();
});
