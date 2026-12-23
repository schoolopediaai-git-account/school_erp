<?php

use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\LwtcStudent;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\LwtcService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsUpAccounts;

/*
| Fees -> LWTC students follows the student's status, whichever road it took -
| an import, Edit student, a script - not only Mark as LWTC (owner 2026-11-12).
| A status back to Active closes the row, as Make active again does.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 11:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $this->service = app(LwtcService::class);
    $this->lookups = app(LookupCatalogue::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    $this->enrolment = fn (Student $s, string $status = 'ACTIVE') => Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $s->id, 'school_class_id' => $this->six->id, 'status' => $status,
    ]);

    $this->asha = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao']);
    ($this->enrolment)($this->asha);

    $this->rowOf = fn (Student $s): ?LwtcStudent => LwtcStudent::query()->where('student_id', $s->id)->first();
    $this->enrollmentOf = fn (Student $s): Enrollment => Enrollment::query()->where('student_id', $s->id)->firstOrFail();
});

it('puts a student on the LWTC list when their status is changed to LWTC by hand', function () {
    $activeId = $this->asha->status_id;

    $this->asha->update(['status_code' => 'LWTC']);

    $row = ($this->rowOf)($this->asha);
    expect($row)->not->toBeNull()
        ->and($row->isOpen())->toBeTrue()
        ->and($row->marked_on->toDateString())->toBe('2026-11-12')
        ->and($row->marked_by)->toBe($this->admin->id)
        ->and($row->previous_status_id)->toBe($activeId)
        ->and($row->previous_enrollment_status)->toBe('ACTIVE')
        ->and(($this->enrollmentOf)($this->asha)->status)->toBe('LWTC')
        ->and(ActivityLog::query()->where('action', 'student.lwtc')->count())->toBe(1);
});

it('takes a student who came in as LWTC (sheet order: student, then enrolment) onto the list and off the roll', function () {
    $bina = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Bina', 'last_name' => 'Rao', 'status_code' => 'LWTC']);

    $row = ($this->rowOf)($bina);
    expect($row)->not->toBeNull()
        ->and($row->enrollment_id)->toBeNull();

    $enrolment = ($this->enrolment)($bina);

    expect($row->refresh()->enrollment_id)->toBe($enrolment->id)
        ->and($row->previous_enrollment_status)->toBe('ACTIVE')
        ->and($enrolment->refresh()->status)->toBe('LWTC')
        ->and(LwtcStudent::query()->count())->toBe(1);
});

it('closes the row when the status goes back to Active by hand, and keeps the due', function () {
    $this->asha->update(['status_code' => 'LWTC']);
    $row = ($this->rowOf)($this->asha);
    $this->service->setDue($row, '2500', $this->admin->id);

    $this->asha->refresh()->update(['status_code' => 'ACTIVE']);

    $row->refresh();
    expect($row->isOpen())->toBeFalse()
        ->and($row->reactivated_by)->toBe($this->admin->id)
        ->and($row->due_amount)->toBe('2500.00')
        ->and(($this->enrollmentOf)($this->asha)->status)->toBe('ACTIVE');

    // LWTC again: the same row reopens.
    $this->asha->refresh()->update(['status_code' => 'LWTC']);
    expect(($this->rowOf)($this->asha)->isOpen())->toBeTrue()
        ->and(LwtcStudent::query()->count())->toBe(1);
});

it('leaves Mark as LWTC and Make active again to do it themselves - one row, one log line each', function () {
    $this->service->mark([$this->asha->id], '2026-11-10', 'Gone', $this->admin->id);

    $row = ($this->rowOf)($this->asha);
    expect($row->marked_on->toDateString())->toBe('2026-11-10')
        ->and($row->note)->toBe('Gone')
        ->and(ActivityLog::query()->where('action', 'student.lwtc')->count())->toBe(1);

    $this->service->reactivate($row, $this->admin->id);

    expect($this->asha->refresh()->status)->toBe('ACTIVE')
        ->and(ActivityLog::query()->where('action', 'student.lwtc.reactivated')->count())->toBe(1);
});

it('does nothing for a status change that is not to or from LWTC', function () {
    $this->asha->update(['status_code' => 'INACTIVE']);

    expect(LwtcStudent::query()->count())->toBe(0);
});

it('backfills students already LWTC without a row, and leaves those with one', function () {
    $this->service->mark([$this->asha->id], '2026-11-10', null, $this->admin->id);

    // Old data: LWTC in the column, no row, enrolment still on the roll.
    $chetan = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Chetan', 'last_name' => 'Rao']);
    $enrolment = ($this->enrolment)($chetan);
    DB::table('students')->where('id', $chetan->id)->update([
        'status' => 'LWTC',
        'status_id' => $this->lookups->id('student_status', 'LWTC'),
        'updated_at' => '2026-10-30 09:00:00',
    ]);

    (require database_path('migrations/2026_11_12_100000_backfill_lwtc_students_from_status.php'))->up();

    $row = ($this->rowOf)($chetan);
    expect($row)->not->toBeNull()
        ->and($row->isOpen())->toBeTrue()
        ->and($row->marked_on->toDateString())->toBe('2026-10-30')
        ->and($row->due_amount)->toBe('0.00')
        ->and($row->previous_enrollment_status)->toBe('ACTIVE')
        ->and($enrolment->refresh()->status)->toBe('LWTC')
        ->and(($this->rowOf)($this->asha)->marked_on->toDateString())->toBe('2026-11-10')
        ->and(LwtcStudent::query()->count())->toBe(2);

    // Run again: nothing more.
    (require database_path('migrations/2026_11_12_100000_backfill_lwtc_students_from_status.php'))->up();
    expect(LwtcStudent::query()->count())->toBe(2);
});
