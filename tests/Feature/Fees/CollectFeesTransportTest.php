<?php

use App\Livewire\Fees\CollectFees;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| "Transport fees" on Collect fees (owner 2026-11-16): each student's own
| transport fee, typed a month at a time for 12 months, shown in the fees as
| ONE line with the total, collected through the normal Collect, posted to
| its own "Transport fees" income ledger in Accounts, and taken off with a
| reason while unpaid. The three student actions sit in one row.
|
| The fixture: Class V, quarterly from 20 Apr 2026, Tuition 40,000 a year.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
    $this->setUpAccounts();

    $session = AcademicSession::query()->where('is_current', true)->firstOrFail();
    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $session, '2026-04-20', graceDays: 7);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Aarav', 'last_name' => 'Sharma', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $session->id,
        'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE',
    ]);

    $ledger->raiseDemands($ledger->assign($this->student, $version), '2026-04-01');

    $this->accountant = $this->userWithRole('accountant');
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.collect:add', 'fees.transport'], true);
});

function trScreen(): Testable
{
    return Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-10')
        ->call('collectFor', test()->student->id);
}

/** @return Collection<int, FeeDemand> the student's live transport lines */
function trLines()
{
    $head = FeeHead::query()->where('system_key', 'transport_fees')->value('id');

    return FeeDemand::query()
        ->where('student_id', test()->student->id)
        ->where('fee_head_id', $head)
        ->where('status', '!=', FeeDemand::CANCELLED)
        ->get();
}

it('shows the three student actions in one row, Transport fees only with its own tick', function () {
    $this->actingAs($this->accountant);

    trScreen()
        ->assertSeeHtml('dusk="fee-actions-buttons"')
        ->assertSeeHtml('dusk="open-transport"');

    // Fee setup's Add no longer opens it (owner, 2026-12-22): fees.transport does.
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.setup:add', 'fees.setup:delete'], true);
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.transport'], false);
    $this->actingAs($this->accountant->fresh());

    trScreen()
        ->assertDontSeeHtml('dusk="open-transport"')
        ->call('openTransport')
        ->assertSet('transportOpen', false);
});

it('adds a month\'s fee times 12 as one line with the total', function () {
    $this->actingAs($this->accountant);

    trScreen()
        ->call('openTransport')
        ->assertSet('transportMonths', '12')
        ->set('transportMonthly', '800')
        ->assertSeeHtml('dusk="transport-total"')
        ->assertSee('₹9,600.00')
        ->set('transportNote', 'Route 3')
        ->call('saveTransport')
        ->assertHasNoErrors()
        ->assertSet('transportOpen', false)
        ->assertSee('a month × 12 months · Route 3')
        // One line a year: the button goes.
        ->assertDontSeeHtml('dusk="open-transport"');

    $lines = trLines();
    expect($lines)->toHaveCount(1)
        ->and((float) $lines->first()->gross_amount)->toBe(9600.0)
        ->and(FeeHead::query()->where('system_key', 'transport_fees')->value('name'))->toBe('Transport fees');
});

it('takes fewer months for a student who starts later', function () {
    $this->actingAs($this->accountant);

    trScreen()
        ->call('openTransport')
        ->set('transportMonthly', '1000')
        ->set('transportMonths', '7')
        ->call('saveTransport')
        ->assertHasNoErrors();

    expect((float) trLines()->first()->gross_amount)->toBe(7000.0);
});

it('refuses a missing amount and more than 12 months', function () {
    $this->actingAs($this->accountant);

    trScreen()
        ->call('openTransport')
        ->set('transportMonths', '13')
        ->call('saveTransport')
        ->assertHasErrors(['transportMonthly', 'transportMonths']);

    expect(trLines())->toHaveCount(0);
});

it('is collected through the normal Collect and posts to the Transport fees ledger', function () {
    $this->actingAs($this->accountant);

    $screen = trScreen()
        ->call('openTransport')
        ->set('transportMonthly', '500')
        ->call('saveTransport')
        ->assertHasNoErrors();

    $id = (int) trLines()->first()->id;

    $screen
        ->set('selected', [$id])
        ->set('amount', '2000')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $receipt = FeeReceipt::query()->where('student_id', $this->student->id)->latest('id')->firstOrFail();
    expect((float) $receipt->total_amount)->toBe(2000.0)
        ->and($receipt->lines()->where('fee_demand_id', $id)->exists())->toBeTrue();

    $headId = (int) FeeHead::query()->where('system_key', 'transport_fees')->value('id');
    $ledger = $this->chart->ledgerForFeeHead($headId);
    $credited = collect($this->balances->movements([$ledger->id], '2026-04-01', '2027-03-31'))->sum(fn ($m) => -(float) $m['net']);

    expect($ledger->name)->toBe('Transport fees')
        ->and($credited)->toBe(2000.0);

    // Part paid: no Remove, and asking is refused.
    $screen
        ->assertDontSeeHtml('dusk="remove-transport-'.$id.'"')
        ->call('askRemoveTransport', $id)
        ->assertSet('transportRemoveId', null);
});

it('removes an unpaid line with a reason, through the app\'s own confirm', function () {
    $this->actingAs($this->accountant);

    $screen = trScreen()
        ->call('openTransport')
        ->set('transportMonthly', '800')
        ->call('saveTransport');

    $id = (int) trLines()->first()->id;

    $screen
        ->call('askRemoveTransport', $id)
        ->assertSet('transportRemoveId', $id)
        ->call('confirmRemoveTransport')
        ->assertHasErrors('transportRemoveReason')
        ->set('transportRemoveReason', 'Stopped using the bus')
        ->call('confirmRemoveTransport')
        ->assertHasNoErrors()
        ->assertSet('transportRemoveId', null)
        ->assertSeeHtml('dusk="open-transport"');

    expect(trLines())->toHaveCount(0);
});
