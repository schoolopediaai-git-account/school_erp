<?php

use App\Livewire\Fees\CollectFees;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Services\PreviousYearDuesService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| "Previous year fees" on Collect fees (owner 2026-10-24): last year's unpaid
| fees added to this year as one line, "Previous year pending fees
| (2025-26)", collected through the normal Collect at once or left owed, and
| removed with a reason while unpaid. The figures are PreviousYearDuesService's;
| this checks the screen asks for them and shows them.
|
| The fixture: Class V, quarterly from 20 Apr 2026, Tuition 40,000 a year.
| Today is 10 Apr 2026 - nothing is late, so no fine muddies the figures.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
    $this->setUpAccounts();
    $this->schoolId = $this->school->id;

    $this->session = AcademicSession::query()->where('is_current', true)->firstOrFail();
    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Aarav', 'last_name' => 'Sharma', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $this->five->id, 'status' => 'ACTIVE',
    ]);

    $ledger->raiseDemands($ledger->assign($this->student, $version), '2026-04-01');

    $this->accountant = $this->userWithRole('accountant');
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.collect:add', 'fees.previous_dues'], true);
});

/** The 2025-26 session, before this ERP's current one, with ₹4,500 still owed by the student. */
function pyLastYearOwing(string $amount = '4500'): AcademicSession
{
    $t = test();

    $last = AcademicSession::create([
        'school_id' => $t->schoolId, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    Enrollment::create([
        'school_id' => $t->schoolId, 'academic_session_id' => $last->id,
        'student_id' => $t->student->id, 'school_class_id' => $t->five->id, 'status' => 'ACTIVE',
    ]);

    $demand = FeeDemand::create([
        'school_id' => $t->schoolId,
        'academic_session_id' => $last->id,
        'student_id' => $t->student->id,
        'fee_assignment_id' => null,
        'fee_head_id' => FeeHead::query()->where('code', 'TUI')->value('id'),
        'instalment_seq' => 4,
        'fee_plan_instalment_id' => null,
        'due_date' => '2026-01-20',
        'grace_days' => 0,
        'gross_amount' => $amount,
        'status' => FeeDemand::OPEN,
    ]);

    app(FeeLedgerService::class)->post(FeeLedgerEntry::CHARGE, $demand, (float) $amount, '2026-01-20', 'Tuition, instalment 4');
    app(SchoolContext::class)->forget();

    return $last;
}

function pyScreen(): Testable
{
    return Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-10')
        ->call('collectFor', test()->student->id);
}

/** The student's previous-year line this session, or null. */
function pyLine(): ?array
{
    return app(PreviousYearDuesService::class)->lines(test()->student)[0] ?? null;
}

// ------------------------------------------------------------- the button

it('shows "Previous year fees" only with fees.previous_dues', function () {
    $this->actingAs($this->accountant);

    pyScreen()->assertSeeHtml('dusk="open-previous-dues"');

    app(PermissionService::class)->setMany($this->accountant->role, ['fees.previous_dues'], false);
    $this->actingAs($this->accountant->fresh());

    pyScreen()
        ->assertDontSeeHtml('dusk="open-previous-dues"')
        // Pressed from the console: refused on the server, nothing opens.
        ->call('openPreviousDues')
        ->assertSet('prevOpen', false);
});

// ------------------------------------------------------------ the drawer

it('suggests what the previous session still owes, ticked and filled in', function () {
    pyLastYearOwing('4500');
    $this->actingAs($this->accountant);

    pyScreen()
        ->call('openPreviousDues')
        ->assertSet('prevOpen', true)
        ->assertSet('prevCarry', true)
        ->assertSet('prevAmount', '4500.00')
        ->assertSet('prevYear', '2025-26')
        ->assertSeeHtml('dusk="previous-dues-suggestion"')
        ->assertSee('2025-26: ₹4,500.00 still owed')
        ->assertSee('Bring this forward')
        ->assertSee('Add to fees')
        ->assertSee('Cancel')
        // Unticked, it warns the old fees would be counted twice.
        ->set('prevCarry', false)
        ->assertSeeHtml('dusk="previous-dues-twice"')
        // Ticked again, the figure goes back to the suggestion.
        ->set('prevAmount', '100')
        ->set('prevCarry', true)
        ->assertSet('prevAmount', '4500.00');
});

it('asks for the amount and the year when there is no earlier session', function () {
    $this->actingAs($this->accountant);

    $screen = pyScreen()
        ->call('openPreviousDues')
        ->assertSet('prevCarry', false)
        ->assertSet('prevAmount', '')
        ->assertSet('prevYear', '')
        ->assertSeeHtml('dusk="previous-dues-no-session"')
        ->assertDontSeeHtml('dusk="previous-dues-suggestion"')
        // Nothing typed: both fields say what is missing.
        ->call('savePreviousDues')
        ->assertHasErrors(['prevAmount' => 'required', 'prevYear' => 'required'])
        ->set('prevAmount', '0')
        ->call('savePreviousDues')
        ->assertHasErrors(['prevAmount']);

    expect(pyLine())->toBeNull();

    $screen
        ->set('prevAmount', '1200')
        ->set('prevYear', '2024-25')
        ->set('prevNote', 'From the old register')
        ->call('savePreviousDues')
        ->assertHasNoErrors()
        ->assertSet('prevOpen', false)
        // At once in the list, named for its year; the amount is still typed.
        ->assertSee('Previous year pending fees (2024-25)')
        ->assertSee('From the old register')
        ->assertSet('amount', '0');

    $line = pyLine();
    expect($line)->not->toBeNull()
        ->and($line['for_year'])->toBe('2024-25')
        ->and((float) $line['amount'])->toBe(1200.0);
});

it('puts the service refusal on the field it is about', function () {
    $this->actingAs($this->accountant);

    pyScreen()
        ->call('openPreviousDues')
        ->set('prevAmount', '500')
        ->set('prevYear', '2024-25')
        ->call('savePreviousDues')
        ->assertHasNoErrors()
        // A second open line for the same year is refused.
        ->call('openPreviousDues')
        ->set('prevAmount', '300')
        ->set('prevYear', '2024-25')
        ->call('savePreviousDues')
        ->assertSet('prevOpen', true)
        ->assertHasErrors(['prevYear']);

    expect(app(PreviousYearDuesService::class)->lines($this->student))->toHaveCount(1);
});

// --------------------------------------------------------- collecting it

it('collects the new line through the normal Collect, on a receipt of its own lines', function () {
    pyLastYearOwing('4500');
    $this->actingAs($this->accountant);

    $screen = pyScreen()
        ->call('openPreviousDues')
        ->call('savePreviousDues')
        ->assertHasNoErrors()
        ->assertSee('Previous year pending fees (2025-26)');

    $id = (int) pyLine()['id'];

    // Brought forward: last year owes nothing now, so it is not counted twice.
    expect(app(PreviousYearDuesService::class)->suggestion($this->student)['amount'])->toBe('0.00');

    // Tick only that line, type what it owes, and Collect takes it.
    $screen
        ->set('selected', [$id])
        ->set('amount', '4500')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $receipt = FeeReceipt::query()->where('student_id', $this->student->id)->latest('id')->firstOrFail();

    expect((float) $receipt->total_amount)->toBe(4500.0)
        ->and($receipt->lines()->where('fee_demand_id', $id)->exists())->toBeTrue();

    $line = pyLine();
    expect((float) $line['paid'])->toBe(4500.0)
        ->and((float) $line['outstanding'])->toBe(0.0);

    // Paid: no Remove any more, and asking is refused.
    $screen
        ->assertDontSeeHtml('dusk="remove-previous-dues-'.$id.'"')
        ->call('askRemovePreviousDues', $id)
        ->assertSet('prevRemoveId', null);
});

// --------------------------------------------------------------- removing

it('removes an unpaid line with a reason, through the app\'s own confirm', function () {
    pyLastYearOwing('4500');
    $this->actingAs($this->accountant);

    $screen = pyScreen()
        ->call('openPreviousDues')
        ->call('savePreviousDues')
        ->assertHasNoErrors();

    $id = (int) pyLine()['id'];

    $screen
        ->assertSeeHtml('dusk="remove-previous-dues-'.$id.'"')
        ->call('askRemovePreviousDues', $id)
        ->assertSet('prevRemoveId', $id)
        ->assertSee('Remove previous year pending fees?')
        ->assertSee('₹4,500.00 for 2025-26 comes off')
        ->assertSee('brought forward from 2025-26 is owed there again')
        // No reason: refused, still asking.
        ->call('confirmRemovePreviousDues')
        ->assertHasErrors(['prevRemoveReason' => 'required'])
        ->assertSet('prevRemoveId', $id)
        ->set('prevRemoveReason', 'Added to the wrong student')
        ->call('confirmRemovePreviousDues')
        ->assertHasNoErrors()
        ->assertSet('prevRemoveId', null)
        ->assertDontSee('Previous year pending fees (2025-26)');

    expect(pyLine())->toBeNull()
        ->and(FeeDemand::query()->find($id)->status)->toBe(FeeDemand::CANCELLED);

    // The carry is undone: last year's line owes again, so it is suggested again.
    expect(app(PreviousYearDuesService::class)->suggestion($this->student)['amount'])->toBe('4500.00');
});

it('hides Remove and refuses it without fees.previous_dues', function () {
    $this->actingAs($this->accountant);

    pyScreen()
        ->call('openPreviousDues')
        ->set('prevAmount', '800')
        ->set('prevYear', '2024-25')
        ->call('savePreviousDues')
        ->assertHasNoErrors();

    $id = (int) pyLine()['id'];

    app(PermissionService::class)->setMany($this->accountant->role, ['fees.previous_dues'], false);
    $this->actingAs($this->accountant->fresh());

    pyScreen()
        // Still in the fees and collectable by anybody who can collect.
        ->assertSee('Previous year pending fees (2024-25)')
        ->assertSeeHtml('dusk="pick-'.$id.'"')
        ->assertDontSeeHtml('dusk="remove-previous-dues-'.$id.'"')
        ->call('askRemovePreviousDues', $id)
        ->assertSet('prevRemoveId', null);

    expect(pyLine())->not->toBeNull();
});
