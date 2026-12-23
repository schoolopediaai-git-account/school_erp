<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\FeeReliefRequests;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeBillingRule;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\FeeReliefRequest;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\UserAbility;
use App\Notifications\FeeReliefDecided;
use App\Notifications\FeeReliefRequested;
use App\Services\FeeCollectionOrderService;
use App\Services\FeeLedgerService;
use App\Services\FeeReliefApprovalService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Waive off above the counter limit goes to the principal (owner,
| 2026-12-07). The limit is Fee setup -> Settings -> "Concession limit at
| the counter"; at 0 every waive off goes. Nothing is saved - not the
| payment either - until the principal approves; the principal and super
| admin hear of it on the bell and the dashboard, the asker hears back.
|
| The fixture: Class V, quarterly, Tuition 10,000 + Transport 2,000 a
| quarter. Today is 10 Apr 2026, nothing late. Default limit 5,000.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $fees = app(FeeStructureService::class);
    $this->feeLedger = app(FeeLedgerService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $fees->saveHead(['code' => 'TRN', 'name' => 'Transport', 'kind_code' => 'TRANSPORT']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000], ['head_code' => 'TRN', 'amount' => 8000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aarav', 'last_name' => 'Sharma', 'category_code' => 'GEN']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE']);
    $this->feeLedger->raiseDemands($this->feeLedger->assign($this->student, $version), '2026-04-01');

    // Every month at once: this is about the approval, not the order.
    app(FeeCollectionOrderService::class)->save(false);

    $this->accountant = $this->userWithRole('accountant');
    $this->accountant->update(['name' => 'Ravi Accountant']);
    app(PermissionService::class)->setMany($this->accountant->role, ['fees.collect:add', 'fees.concession:add'], true);
    $this->principal = $this->userWithRole('principal');
    $this->principal->update(['name' => 'Meena Principal']);
});

function fraScreen(): Testable
{
    return Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-10')
        ->call('collectFor', test()->student->id);
}

function fraWaived(Student $student): float
{
    return round(-1 * (float) FeeLedgerEntry::query()->where('student_id', $student->id)->where('type', FeeLedgerEntry::WAIVER)->sum('amount'), 2);
}

/** The accountant asks to waive 6,000 with a 42,000 payment: above the 5,000 limit. */
function fraAskAboveLimit(): Testable
{
    test()->actingAs(test()->accountant);

    return fraScreen()
        ->call('selectAll', true)
        ->set('waive', '6000')
        ->set('waiveReason', 'Flood hit the family')
        ->set('amount', '42000')
        ->call('collect')
        ->call('confirmCollect');
}

// ------------------------------------------------------------ asking

it('sends the accountant’s waive off above the limit to the principal, and saves nothing', function () {
    fraAskAboveLimit()->assertHasNoErrors();

    $request = FeeReliefRequest::query()->sole();
    expect($request->status)->toBe(FeeReliefRequest::PENDING)
        ->and($request->kind)->toBe(FeeReliefRequest::COLLECT)
        ->and((float) $request->waive_amount)->toBe(6000.0)
        ->and($request->waive_reason)->toBe('Flood hit the family')
        ->and((int) $request->requested_by)->toBe($this->accountant->id)
        ->and($request->demand_ids)->not->toBeEmpty();

    // The whole collection waits: no waiver, no payment, no receipt.
    expect(fraWaived($this->student))->toBe(0.0)
        ->and(FeeLedgerEntry::query()->where('type', FeeLedgerEntry::PAYMENT)->count())->toBe(0)
        ->and(FeeReceipt::query()->count())->toBe(0)
        ->and($this->feeLedger->balanceOf($this->student))->toBe(48000.0);

    // The principal hears of it on the bell; the asker does not.
    $note = $this->principal->notifications()->sole();
    expect($note->type)->toBe(FeeReliefRequested::class)
        ->and($note->data['title'])->toContain('₹6,000.00')
        ->and($note->data['body'])->toContain('Aarav')->toContain('Ravi Accountant')
        ->and($note->data['url'])->toContain('/fees/approvals');
    expect($this->accountant->notifications()->count())->toBe(0);
});

it('saves a waive off under the limit at once, and the principal never waits', function () {
    $this->actingAs($this->accountant);
    fraScreen()->call('selectAll', true)
        ->set('waive', '3000')->set('waiveReason', 'Hardship')->set('amount', '45000')
        ->call('collect')->call('confirmCollect')->assertHasNoErrors();

    expect(fraWaived($this->student))->toBe(3000.0)
        ->and(FeeReliefRequest::query()->count())->toBe(0);

    // The principal's own waive off is never sent anywhere, above the limit too.
    $this->actingAs($this->principal);
    expect(app(FeeReliefApprovalService::class)->needsApproval($this->principal, $this->student, 40000))->toBeFalse();
});

it('sends every waive off at a limit of 0, and counts what waits so it cannot be split', function () {
    FeeBillingRule::query()->updateOrCreate([], ['counter_concession_limit' => 0]);
    $service = app(FeeReliefApprovalService::class);

    expect($service->needsApproval($this->accountant, $this->student, 1))->toBeTrue();

    FeeBillingRule::query()->updateOrCreate([], ['counter_concession_limit' => 5000]);
    fraAskAboveLimit();

    // 6,000 waits; 100 more would make 6,100 against 5,000.
    expect($service->reliefSoFar($this->student))->toBe(6000.0)
        ->and($service->needsApproval($this->accountant, $this->student, 100))->toBeTrue();
});

it('says so in the confirm box before anything is sent', function () {
    $this->actingAs($this->accountant);

    fraScreen()->call('selectAll', true)
        ->set('waive', '6000')->set('waiveReason', 'Flood')->set('amount', '42000')
        ->call('collect')
        ->assertSee('Send to the principal for')
        ->assertSee('Send for approval');
});

// ------------------------------------------------------------ deciding

it('posts the waive off on approval, and tells only the asker', function () {
    fraAskAboveLimit();
    $request = FeeReliefRequest::query()->sole();

    $this->actingAs($this->principal);
    Livewire::test(FeeReliefRequests::class)
        ->assertSee('Aarav')
        ->call('askApprove', $request->id)
        ->call('approve')
        ->assertHasNoErrors();

    expect($request->refresh()->status)->toBe(FeeReliefRequest::APPROVED)
        ->and((int) $request->decided_by)->toBe($this->principal->id)
        ->and(fraWaived($this->student))->toBe(6000.0)
        ->and(FeeReceipt::query()->count())->toBe(0);

    $note = $this->accountant->notifications()->sole();
    expect($note->type)->toBe(FeeReliefDecided::class)
        ->and($note->data['title'])->toStartWith('Approved');

    // Now the counter takes the payment.
    $this->actingAs($this->accountant);
    fraScreen()->call('selectAll', true)->set('amount', '42000')
        ->call('collect')->call('confirmCollect')->assertHasNoErrors();

    expect($this->feeLedger->balanceOf($this->student))->toBe(0.0);
});

it('refuses with a reason, posts nothing, and tells the asker why', function () {
    fraAskAboveLimit();
    $request = FeeReliefRequest::query()->sole();

    $this->actingAs($this->principal);
    Livewire::test(FeeReliefRequests::class)
        ->call('askRefuse', $request->id)
        ->call('refuse')
        ->assertHasErrors('refuseNote')
        ->set('refuseNote', 'Not eligible this year')
        ->call('refuse')
        ->assertHasNoErrors();

    expect($request->refresh()->status)->toBe(FeeReliefRequest::REFUSED)
        ->and($request->decision_note)->toBe('Not eligible this year')
        ->and(fraWaived($this->student))->toBe(0.0);

    expect($this->accountant->notifications()->sole()->data['body'])->toContain('Not eligible this year');

    // Decided once: a second approve is refused.
    expect(fn () => app(FeeReliefApprovalService::class)->approve($request, $this->principal))
        ->toThrow(DomainRefusal::class, 'already decided');
});

it('lets only the principal and super admin decide; the accountant sees their own', function () {
    fraAskAboveLimit();
    $request = FeeReliefRequest::query()->sole();

    $this->actingAs($this->accountant);
    Livewire::test(FeeReliefRequests::class)
        ->assertSee('Aarav')
        ->assertDontSeeHtml('dusk="relief-approve-'.$request->id.'"')
        ->call('askApprove', $request->id)
        ->assertForbidden();

    expect(fn () => app(FeeReliefApprovalService::class)->approve($request, $this->accountant))
        ->toThrow(DomainRefusal::class, 'Only the principal');

    // Another member of the counter does not see it.
    $other = $this->userWithRole('accountant');
    $this->actingAs($other);
    Livewire::test(FeeReliefRequests::class)->assertDontSee('Aarav');

    $this->actingAs($this->principal);
    Livewire::test(FeeReliefRequests::class)->assertSeeHtml('dusk="relief-approve-'.$request->id.'"');
});

// ------------------------------------------------------------ the dashboards

it('puts a waiting card on the principal’s dashboard and a sent card on the accountant’s', function () {
    fraAskAboveLimit();

    $this->actingAs($this->principal)->get('/dashboard')->assertOk()
        ->assertSee('Waive off approvals')
        ->assertSee('1 waiting for your approval')
        ->assertSee(route('fees.relief-requests', ['status' => 'pending']), false);

    $this->actingAs($this->accountant)->get('/dashboard')->assertOk()
        ->assertSee('Waive off sent to the principal')
        ->assertSee('Waiting ₹6,000.00 (1)', false)
        // The approvals card is the accountant's too (owner, 2026-12-23).
        ->assertSee('data-section="dashboard.relief-approvals"', false)
        ->assertSee('1 waiting for approval');
});

it('keeps the waive off approvals card off the director, and gives it by a tick', function () {
    fraAskAboveLimit();
    $director = $this->userWithRole('director');

    // The director may approve, but the card is not on their dashboard.
    expect(FeeReliefApprovalService::isApprover($director))->toBeTrue();
    $this->actingAs($director)->get('/dashboard')->assertOk()->assertDontSee('data-section="dashboard.relief-approvals"', false);

    // Ticked for this one person on Login access: there it is.
    UserAbility::create(['user_id' => $director->id, 'ability' => 'dashboard.relief-approvals', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $this->actingAs($director)->get('/dashboard')->assertOk()
        ->assertSee('data-section="dashboard.relief-approvals"', false)
        ->assertSee('1 waiting for your approval');

    // The app reads the same card.
    Sanctum::actingAs($director, Abilities::for($director));
    $this->getJson('/api/v1/dashboard')->assertOk()
        ->assertJsonPath('data.relief_approvals.waiting', 1)
        ->assertJsonPath('data.relief_approvals.can_approve', true);
});
