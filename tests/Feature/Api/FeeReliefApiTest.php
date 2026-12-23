<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReliefRequest;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Notifications\FeeReliefDecided;
use App\Notifications\FeeReliefRequested;
use App\Services\FeeLedgerService;
use App\Services\FeeReliefApprovalService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SetsUpAccounts;

/*
| Waive off approvals on the app (director-app-contract.md 3): the list,
| Approve and Refuse, all through FeeReliefApprovalService - so the relief is
| posted and the asker told exactly as on Student fees -> Waive off approvals.
| Who decides is the fees.relief.approve tick (owner, 2026-12-11): the
| principal by default, the director, anybody the school ticks.
|
| The fixture: Class V A, quarterly, Tuition 10,000 a quarter. The accountant
| asks to waive 6,000, above the default 5,000 limit.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Roy', 'admission_no' => '1203', 'is_rte' => false]);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->student->id, 'school_class_id' => $five->id, 'section_id' => $section->id, 'status' => 'ACTIVE']);
    $ledger->raiseDemands($ledger->assign($this->student, $version), '2026-04-01');

    $this->accountant = $this->userWithRole('accountant');
    $this->accountant->update(['name' => 'Rita']);
    $this->principal = $this->userWithRole('principal');
    $this->principal->update(['name' => 'Meena']);
});

/** The accountant's request for 6,000 off, as Collect fees makes it. */
function frapiAsk(float $waive = 6000, float $concession = 0): FeeReliefRequest
{
    test()->actingAs(test()->accountant);
    $demands = FeeDemand::query()->where('student_id', test()->student->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

    return app(FeeReliefApprovalService::class)->request(
        test()->accountant, test()->student, FeeReliefRequest::COLLECT,
        $waive, $waive > 0 ? 'Father in hospital' : null,
        $concession, $concession > 0 ? 'Sibling' : null,
        $demands, '2026-04-10',
    );
}

/** A phone signed in as this user, with exactly what their token would carry. */
function frapiPhone(User $user): void
{
    Sanctum::actingAs($user, Abilities::granted($user));
}

function frapiWaived(Student $student): float
{
    return round(-1 * (float) FeeLedgerEntry::query()->where('student_id', $student->id)->where('type', FeeLedgerEntry::WAIVER)->sum('amount'), 2);
}

it('lists what waits, newest first, in the contract’s shape', function () {
    $first = frapiAsk();
    $second = frapiAsk(0, 300);

    frapiPhone($this->principal);

    $this->getJson('/api/v1/fees/relief-requests')
        ->assertOk()
        ->assertJsonPath('meta.pending', 2)
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 20)
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $second->id)
        ->assertJsonPath('data.0.kind', 'concession')
        ->assertJsonPath('data.0.kind_label', 'Concession')
        ->assertJsonPath('data.1.id', $first->id)
        ->assertJsonPath('data.1.kind', 'waive')
        ->assertJsonPath('data.1.kind_label', 'Waive off')
        ->assertJsonPath('data.1.student.name', 'Asha Roy')
        ->assertJsonPath('data.1.student.admission_no', '1203')
        ->assertJsonPath('data.1.student.class_section', 'Class V A')
        ->assertJsonPath('data.1.student.rte', false)
        ->assertJsonPath('data.1.lines.0.label', 'Waive off')
        ->assertJsonPath('data.1.lines.0.amount', 6000)
        ->assertJsonPath('data.1.amount', 6000)
        ->assertJsonPath('data.1.reason', 'Father in hospital')
        ->assertJsonPath('data.1.asked_by', 'Rita (Accountant)')
        ->assertJsonPath('data.1.asked_at', '2026-04-10T10:00:00+05:30')
        ->assertJsonPath('data.1.status', 'pending')
        ->assertJsonPath('data.1.status_label', 'Waiting')
        ->assertJsonPath('data.1.decided_by', null)
        ->assertJsonPath('data.1.decided_at', null)
        ->assertJsonPath('data.1.note', null)
        ->assertJsonStructure(['data' => [['id', 'kind', 'kind_label', 'student' => ['id', 'name', 'admission_no', 'class_section', 'rte'], 'lines', 'amount', 'reason', 'asked_by', 'asked_at', 'status', 'status_label', 'decided_by', 'decided_at', 'note']]]);

    // Decided ones are not in the default list, but are under all / their status.
    app(FeeReliefApprovalService::class)->refuse($first, $this->principal, 'Not this year');

    $this->getJson('/api/v1/fees/relief-requests')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.pending', 1);
    $this->getJson('/api/v1/fees/relief-requests?status=refused')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status_label', 'Refused')->assertJsonPath('data.0.decided_by', 'Meena')->assertJsonPath('data.0.note', 'Not this year');
    $this->getJson('/api/v1/fees/relief-requests?status=all')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/fees/relief-requests?status=nonsense')->assertUnprocessable();
});

it('lists approved and refused together under decided, newest decision first', function () {
    $refused = frapiAsk(6000);
    $approved = frapiAsk(500);
    $waiting = frapiAsk(0, 300);
    $service = app(FeeReliefApprovalService::class);

    $this->actingAs($this->principal);
    $service->approve($approved, $this->principal);
    $this->travel(5)->minutes();
    $service->refuse($refused, $this->principal, 'Not this year');

    frapiPhone($this->principal);
    $this->getJson('/api/v1/fees/relief-requests?status=decided')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $refused->id)
        ->assertJsonPath('data.0.status', 'refused')
        ->assertJsonPath('data.1.id', $approved->id)
        ->assertJsonPath('data.1.status', 'approved')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.pending', 1);

    expect($waiting->refresh()->status)->toBe(FeeReliefRequest::PENDING);
});

it('approves through the service: the waive off is posted and the asker told', function () {
    $request = frapiAsk();
    frapiPhone($this->principal);

    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/approve", ['note' => 'Fine'])
        ->assertOk()
        ->assertJsonPath('message', 'Approved.')
        ->assertJsonPath('data.id', $request->id)
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.status_label', 'Approved')
        ->assertJsonPath('data.decided_by', 'Meena')
        ->assertJsonPath('data.note', 'Fine');

    expect(frapiWaived($this->student))->toBe(6000.0)
        ->and($this->accountant->notifications()->sole()->type)->toBe(FeeReliefDecided::class);

    // An approval needs no note.
    $second = frapiAsk(500);
    frapiPhone($this->principal);
    $this->postJson("/api/v1/fees/relief-requests/{$second->id}/approve")->assertOk()->assertJsonPath('data.note', null);
});

it('refuses only with a note, and tells the asker why', function () {
    $request = frapiAsk();
    frapiPhone($this->principal);

    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/refuse")
        ->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/refuse", ['note' => 'no'])
        ->assertUnprocessable()->assertJsonValidationErrors('note');

    expect($request->refresh()->status)->toBe(FeeReliefRequest::PENDING);

    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/refuse", ['note' => 'Not eligible this year'])
        ->assertOk()
        ->assertJsonPath('message', 'Refused.')
        ->assertJsonPath('data.status', 'refused')
        ->assertJsonPath('data.note', 'Not eligible this year');

    expect(frapiWaived($this->student))->toBe(0.0)
        ->and($this->accountant->notifications()->sole()->data['body'])->toContain('Not eligible this year');
});

it('says a decided request was already decided, in the 422 envelope', function () {
    $request = frapiAsk();
    frapiPhone($this->principal);

    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/approve")->assertOk();

    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/approve")
        ->assertUnprocessable()->assertJsonPath('message', 'This request was already decided.');
    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/refuse", ['note' => 'Too late now'])
        ->assertUnprocessable()->assertJsonPath('message', 'This request was already decided.');

    expect(frapiWaived($this->student))->toBe(6000.0);
});

it('refuses a login without fees.relief.approve with 403, on every endpoint', function () {
    $request = frapiAsk();
    frapiPhone($this->accountant);

    expect(Abilities::allows($this->accountant, 'fees.relief.approve'))->toBeFalse();

    $this->getJson('/api/v1/fees/relief-requests')->assertForbidden();
    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/approve")->assertForbidden();
    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/refuse", ['note' => 'Not eligible'])->assertForbidden();

    expect($request->refresh()->status)->toBe(FeeReliefRequest::PENDING);
});

it('lets anybody ticked fees.relief.approve decide, and tells them of new requests', function () {
    $vice = $this->userWithRole('vice_principal');
    expect(FeeReliefApprovalService::isApprover($vice))->toBeFalse();

    app(PermissionService::class)->setMany($vice->role, ['fees.relief.approve'], true);
    expect(FeeReliefApprovalService::isApprover($vice->fresh()))->toBeTrue();

    $request = frapiAsk();

    // The bell: the principal and the ticked vice principal, not the asker.
    expect($vice->notifications()->sole()->type)->toBe(FeeReliefRequested::class)
        ->and($this->principal->notifications()->count())->toBe(1)
        ->and($this->accountant->notifications()->count())->toBe(0);

    frapiPhone($vice->fresh());
    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

    expect(frapiWaived($this->student))->toBe(6000.0);
});

it('lets the director decide out of the box', function () {
    $director = User::factory()->create(['role_id' => Role::query()->where('code', 'director')->value('id')]);
    $request = frapiAsk();

    expect($director->notifications()->count())->toBe(1);

    frapiPhone($director);
    $this->getJson('/api/v1/fees/relief-requests')->assertOk()->assertJsonPath('data.0.id', $request->id);
    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/refuse", ['note' => 'Ask again next month'])->assertOk();
});

it('keeps the principal deciding even on a role the school has edited', function () {
    // A principal role edited on Settings -> Permissions before the tick
    // existed has it from the migration; here, the edit keeps it.
    app(PermissionService::class)->setMany($this->principal->role, ['students.view'], true);
    expect(Abilities::allows($this->principal->fresh(), 'fees.relief.approve'))->toBeTrue();

    $request = frapiAsk();
    frapiPhone($this->principal->fresh());

    $this->postJson("/api/v1/fees/relief-requests/{$request->id}/approve")->assertOk();
});
