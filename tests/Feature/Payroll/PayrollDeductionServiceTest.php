<?php

use App\Exceptions\DomainRefusal;
use App\Models\ActivityLog;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollRun;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\Payroll\PayrollDeductionService;
use App\Services\Payroll\PayrollSettingsService;
use App\Support\Attendance\AttendanceStatus as Status;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpPayroll;

/*
| Salary cuts proposed from attendance and leave, and the principal's
| decisions on them (payroll design §5.2 - §5.6, §16.2).
|
| September 2026: the 1st is a Tuesday; Sundays are 6, 13, 20 and 27. The
| clock is pinned to 10 October 2026, so the whole month has happened.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00'));
    $this->setUpPayroll();

    $this->deductions = app(PayrollDeductionService::class);
    $this->leave = app(LeaveService::class);

    $this->ramesh = $this->payrollStaff(['first_name' => 'Ramesh', 'last_name' => 'Kumar']);

    $this->casual = $this->leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 2, 'is_paid' => true, 'half_day_allowed' => true]);
    $this->unpaid = $this->leave->saveType(['code' => 'LWP', 'name' => 'Leave without pay', 'days_per_year' => null, 'is_paid' => false, 'half_day_allowed' => true]);
    $this->leave->allotYear();
});

function markStaff(Staff $staff, string $date, string $status): void
{
    app(AttendanceService::class)->markStaffDay($staff, Carbon::parse($date), $status);
}

/** @return array<string, string> "Y-m-d reason" => days, live rows */
function cutsOf(Staff $staff): array
{
    return PayrollDeduction::query()->live()->where('staff_id', $staff->id)->orderBy('date')->orderBy('reason')->get()
        ->mapWithKeys(fn (PayrollDeduction $d) => [$d->date->toDateString().' '.$d->reason => (string) $d->days])
        ->all();
}

function approvedLeave(Staff $staff, int $typeId, string $from, ?string $to = null, ?string $half = null): LeaveRequest
{
    $leave = app(LeaveService::class);
    $request = $leave->apply(['staff_id' => $staff->id, 'leave_type_id' => $typeId, 'from_date' => $from, 'to_date' => $to ?? $from, 'half_day' => $half, 'reason' => 'Test']);

    return $leave->approve($request);
}

// ----------------------------------------------------------------- proposing --

it('proposes a day for absent, half a day for half day, and nothing for present, late or on duty', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    markStaff($this->ramesh, '2026-09-02', Status::HALF_DAY);
    markStaff($this->ramesh, '2026-09-03', Status::PRESENT);
    markStaff($this->ramesh, '2026-09-04', Status::LATE);
    markStaff($this->ramesh, '2026-09-05', Status::ON_DUTY);

    expect($this->deductions->propose(2026, 9))->toBe(2)
        ->and(cutsOf($this->ramesh))->toBe([
            '2026-09-01 absent' => '1.0',
            '2026-09-02 half_day' => '0.5',
        ])
        ->and(PayrollDeduction::query()->pluck('status')->unique()->all())->toBe([PayrollDeduction::STATUS_PENDING]);
});

it('treats "leave" on the register with no approved leave behind it as absent', function () {
    markStaff($this->ramesh, '2026-09-07', Status::LEAVE);

    $this->deductions->propose(2026, 9);

    expect(cutsOf($this->ramesh))->toBe(['2026-09-07 absent' => '1.0']);
});

it('never proposes a cut on a Sunday or a staff holiday, but does on a students-only holiday', function () {
    // Marks written straight in, as if the holidays were declared afterwards.
    foreach (['2026-09-06', '2026-09-08', '2026-09-09', '2026-09-10'] as $date) {
        StaffAttendance::create(['staff_id' => $this->ramesh->id, 'date' => $date, 'status' => Status::ABSENT]);
    }

    Holiday::create(['date' => '2026-09-08', 'name' => 'Staff day off', 'applies_to' => Holiday::APPLIES_STAFF]);
    Holiday::create(['date' => '2026-09-09', 'name' => 'Diwali', 'applies_to' => Holiday::APPLIES_BOTH]);
    Holiday::create(['date' => '2026-09-10', 'name' => 'PTM', 'applies_to' => Holiday::APPLIES_STUDENTS]);

    $this->deductions->propose(2026, 9);

    expect(cutsOf($this->ramesh))->toBe(['2026-09-10 absent' => '1.0']);
});

it('proposes approved unpaid leave as LWP, a day each, half for a half day', function () {
    approvedLeave($this->ramesh, $this->unpaid->id, '2026-09-11', '2026-09-14'); // Fri - Mon, Sunday in between
    approvedLeave($this->ramesh, $this->unpaid->id, '2026-09-16', half: 'FIRST');

    $this->deductions->propose(2026, 9);

    expect(cutsOf($this->ramesh))->toBe([
        '2026-09-11 lwp' => '1.0',
        '2026-09-12 lwp' => '1.0',
        '2026-09-14 lwp' => '1.0',
        '2026-09-16 lwp' => '0.5',
    ]);
});

it('cuts nothing for paid leave within the balance, and the part beyond it once the balance shrinks', function () {
    approvedLeave($this->ramesh, $this->casual->id, '2026-09-15', '2026-09-16');

    $this->deductions->propose(2026, 9);
    expect(cutsOf($this->ramesh))->toBe([]);

    // The year's CL cut to one and a half days after the leave was approved.
    $this->leave->allot($this->ramesh, $this->casual, 1.5);
    $this->deductions->propose(2026, 9);

    expect(cutsOf($this->ramesh))->toBe(['2026-09-16 over_balance' => '0.5']);
});

it('cuts half a day for the absent half of a half-day leave', function () {
    approvedLeave($this->ramesh, $this->casual->id, '2026-09-17', half: 'FIRST');
    markStaff($this->ramesh, '2026-09-17', Status::ABSENT);

    $this->deductions->propose(2026, 9);

    expect(cutsOf($this->ramesh))->toBe(['2026-09-17 absent' => '0.5']);
});

it('turns every N lates into half a day once the setting asks for it', function () {
    foreach (['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04', '2026-09-05', '2026-09-07', '2026-09-08'] as $date) {
        markStaff($this->ramesh, $date, Status::LATE);
    }

    $this->deductions->propose(2026, 9);
    expect(cutsOf($this->ramesh))->toBe([]);

    app(PayrollSettingsService::class)->save(['lates_per_half_day' => 3], '2026-04-01');
    $this->deductions->propose(2026, 9);

    expect(cutsOf($this->ramesh))->toBe([
        '2026-09-03 late' => '0.5',
        '2026-09-07 late' => '0.5',
    ]);
});

it('proposes nothing when the school or the person has deductions from attendance off', function () {
    $sunita = $this->payrollStaff(['first_name' => 'Sunita']);
    $this->salaryFor($sunita, ['BASIC' => '30000'], ['effective_from' => '2026-04-01', 'attendance_deduction' => false]);
    markStaff($sunita, '2026-09-01', Status::ABSENT);
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);

    app(PayrollSettingsService::class)->save(['attendance_deduction' => false], '2026-04-01');
    expect($this->deductions->propose(2026, 9))->toBe(0)
        ->and(PayrollDeduction::count())->toBe(0);

    app(PayrollSettingsService::class)->save(['attendance_deduction' => true], '2026-04-01');
    $this->deductions->propose(2026, 9);

    expect(cutsOf($this->ramesh))->toBe(['2026-09-01 absent' => '1.0'])
        ->and(cutsOf($sunita))->toBe([]);
});

it('proposes nothing for somebody paid by the hour, and retires what was proposed before', function () {
    $guest = $this->payrollStaff(['first_name' => 'Gita']);
    $this->salaryFor($guest, ['BASIC' => '30000'], ['effective_from' => '2026-04-01']);
    markStaff($guest, '2026-09-01', Status::ABSENT);
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);

    $this->deductions->propose(2026, 9);
    expect(cutsOf($guest))->toBe(['2026-09-01 absent' => '1.0']);

    // From September the guest is paid by the hour: the structure in force
    // at the month end decides, so September has no proposals for them.
    $this->salaryFor($guest, ['BASIC' => '0'], ['effective_from' => '2026-09-15', 'pay_basis' => 'hourly', 'hourly_rate' => '250']);
    markStaff($guest, '2026-09-02', Status::HALF_DAY);
    $this->deductions->propose(2026, 9);

    expect(cutsOf($guest))->toBe([])
        ->and(PayrollDeduction::query()->where('staff_id', $guest->id)->whereNotNull('superseded_at')->count())->toBe(1)
        ->and(cutsOf($this->ramesh))->toBe(['2026-09-01 absent' => '1.0']);
});

it('leaves out the days before joining and after leaving', function () {
    $newcomer = $this->payrollStaff(['first_name' => 'Nina', 'joined_on' => '2026-09-15']);
    StaffAttendance::create(['staff_id' => $newcomer->id, 'date' => '2026-09-14', 'status' => Status::ABSENT]);
    StaffAttendance::create(['staff_id' => $newcomer->id, 'date' => '2026-09-15', 'status' => Status::ABSENT]);

    $leaver = $this->payrollStaff(['first_name' => 'Lata', 'status' => 'RESIGNED', 'left_on' => '2026-09-10']);
    StaffAttendance::create(['staff_id' => $leaver->id, 'date' => '2026-09-10', 'status' => Status::ABSENT]);
    StaffAttendance::create(['staff_id' => $leaver->id, 'date' => '2026-09-11', 'status' => Status::ABSENT]);

    $gone = $this->payrollStaff(['first_name' => 'Gopal', 'status' => 'RESIGNED', 'left_on' => '2026-08-31']);
    StaffAttendance::create(['staff_id' => $gone->id, 'date' => '2026-09-01', 'status' => Status::ABSENT]);

    $this->deductions->propose(2026, 9);

    expect(cutsOf($newcomer))->toBe(['2026-09-15 absent' => '1.0'])
        ->and(cutsOf($leaver))->toBe(['2026-09-10 absent' => '1.0'])
        ->and(cutsOf($gone))->toBe([]);
});

it('is idempotent: an unchanged day keeps its row and its decision', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);

    $row = PayrollDeduction::sole();
    $this->deductions->decide($row, PayrollDeduction::STATUS_DEDUCT);

    expect($this->deductions->propose(2026, 9))->toBe(0)
        ->and(PayrollDeduction::count())->toBe(1)
        ->and(PayrollDeduction::sole()->status)->toBe(PayrollDeduction::STATUS_DEDUCT);
});

it('supersedes a day whose register changed, and proposes it afresh when it is still a cut', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    markStaff($this->ramesh, '2026-09-02', Status::ABSENT);
    $this->deductions->propose(2026, 9);
    PayrollDeduction::query()->get()->each(fn ($d) => $this->deductions->decide($d, PayrollDeduction::STATUS_DEDUCT));

    // The 1st was a mistake; on the 2nd they came for half the day.
    markStaff($this->ramesh, '2026-09-01', Status::PRESENT);
    markStaff($this->ramesh, '2026-09-02', Status::HALF_DAY);

    expect($this->deductions->propose(2026, 9))->toBe(1)
        ->and(cutsOf($this->ramesh))->toBe(['2026-09-02 half_day' => '0.5'])
        ->and(PayrollDeduction::live()->sole()->status)->toBe(PayrollDeduction::STATUS_PENDING)
        // The old decisions stay on the record, superseded.
        ->and(PayrollDeduction::whereNotNull('superseded_at')->count())->toBe(2)
        ->and(PayrollDeduction::whereNotNull('superseded_at')->pluck('status')->unique()->all())->toBe([PayrollDeduction::STATUS_DEDUCT]);

    // Absent again: a fresh row, while the superseded one stays.
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);

    expect(PayrollDeduction::where('date', '2026-09-01')->count())->toBe(2)
        ->and(PayrollDeduction::live()->where('date', '2026-09-01')->sole()->status)->toBe(PayrollDeduction::STATUS_PENDING);
});

// ------------------------------------------------------------------ deciding --

it('records who decided, when and why, and logs it', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);

    $row = $this->deductions->decide(PayrollDeduction::sole(), PayrollDeduction::STATUS_DEDUCT, 'No application');

    expect($row->decided_by)->toBe($this->admin->id)
        ->and($row->decided_at)->not->toBeNull()
        ->and($row->decision_note)->toBe('No application')
        ->and(ActivityLog::where('action', 'payroll.deduction_decided')->count())->toBe(1)
        ->and(ActivityLog::where('action', 'payroll.deductions_proposed')->count())->toBe(1);
});

it('will not forgive a day without a reason', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);

    expect(fn () => $this->deductions->decide(PayrollDeduction::sole(), PayrollDeduction::STATUS_WAIVE, '  '))
        ->toThrow(DomainRefusal::class, 'Say why');

    $row = $this->deductions->decide(PayrollDeduction::sole(), PayrollDeduction::STATUS_WAIVE, 'Was unwell, applied later');

    expect($row->status)->toBe(PayrollDeduction::STATUS_WAIVE);
});

it('turns an absent day into approved paid leave, and the balance drops', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);

    $row = $this->deductions->decide(PayrollDeduction::sole(), PayrollDeduction::STATUS_CONVERT, null, $this->casual->id);
    $leave = LeaveRequest::findOrFail($row->leave_request_id);

    expect($row->status)->toBe(PayrollDeduction::STATUS_CONVERT)
        ->and($row->leave_type_id)->toBe($this->casual->id)
        ->and($leave->isApproved())->toBeTrue()
        ->and($leave->from_date->toDateString())->toBe('2026-09-01')
        ->and($this->leave->used($this->ramesh, $this->casual))->toBe(1.0)
        ->and(StaffAttendance::where('staff_id', $this->ramesh->id)->whereDate('date', '2026-09-01')->value('status'))->toBe(Status::LEAVE);

    // Proposing again keeps the decision while the leave stands...
    expect($this->deductions->propose(2026, 9))->toBe(0)
        ->and(PayrollDeduction::live()->sole()->status)->toBe(PayrollDeduction::STATUS_CONVERT);

    // ...and brings the day back once the leave is cancelled.
    $this->leave->cancel($leave);
    $this->deductions->propose(2026, 9);

    expect(PayrollDeduction::live()->sole()->status)->toBe(PayrollDeduction::STATUS_PENDING);
});

it('turns a half day into half a day of leave', function () {
    markStaff($this->ramesh, '2026-09-02', Status::HALF_DAY);
    $this->deductions->propose(2026, 9);

    $row = $this->deductions->decide(PayrollDeduction::sole(), PayrollDeduction::STATUS_CONVERT, null, $this->casual->id);

    expect((string) LeaveRequest::findOrFail($row->leave_request_id)->days)->toBe('0.5')
        ->and($this->leave->used($this->ramesh, $this->casual))->toBe(0.5);
});

it('refuses to make a day leave without the balance, of an unpaid kind, or from a day that is already leave', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    approvedLeave($this->ramesh, $this->unpaid->id, '2026-09-03');
    $this->leave->allot($this->ramesh, $this->casual, 0);
    $this->deductions->propose(2026, 9);

    $absent = PayrollDeduction::where('reason', 'absent')->sole();
    $lwp = PayrollDeduction::where('reason', 'lwp')->sole();

    expect(fn () => $this->deductions->decide($absent, PayrollDeduction::STATUS_CONVERT, null, $this->casual->id))->toThrow(DomainRefusal::class, 'no Casual leave left')
        ->and(fn () => $this->deductions->decide($absent, PayrollDeduction::STATUS_CONVERT, null, $this->unpaid->id))->toThrow(DomainRefusal::class, 'unpaid')
        ->and(fn () => $this->deductions->decide($absent, PayrollDeduction::STATUS_CONVERT))->toThrow(DomainRefusal::class, 'Choose the kind')
        ->and(fn () => $this->deductions->decide($lwp, PayrollDeduction::STATUS_CONVERT, null, $this->casual->id))->toThrow(DomainRefusal::class, 'already leave')
        ->and($absent->fresh()->status)->toBe(PayrollDeduction::STATUS_PENDING)
        ->and(LeaveRequest::where('leave_type_id', $this->casual->id)->count())->toBe(0);
});

it('will not decide a superseded row or change a day that was made leave', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    markStaff($this->ramesh, '2026-09-02', Status::ABSENT);
    $this->deductions->propose(2026, 9);

    $first = PayrollDeduction::whereDate('date', '2026-09-01')->sole();
    $second = PayrollDeduction::whereDate('date', '2026-09-02')->sole();

    markStaff($this->ramesh, '2026-09-01', Status::PRESENT);
    $this->deductions->propose(2026, 9);

    $this->deductions->decide($second, PayrollDeduction::STATUS_CONVERT, null, $this->casual->id);

    expect(fn () => $this->deductions->decide($first, PayrollDeduction::STATUS_DEDUCT))->toThrow(DomainRefusal::class, 'changed after')
        ->and(fn () => $this->deductions->decide($second, PayrollDeduction::STATUS_DEDUCT))->toThrow(DomainRefusal::class, 'made leave');
});

it('approves every pending day at once, for everybody or one person', function () {
    $sunita = $this->payrollStaff(['first_name' => 'Sunita']);
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    markStaff($this->ramesh, '2026-09-02', Status::HALF_DAY);
    markStaff($sunita, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);

    $this->deductions->decide(PayrollDeduction::where('staff_id', $this->ramesh->id)->whereDate('date', '2026-09-02')->sole(), PayrollDeduction::STATUS_WAIVE, 'Doctor');

    expect($this->deductions->decideAll(2026, 9, $sunita->id))->toBe(1)
        ->and($this->deductions->pendingDays($this->ramesh, '2026-09-01', '2026-09-30'))->toBe('1.0')
        ->and($this->deductions->decideAll(2026, 9))->toBe(1)
        ->and($this->deductions->decideAll(2026, 9))->toBe(0)
        ->and($this->deductions->approvedDays($this->ramesh, '2026-09-01', '2026-09-30'))->toBe('1.0')
        ->and($this->deductions->pendingDays($this->ramesh, '2026-09-01', '2026-09-30'))->toBe('0.0')
        ->and($this->deductions->approvedDays($sunita, '2026-09-01', '2026-09-30'))->toBe('1.0')
        ->and(PayrollDeduction::where('status', 'deduct')->whereNull('decided_by')->count())->toBe(0);
});

it('counts only live rows in the approved and pending days', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);
    $this->deductions->decideAll(2026, 9);

    markStaff($this->ramesh, '2026-09-01', Status::PRESENT);
    $this->deductions->propose(2026, 9);

    expect($this->deductions->approvedDays($this->ramesh, '2026-09-01', '2026-09-30'))->toBe('0.0');
});

it('freezes the month once its salary is approved', function () {
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);
    $row = PayrollDeduction::sole();

    PayrollRun::factory()->month(2026, 9)->create(['status' => PayrollRun::STATUS_APPROVED]);

    expect(fn () => $this->deductions->decide($row, PayrollDeduction::STATUS_DEDUCT))->toThrow(DomainRefusal::class, 'already approved')
        ->and(fn () => $this->deductions->decideAll(2026, 9))->toThrow(DomainRefusal::class, 'already approved')
        ->and(fn () => $this->deductions->propose(2026, 9))->toThrow(DomainRefusal::class, 'already approved')
        ->and($this->deductions->isLocked(2026, 10))->toBeFalse();
});

// ----------------------------------------------------------------- estimates --

it('estimates a day at the earned gross it takes off, by the day basis', function () {
    $this->salaryFor($this->ramesh, ['BASIC' => '30000'], ['effective_from' => '2026-04-01']);
    markStaff($this->ramesh, '2026-09-01', Status::ABSENT);
    markStaff($this->ramesh, '2026-09-02', Status::HALF_DAY);
    $nobody = $this->payrollStaff(['first_name' => 'Nobody']);
    markStaff($nobody, '2026-09-01', Status::ABSENT);
    $this->deductions->propose(2026, 9);

    // Found by staff and day, not by insert order: propose() does not
    // promise which staff member it writes first.
    $rows = PayrollDeduction::query()->get();
    $estimates = $this->deductions->estimates($rows);
    $row = fn ($staff, string $date) => $rows->first(fn ($r) => $r->staff_id === $staff->id && $r->date->toDateString() === $date);

    // September has 30 days: ₹30,000 / 30 = ₹1,000 a day.
    expect($rows)->toHaveCount(3)
        ->and($estimates[$row($this->ramesh, '2026-09-01')->id])->toBe('1000.00')
        ->and($estimates[$row($this->ramesh, '2026-09-02')->id])->toBe('500.00')
        ->and($estimates[$row($nobody, '2026-09-01')->id])->toBeNull();

    // Fixed 30 days in a 31-day month is the same ₹1,000.
    app(PayrollSettingsService::class)->save(['day_basis' => 'fixed_30'], '2026-04-01');
    $structure = $this->ramesh->salaryStructures()->first();

    expect($this->deductions->estimate($structure, Carbon::parse('2026-10-31')->toImmutable(), '1.0'))->toBe('1000.00');
});

it('refuses a month that is not one', function () {
    $this->deductions->propose(2026, 13);
})->throws(InvalidArgumentException::class);
