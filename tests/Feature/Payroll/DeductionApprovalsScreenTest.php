<?php

use App\Livewire\Payroll\DeductionApprovals;
use App\Models\LeaveRequest;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollRun;
use App\Models\Staff;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\Payroll\PayrollDeductionService;
use App\Support\Attendance\AttendanceStatus as Status;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Payroll -> Deduction approval: the principal's screen over
| PayrollDeductionService. September 2026, clock on 10 October 2026.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00'));
    $this->setUpPayroll();

    $this->principal = $this->payrollUser('principal');
    $this->actingAs($this->principal);

    $this->ramesh = $this->payrollStaff(['first_name' => 'Ramesh', 'last_name' => 'Kumar']);
    $this->sunita = $this->payrollStaff(['first_name' => 'Sunita', 'last_name' => 'Rao']);
    $this->salaryFor($this->ramesh, ['BASIC' => '30000'], ['effective_from' => '2026-04-01']);

    $leave = app(LeaveService::class);
    $this->casual = $leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 2, 'is_paid' => true, 'half_day_allowed' => true]);
    $leave->saveType(['code' => 'LWP', 'name' => 'Leave without pay', 'days_per_year' => null, 'is_paid' => false]);
    $leave->allotYear();

    $mark = fn (Staff $s, string $d, string $status) => app(AttendanceService::class)->markStaffDay($s, Carbon::parse($d), $status);
    $mark($this->ramesh, '2026-09-07', Status::ABSENT);
    $mark($this->ramesh, '2026-09-14', Status::ABSENT);
    $mark($this->sunita, '2026-09-28', Status::HALF_DAY);
});

function deductionScreen()
{
    return Livewire::withQueryParams(['month' => '2026-09'])->test(DeductionApprovals::class);
}

it('opens for the principal and stays shut for the accountant and a teacher', function () {
    $this->get(route('payroll.deductions'))->assertOk()->assertSee('Deduction approval');

    foreach (['accountant', 'teacher'] as $role) {
        $this->actingAs($this->payrollUser($role));
        $this->get(route('payroll.deductions'))->assertForbidden();
    }
});

it('refuses every action to somebody without the ability', function () {
    deductionScreen()->call('refresh');
    $row = PayrollDeduction::query()->first();

    $component = deductionScreen();
    $this->actingAs($this->payrollUser('accountant'));

    $component->call('cut', $row->id)->assertForbidden();

    expect($row->fresh()->status)->toBe(PayrollDeduction::STATUS_PENDING);
});

it('reads the register on Refresh and lists the waiting days with an estimate', function () {
    deductionScreen()
        ->assertSee('No days are waiting')
        ->call('refresh')
        ->assertDispatched('toast')
        ->assertSee('Ramesh Kumar')
        ->assertSee('07/09/2026')
        ->assertSee('Absent, no approved leave')
        ->assertSee('Sunita Rao')
        ->assertSee('Half day')
        ->assertSee('₹1,000')
        ->assertSee('No salary set')
        ->assertSee('Approve all');

    expect(PayrollDeduction::count())->toBe(3);
});

it('cuts a day with one press', function () {
    $component = deductionScreen()->call('refresh');
    $row = PayrollDeduction::where('staff_id', $this->ramesh->id)->whereDate('date', '2026-09-07')->sole();

    $component->call('cut', $row->id)->assertHasNoErrors();

    expect($row->fresh()->status)->toBe(PayrollDeduction::STATUS_DEDUCT)
        ->and($row->fresh()->decided_by)->toBe($this->principal->id);
});

it('forgives a day only with a reason, from its own dialog', function () {
    $component = deductionScreen()->call('refresh');
    $row = PayrollDeduction::where('staff_id', $this->ramesh->id)->whereDate('date', '2026-09-07')->sole();

    $component->call('startWaive', $row->id)
        ->assertSee('Forgive this day?')
        ->assertSee('about ₹1,000')
        ->call('waive')
        ->assertHasErrors('waiveNote')
        ->set('waiveNote', 'Was unwell, applied later')
        ->call('waive')
        ->assertHasNoErrors()
        ->assertSet('waivingId', null)
        ->assertDontSee('Forgive this day?');

    expect($row->fresh()->status)->toBe(PayrollDeduction::STATUS_WAIVE)
        ->and($row->fresh()->decision_note)->toBe('Was unwell, applied later');
});

it('makes a day leave of a kind picked from the leave types, and says so when the balance is gone', function () {
    $component = deductionScreen()->call('refresh');
    $first = PayrollDeduction::where('staff_id', $this->ramesh->id)->whereDate('date', '2026-09-07')->sole();
    $second = PayrollDeduction::where('staff_id', $this->ramesh->id)->whereDate('date', '2026-09-14')->sole();

    $component->call('startConvert', $first->id)
        ->assertSee('Count this day as leave?')
        ->assertSee('Casual leave — 2 left')
        ->assertDontSee('Leave without pay — ')
        ->call('convert')
        ->assertHasErrors('convertTypeId')
        ->set('convertTypeId', $this->casual->id)
        ->call('convert')
        ->assertHasNoErrors()
        // Decided, it leaves the waiting list and shows under Made leave.
        ->assertDontSee('07/09/2026')
        ->set('status', PayrollDeduction::STATUS_CONVERT)
        ->assertSee('Made leave · Casual leave')
        ->set('status', PayrollDeduction::STATUS_PENDING);

    expect($first->fresh()->status)->toBe(PayrollDeduction::STATUS_CONVERT)
        ->and(LeaveRequest::approved()->count())->toBe(1);

    // One CL left: the second converts too, a third would not.
    app(LeaveService::class)->allot($this->ramesh, $this->casual, 1);

    $component->call('startConvert', $second->id)
        ->set('convertTypeId', $this->casual->id)
        ->call('convert')
        ->assertHasErrors('convertTypeId');

    expect($second->fresh()->status)->toBe(PayrollDeduction::STATUS_PENDING);
});

it('approves every waiting day after its own confirmation', function () {
    deductionScreen()
        ->call('refresh')
        ->call('$set', 'confirmingAll', true)
        ->assertSee('Cut every waiting day?')
        ->assertSee('3 waiting days in September 2026')
        ->call('approveAll')
        ->assertSet('confirmingAll', false)
        ->assertSee('No days are waiting');

    expect(PayrollDeduction::where('status', PayrollDeduction::STATUS_DEDUCT)->count())->toBe(3);
});

it('filters by person and by decision, and steps the month', function () {
    $component = deductionScreen()->call('refresh');
    PayrollDeduction::where('staff_id', $this->sunita->id)->get()
        ->each(fn ($d) => app(PayrollDeductionService::class)->decide($d, PayrollDeduction::STATUS_DEDUCT));

    $component->set('staffId', $this->ramesh->id)
        ->set('status', DeductionApprovals::ALL)
        ->assertSee('Ramesh Kumar')
        ->assertDontSee('28/09/2026')
        ->set('staffId', null)
        ->set('status', PayrollDeduction::STATUS_DEDUCT)
        ->assertSee('28/09/2026')
        ->assertDontSee('07/09/2026')
        ->call('shiftMonth', 1)
        ->assertSet('month', '2026-10')
        ->assertSee('October 2026')
        ->assertDontSee('28/09/2026');
});

it('shows an approved month as frozen, with no decisions to press', function () {
    deductionScreen()->call('refresh');
    PayrollRun::factory()->month(2026, 9)->create(['status' => PayrollRun::STATUS_APPROVED]);

    deductionScreen()
        ->assertSee('The salary for September 2026 is approved.')
        ->assertDontSee('Approve all')
        ->assertDontSee('Make it leave')
        ->call('refresh')
        ->assertDispatched('toast', variant: 'error');
});

it('ignores a month in the address that is not one', function () {
    Livewire::withQueryParams(['month' => '2026-13', 'show' => 'nonsense'])
        ->test(DeductionApprovals::class)
        ->assertSet('month', '2026-10')
        ->assertSet('status', PayrollDeduction::STATUS_PENDING)
        ->assertOk();
});
