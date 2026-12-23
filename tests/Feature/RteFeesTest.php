<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Listeners\Accounts\RtePoster;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\FeeSettingsDrawer;
use App\Livewire\Fees\FeeSetup;
use App\Livewire\Fees\RteClaims;
use App\Livewire\Settings\SchoolProfile;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeStructureVersion;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\RteClaim;
use App\Models\RteRate;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentRteDemand;
use App\Services\Accounts\FinancialYearService;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeConcessionService;
use App\Services\FeeLedgerService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Services\RteClaimService;
use App\Services\RteService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| RTE fees, phase 1 (design §5.10, owner 2026-10-05).
|
| An RTE student's covered heads are billed like anybody's, then moved onto
| the government's claim by an rte_transfer entry: never a due, never fined,
| never on the receipt, and posted to the books as Dr RTE Receivable - Govt /
| Cr RTE Fee Income on the line's due date.
|
| The fixture: Class V, quarterly (20 Apr, 20 Jul, 20 Oct, 20 Jan), Tuition
| 40,000 a year (10,000 a quarter) and Transport 8,000 (2,000 a quarter).
| For each RTE student the four tuition instalments are ticked as paid by the
| government (as on Collect fees, one instalment at a time); transport is not.
| Today is 2 Oct 2026.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $this->fees = app(FeeStructureService::class);
    $this->feeLedger = app(FeeLedgerService::class);
    $this->calc = app(FeeCalculationService::class);
    $this->rte = app(RteService::class);

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->transport = $this->fees->saveHead(['code' => 'TRN', 'name' => 'Transport', 'kind_code' => 'TRANSPORT']);

    $plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $this->fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $this->version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($this->version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'TRN', 'amount' => 8000],
    ]);
    $this->fees->setScopes($this->version, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($this->version);

    $this->tickOnBill = [];

    /** A student in Class V; an RTE one gets the tuition instalments ticked when billed, unless $ticked is false. */
    $this->makeStudent = function (bool $rte, string $name = 'Ravi', bool $ticked = true): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Kumar',
            'category_code' => 'GEN', 'is_rte' => $rte,
        ]);

        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->five->id, 'status' => 'ACTIVE',
        ]);

        $this->tickOnBill[$student->id] = $rte && $ticked;

        return $student;
    };

    /** The student's tuition instalment ids, in order. */
    $this->tuitionLines = fn (Student $s) => FeeDemand::where('student_id', $s->id)->where('fee_head_id', $this->tuition->id)
        ->orderBy('instalment_seq')->pluck('id')->map(fn ($id) => (int) $id)->all();

    /** Tick these instalments (all tuition by default) as the government's, and save. */
    $this->tick = fn (Student $s, ?array $ids = null) => $this->rte->setCoverage($s, $ids ?? ($this->tuitionLines)($s), $this->session->id);

    $this->bill = function (Student $student): void {
        $assignment = $this->feeLedger->assign($student, FeeStructureVersion::findOrFail($this->version->id));
        $this->feeLedger->raiseDemands($assignment, '2026-04-01');

        if (($this->tickOnBill[$student->id] ?? false) && ! $this->rte->hasCoverage($student, $this->session->id)) {
            ($this->tick)($student);
        }
    };

    /** Standing rte_transfer total of a student. */
    $this->claimed = fn (Student $s) => round(-1 * (float) FeeLedgerEntry::query()
        ->where('student_id', $s->id)->where('type', FeeLedgerEntry::RTE_TRANSFER)
        ->whereDoesntHave('reversedBy')->sum('amount'), 2);

    $this->rteVouchers = fn () => Voucher::query()->where('source_type', 'fee_rte');
});

// ------------------------------------------------------------------ ledger

it('moves a covered head to the government claim when an RTE student is billed', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    $tuition = FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->tuition->id)->orderBy('instalment_seq')->get();

    expect($tuition)->toHaveCount(4);

    foreach ($tuition as $demand) {
        expect($demand->balance())->toEqual(0.0)
            ->and($this->calc->rteCovered($demand))->toEqual(10000.0);

        $entry = $demand->entries()->ofType(FeeLedgerEntry::RTE_TRANSFER)->sole();
        // Negative: the parent owes less. Dated the due date.
        expect((float) $entry->amount)->toEqual(-10000.0)
            ->and($entry->value_date->toDateString())->toBe($demand->due_date->toDateString());
    }

    // Transport is not covered: the parent owes it, and only it.
    expect(($this->claimed)($student))->toEqual(40000.0)
        ->and($this->feeLedger->balanceOf($student, $this->session->id))->toEqual(8000.0);

    $quote = $this->calc->quote($student, '2026-10-02', $this->session->id);
    expect(collect($quote['lines'])->pluck('head')->unique()->values()->all())->toBe(['Transport']);
});

it('posts nothing to accounts when a fee moves to the government claim: a claim is not income', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    expect(($this->claimed)($student))->toEqual(40000.0)
        ->and(($this->rteVouchers)()->count())->toBe(0)
        ->and($this->balances->balance($this->ledger('rte_receivable')->id))->toBe('0.00')
        ->and($this->balances->balance($this->ledger('rte_fee_income')->id))->toBe('0.00');
});

it('is idempotent: billing again or syncing again moves nothing', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    $entries = FeeLedgerEntry::count();
    $vouchers = Voucher::count();

    ($this->bill)($student);
    $done = $this->rte->sync($student, $this->session->id);
    $this->rte->sync($student, $this->session->id);

    expect($done['lines'])->toBe(0)
        ->and(FeeLedgerEntry::count())->toBe($entries)
        ->and(Voucher::count())->toBe($vouchers);
});

it('writes an rte_transfer only through rteTransfer, and never edits one', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);
    $demand = FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->tuition->id)->first();

    expect(fn () => $this->feeLedger->post(FeeLedgerEntry::RTE_TRANSFER, $demand, 100))->toThrow(DomainRefusal::class);
    expect(fn () => $this->feeLedger->rteTransfer($demand, -5))->toThrow(DomainRefusal::class);

    $entry = $demand->entries()->ofType(FeeLedgerEntry::RTE_TRANSFER)->first();
    expect(fn () => $entry->update(['amount' => -1]))->toThrow(LedgerIsAppendOnly::class);
    expect(fn () => $entry->delete())->toThrow(LedgerIsAppendOnly::class);
});

it('caps the claim at the government rate in instalment order, the rest a shortfall concession', function () {
    $this->rte->setRate('25000');
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    $lines = FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->tuition->id)->orderBy('instalment_seq')->get()
        ->map(fn (FeeDemand $d) => [$this->calc->rteCovered($d), $this->calc->rteShortfall($d), $d->balance()])
        ->all();

    expect($lines)->toBe([
        [10000.0, 0.0, 0.0],
        [10000.0, 0.0, 0.0],
        [5000.0, 5000.0, 0.0],
        [0.0, 10000.0, 0.0],
    ]);

    $shortfall = FeeLedgerEntry::where('student_id', $student->id)->where('reference_type', FeeLedgerEntry::REF_RTE_SHORTFALL)->get();
    expect($shortfall->every(fn ($e) => $e->type === FeeLedgerEntry::CONCESSION && $e->reason === 'RTE: government rate below fee'))->toBeTrue();

    // A rule's refresh (the counter, the nightly fine run) never takes the shortfall back.
    $this->calc->refresh($student, '2026-10-02', $this->session->id);
    expect(round(collect(FeeDemand::where('student_id', $student->id)->get())->sum(fn ($d) => $this->calc->rteShortfall($d)), 2))->toEqual(15000.0)
        ->and($this->feeLedger->balanceOf($student, $this->session->id))->toBeGreaterThanOrEqual(8000.0);

    expect(($this->claimed)($student))->toEqual(25000.0);
});

it('works the claim out again when the rate changes after billing', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);
    expect(($this->claimed)($student))->toEqual(40000.0);

    $this->rte->setRate('25000');
    $done = $this->rte->sync($student, $this->session->id);

    expect(($this->claimed)($student))->toEqual(25000.0)
        ->and($done['shortfall'])->toEqual(15000.0)
        ->and($this->feeLedger->balanceOf($student, $this->session->id))->toEqual(8000.0);
});

it('moves the fee back to the parent when the student is taken off RTE', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    app(StudentService::class)->updateDetails($student, ['is_rte' => false]);

    expect(($this->claimed)($student))->toEqual(0.0)
        ->and($this->feeLedger->balanceOf($student, $this->session->id))->toEqual(48000.0);

    expect(($this->rteVouchers)()->count())->toBe(0);

    // Marked RTE again: nothing comes back by itself - the ticks went with
    // the flag, and the school ticks the instalments again.
    app(StudentService::class)->updateDetails($student->refresh(), ['is_rte' => true]);
    expect(($this->claimed)($student))->toEqual(0.0)
        ->and($this->rte->coveredDemandIds($student, $this->session->id))->toBe([]);

    ($this->tick)($student->refresh());
    expect(($this->claimed)($student))->toEqual(40000.0);
});

it('reverses the transfer when the bill line is cancelled', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    $assignment = FeeAssignment::where('student_id', $student->id)->firstOrFail();
    $this->feeLedger->cancelAssignment($assignment, 'Wrong class');

    expect(($this->claimed)($student))->toEqual(0.0);
});

it('marks RTE in a locked month too, since nothing goes to the books', function () {
    $student = ($this->makeStudent)(true, 'Ravi', false);
    ($this->bill)($student);

    app(FinancialYearService::class)->lockMonth('2026-04-01');

    ($this->tick)($student);

    expect(($this->claimed)($student))->toEqual(40000.0)
        ->and(($this->rteVouchers)()->count())->toBe(0);
});

it('cancels a claim voucher an older version posted when the transfer is undone, today when its month is locked', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    // As the old rule posted it: Dr RTE Receivable / Cr RTE Fee Income on the due date.
    $entry = FeeLedgerEntry::where('student_id', $student->id)->where('type', FeeLedgerEntry::RTE_TRANSFER)->orderBy('id')->first();
    $this->posting->post([
        'type' => Voucher::JOURNAL,
        'voucher_date' => $entry->value_date->toDateString(),
        'narration' => 'RTE claim',
        'source_key' => RtePoster::transferKey($entry->id),
        'source_type' => 'fee_rte',
        'source_id' => $entry->id,
    ], [
        ['ledger' => 'rte_receivable', 'debit' => '10000.00'],
        ['ledger' => 'rte_fee_income', 'credit' => '10000.00'],
    ]);
    app(FinancialYearService::class)->lockMonth('2026-04-01');

    app(StudentService::class)->updateDetails($student, ['is_rte' => false]);

    $old = ($this->rteVouchers)()->whereNull('reversal_of_id')->sole();
    expect($old->status)->toBe(Voucher::CANCELLED)
        ->and($old->reversal->voucher_date->toDateString())->toBe('2026-10-02')
        ->and($this->balances->balance($this->ledger('rte_fee_income')->id))->toBe('0.00');
});

it('moves one instalment to RTE from its row, and Undo moves back only it', function () {
    $student = ($this->makeStudent)(true, 'Ravi', false);
    ($this->bill)($student);
    [$q1, $q2, $q3] = ($this->tuitionLines)($student);

    $screen = Livewire::test(CollectFees::class)
        ->call('collectFor', $student->id)
        ->assertSee('Nothing is on RTE yet.')
        ->assertSee('Govt pays (RTE)')
        ->assertSee('Government pays ₹0.00 of ₹48,000.00 this session', false)
        ->call('rteMark', $q1)
        ->call('rteMark', $q2)
        ->assertSet('amount', '0')
        ->assertSee('Government pays ₹20,000.00 of ₹48,000.00 this session · ₹20,000.00 due so far', false)
        ->assertDontSee('Nothing is on RTE yet.')
        ->assertSee('Undo');

    expect(($this->claimed)($student))->toEqual(20000.0)
        ->and(FeeDemand::find($q1)->balance())->toEqual(0.0)
        ->and(FeeDemand::find($q3)->balance())->toEqual(10000.0)
        ->and(($this->rteVouchers)()->count())->toBe(0)
        ->and($this->feeLedger->balanceOf($student, $this->session->id))->toEqual(28000.0);

    // Pressed again on a row already on RTE: nothing moves.
    $entries = FeeLedgerEntry::count();
    $screen->call('rteMark', $q1);
    expect(FeeLedgerEntry::count())->toBe($entries);

    // Undo on Q2, behind a confirmation: Q2 alone goes back to the parent.
    $screen->call('askRteUndo', $q2)
        ->assertSet('rteConfirm', ['kind' => 'undo', 'id' => $q2])
        ->assertSee('Undo RTE on this instalment?')
        ->call('confirmRte')
        ->assertSet('rteConfirm', null);

    expect(($this->claimed)($student))->toEqual(10000.0)
        ->and(FeeDemand::find($q2)->balance())->toEqual(10000.0);

    // Cancel on the dialog moves nothing.
    $screen->call('askRteUndo', $q1)->call('cancelRte');
    expect(($this->claimed)($student))->toEqual(10000.0);
});

it('marks the ticked rows as RTE in bulk, skipping one the parent paid on and saying so', function () {
    $student = ($this->makeStudent)(true, 'Ravi', false);
    ($this->bill)($student);
    [$q1, $q2, $q3, $q4] = ($this->tuitionLines)($student);

    // The parent pays part of the first quarter's tuition.
    app(FeeCollectionService::class)->collect($student, 3000, ['mode_code' => 'CASH', 'demand_ids' => [$q1]]);

    Livewire::test(CollectFees::class)
        ->call('collectFor', $student->id)
        ->assertSee('Paid by parent')
        ->set('selected', [$q1, $q2, $q3, $q4])
        ->assertSee('Govt pays (RTE) · 3')
        ->call('askRteBulk')
        ->assertSee('Move 3 instalments (₹30,000.00) to the government claim? The parent will owe nothing for them', false)
        ->assertSee('Skipped: Tuition, instalment 1 (paid by the parent).')
        ->call('confirmRte')
        ->assertDispatched('toast', message: '3 instalments (₹30,000.00) moved to the government claim. 1 skipped: Tuition, instalment 1: paid by the parent - refund first.')
        ->assertSet('selected', []);

    expect(($this->claimed)($student))->toEqual(30000.0)
        ->and($this->rte->coveredDemandIds($student, $this->session->id))->toBe([$q2, $q3, $q4])
        ->and(FeeDemand::find($q1)->balance())->toBeGreaterThan(0.0); // still the parent's, fine and all

    // The service names what it skipped, and why.
    $again = $this->rte->addCoverage($student, [$q1, $q2], $this->session->id);
    expect($again['moved'])->toBe(0)
        ->and($again['skipped'])->toBe(['Tuition, instalment 1: paid by the parent - refund first', 'Tuition, instalment 2: already paid by the government']);
});

it('moves a bulk selection in a locked month too, posting nothing to the books', function () {
    $student = ($this->makeStudent)(true, 'Ravi', false);
    ($this->bill)($student);
    $lines = ($this->tuitionLines)($student);

    app(FinancialYearService::class)->lockMonth('2026-04-01');

    Livewire::test(CollectFees::class)
        ->call('collectFor', $student->id)
        ->set('selected', $lines)
        ->call('askRteBulk')
        ->call('confirmRte')
        ->assertNotDispatched('toast', fn ($name, $params) => ($params['variant'] ?? null) === 'error');

    expect($this->rte->coveredDemandIds($student, $this->session->id))->toBe($lines)
        ->and(($this->rteVouchers)()->count())->toBe(0);
});

it('takes the late fee off an overdue instalment moved to RTE', function () {
    $student = ($this->makeStudent)(true, 'Ravi', false);
    ($this->bill)($student);
    [$q1] = ($this->tuitionLines)($student);

    // The nightly run has charged the overdue quarter its late fee.
    $this->calc->refresh($student, '2026-10-02', $this->session->id);
    expect($this->calc->postedFine(FeeDemand::find($q1)))->toBeGreaterThan(0.0);
    $before = $this->calc->quote($student, now(), $this->session->id)['total'];

    $screen = Livewire::test(CollectFees::class)->call('collectFor', $student->id)->call('rteMark', $q1);

    $demand = FeeDemand::find($q1);
    $line = collect($this->calc->sheet($student, now(), $this->session->id)['lines'])->first(fn ($l) => $l['demand']->id === $q1);
    $after = $this->calc->quote($student, now(), $this->session->id)['total'];

    expect($this->calc->postedFine($demand))->toEqual(0.0)
        ->and($demand->balance())->toEqual(0.0)
        ->and($line['fine'])->toEqual(0.0)
        ->and($line['status'])->toBe('RTE')
        ->and($after)->toBeLessThan($before - 10000.0)
        ->and(FeeLedgerEntry::where('fee_demand_id', $q1)->where('type', FeeLedgerEntry::FINE)->whereDoesntHave('reversedBy')->exists())->toBeFalse();

    $screen->assertSet('amount', '0');
});

it('does not cover instalments billed after the ticks, and says how many are new', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);
    $claimed = ($this->claimed)($student);

    // As if the ticks were saved yesterday and the transport billed since.
    DB::table('student_rte_demands')->where('student_id', $student->id)->update(['created_at' => now()->subDay()]);
    ($this->bill)($student);

    expect(($this->claimed)($student))->toEqual($claimed);

    Livewire::test(CollectFees::class)
        ->call('choose', $student->id)
        ->assertSee('4 new instalments not marked.');
});

it('shows the table exactly as before for a student who is not RTE, and refuses ticks for one', function () {
    $student = ($this->makeStudent)(false);
    ($this->bill)($student);

    Livewire::test(CollectFees::class)
        ->call('collectFor', $student->id)
        ->assertDontSee('Govt pays (RTE)')
        ->assertDontSee('Mark selected as RTE')
        ->assertDontSee('Government pays');

    expect(fn () => $this->rte->setCoverage($student, ($this->tuitionLines)($student), $this->session->id))->toThrow(DomainRefusal::class);
});

it('shows the RTE state but no RTE buttons without fees.rte:edit, and refuses the actions', function () {
    $student = ($this->makeStudent)(true, 'Ravi', false);
    ($this->bill)($student);
    [$q1, $q2] = ($this->tuitionLines)($student);
    ($this->tick)($student, [$q1]);

    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->insert([
        ['role_id' => $role->id, 'ability' => 'fees.collect', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    $this->actingAs($this->userWithRole('clerk'));

    Livewire::test(CollectFees::class)
        ->call('choose', $student->id)
        ->assertSee('Paid by govt (RTE)')
        ->assertDontSee('Govt pays (RTE)')
        ->assertDontSee('dusk="rte-undo-', false)
        ->call('rteMark', $q2)
        ->assertDispatched('toast')
        ->call('askRteUndo', $q1)
        ->assertSet('rteConfirm', null);

    expect($this->rte->coveredDemandIds($student, $this->session->id))->toBe([$q1]);
});

it('gives fees.rte and fees.rte:edit to admin, principal and accountant by default', function () {
    foreach (['admin', 'principal', 'accountant'] as $role) {
        $abilities = Abilities::defaults($role);
        expect($abilities)->toContain('fees.rte')->toContain('fees.rte:edit');
    }

    expect(Abilities::defaults('clerk'))->not->toContain('fees.rte')
        ->and(Abilities::defaults('teacher'))->not->toContain('fees.rte:edit');
});

// ------------------------------------------------- dues, fines, receipts

it('keeps the RTE part out of dues, defaulters and aging', function () {
    $rteChild = ($this->makeStudent)(true, 'Ravi');
    $other = ($this->makeStudent)(false, 'Asha');
    ($this->bill)($rteChild);
    ($this->bill)($other);

    $reports = app(FeeReportService::class);
    $dues = $reports->dues([], '2026-10-02', $this->session->id)->keyBy('student_id');

    expect($dues[$rteChild->id]['balance'])->toEqual(8000.0)
        ->and($dues[$other->id]['balance'])->toEqual(48000.0);

    $defaulters = $reports->defaulters([], '2026-10-02', $this->session->id)->keyBy('student_id');
    // A defaulter for the transport alone - never the tuition.
    expect($defaulters[$rteChild->id]['balance'])->toEqual(8000.0);

    // Transport paid: the RTE child owes nothing, and is on no list at all.
    $total = $this->calc->quote($rteChild, '2026-10-02', $this->session->id)['total'];
    app(FeeCollectionService::class)->collect($rteChild, $total, ['mode_code' => 'CASH']);

    expect($reports->dues([], '2026-10-02', $this->session->id)->pluck('student_id'))->not->toContain($rteChild->id)
        ->and($reports->defaulters([], '2026-10-02', $this->session->id)->pluck('student_id'))->not->toContain($rteChild->id)
        ->and(collect($reports->aging($reports->defaulters([], '2026-10-02', $this->session->id)))->sum('count'))->toBe(1);
});

it('never charges a late fee on the RTE part', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    $this->calc->refresh($student, '2026-10-02', $this->session->id);

    $fines = FeeLedgerEntry::query()->where('student_id', $student->id)->where('type', FeeLedgerEntry::FINE)->with('demand')->get();

    expect($fines)->not->toBeEmpty()
        ->and($fines->every(fn ($f) => $f->demand->fee_head_id === $this->transport->id))->toBeTrue();
});

it('leaves the RTE part off the parent’s receipt', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);

    $total = $this->calc->quote($student, '2026-10-02', $this->session->id)['total'];
    $receipt = app(FeeCollectionService::class)->collect($student, $total, ['mode_code' => 'CASH']);

    expect($receipt->lines->pluck('head_name')->unique()->values()->all())->toBe(['Transport'])
        ->and((float) $receipt->total_amount)->toEqual($total)
        ->and(($this->claimed)($student))->toEqual(40000.0);
});

// ---------------------------------------------------------- collect fees

it('shows an RTE student clearly on Collect fees, and the parent’s due leaves the RTE part out', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);
    $due = $this->calc->quote($student, now(), $this->session->id)['total'];

    Livewire::test(CollectFees::class)
        ->call('collectFor', $student->id)
        ->assertSee('RTE')
        ->assertSee('Government pays ₹40,000.00 of ₹48,000.00 this session · ₹20,000.00 due so far', false)
        ->assertSee('Paid by govt (RTE)')
        ->assertSet('amount', '0');

    expect($due)->toBeLessThan(10000.0);
});

it('lists the student’s own instalments by head, and refuses another student’s', function () {
    $student = ($this->makeStudent)(true, 'Ravi', false);
    $other = ($this->makeStudent)(true, 'Meena', false);
    ($this->bill)($student);
    ($this->bill)($other);

    $heads = $this->rte->instalments($student, $this->session->id);
    expect(collect($heads)->pluck('name')->all())->toBe(['Transport', 'Tuition'])
        ->and(collect($heads)->every(fn ($h) => count($h['lines']) === 4))->toBeTrue()
        ->and(collect($heads)->flatMap(fn ($h) => $h['lines'])->every(fn ($l) => $l['state'] === 'DUE' && $l['tickable']))->toBeTrue();

    expect(fn () => $this->rte->setCoverage($student, [($this->tuitionLines)($other)[0]], $this->session->id))
        ->toThrow(DomainRefusal::class);

    // From the row: another student's line is simply not this student's.
    Livewire::test(CollectFees::class)
        ->call('choose', $student->id)
        ->call('rteMark', ($this->tuitionLines)($other)[0]);

    expect(($this->claimed)($student))->toEqual(0.0)->and(($this->claimed)($other))->toEqual(0.0);
});

it('offers no RTE rate or per-head RTE tick on Fee setup, only a pointer to School details in its settings', function () {
    Livewire::test(FeeSetup::class)
        ->assertDontSee('Covered under RTE')
        ->assertDontSee('Government rate per child')
        ->assertDontSee('Save rate');

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertDontSee('Covered under RTE')
        ->assertDontSee('Government rate per child')
        ->assertDontSee('Save rate')
        ->assertSeeHtml('dusk="rte-moved-note"')
        ->assertSee('RTE settings are on School details.')
        ->assertSee(route('settings.school'), escape: false);

    // Without School details the note stays, the link does not.
    $role = Role::query()->where('code', 'accountant')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['fees.setup'], true);
    app(PermissionService::class)->setMany($role, ['settings.school'], false);
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->userWithRole('accountant'));

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSee('RTE settings are on School details.')
        ->assertDontSee(route('settings.school'), escape: false);
});

it('saves the government rate on School details through RteService, and the claims follow at the new rate', function () {
    $student = ($this->makeStudent)(true);
    ($this->bill)($student);
    expect(($this->claimed)($student))->toEqual(40000.0);

    Livewire::test(SchoolProfile::class)
        ->assertSee('Government rate per child (₹ / year)')
        ->assertSee('For '.$this->session->name.', the session open in the header.')
        ->assertSet('rteRate', '')
        ->set('rteRate', '25,000')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('rteRate', '25,000');

    expect(RteRate::query()->where('academic_session_id', $this->session->id)->value('amount'))->toBe('25000.00')
        ->and(DB::table('activity_logs')->where('action', 'fee.rte.rate')->count())->toBe(1);

    // The same path as before: the next RTE save on Collect fees, or
    // fees:rte-sync, works the claim out at the new rate.
    $this->artisan('fees:rte-sync')->assertSuccessful();

    expect(($this->claimed)($student))->toEqual(25000.0)
        ->and(round(collect(FeeDemand::where('student_id', $student->id)->get())->sum(fn ($d) => $this->calc->rteShortfall($d)), 2))->toEqual(15000.0)
        ->and($this->feeLedger->balanceOf($student, $this->session->id))->toEqual(8000.0);

    // Save details again with the rate untouched: no new rate entry.
    Livewire::test(SchoolProfile::class)->call('save')->assertHasNoErrors();
    expect(DB::table('activity_logs')->where('action', 'fee.rte.rate')->count())->toBe(1);

    // Blank is no limit.
    Livewire::test(SchoolProfile::class)->set('rteRate', '')->call('save')->assertHasNoErrors();
    expect($this->rte->rate($this->session->id))->toBeNull();
});

it('refuses a rate that is not a number, and then saves none of the details either', function (string $typed) {
    $this->rte->setRate('20000');
    $name = School::query()->value('name');

    Livewire::test(SchoolProfile::class)
        ->set('form.name', 'Renamed School')
        ->set('rteRate', $typed)
        ->call('save')
        ->assertHasErrors('rteRate');

    expect($this->rte->rate($this->session->id))->toEqual(20000.0)
        ->and(School::query()->value('name'))->toBe($name);
})->with(['abc', '-5', '99999999']);

it('takes no rate from a role that may only view School details', function () {
    $role = Role::query()->where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['settings.school'], true);
    $permissions->setMany($role, PageActions::forPages(['settings.school']), false);
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->userWithRole('vice_principal'));

    Livewire::test(SchoolProfile::class)
        ->assertDontSee('Save details')
        ->set('rteRate', '15000')
        ->call('save');

    expect(RteRate::query()->count())->toBe(0);
});

// ---------------------------------------------------------- claim register

it('lists the claim per RTE student, with totals over every page, filters and an export', function () {
    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = ($this->makeStudent)(true, 'Ravi');
    $b = ($this->makeStudent)(true, 'Meena');
    $c = ($this->makeStudent)(false, 'Asha');
    ($this->bill)($a);
    ($this->bill)($b);
    ($this->bill)($c);
    $this->rte->setRate('30000');
    $this->rte->sync($b, $this->session->id);
    // An RTE child in another class, not billed.
    $d = ($this->makeStudent)(true, 'Zoya');
    Enrollment::where('student_id', $d->id)->update(['school_class_id' => $six->id]);

    $register = app(RteClaimService::class)->register($this->session->id);

    expect($register['totals'])->toBe(['students' => 3, 'instalments' => 8, 'covered' => 80000.0, 'claim' => 70000.0, 'shortfall' => 10000.0])
        ->and($register['status'])->toBe('Draft')
        ->and(RteClaim::where('academic_session_id', $this->session->id)->value('status'))->toBe('draft');

    $five = app(RteClaimService::class)->register($this->session->id, ['class' => $this->five->id]);
    expect($five['totals']['students'])->toBe(2);

    Livewire::test(RteClaims::class)
        ->assertSee('Ravi Kumar')
        ->assertSee('Zoya Kumar')
        ->assertDontSee('Asha Kumar')
        ->assertSee('70,000')
        ->set('class', $six->id)
        ->assertSee('Zoya Kumar')
        ->assertDontSee('Ravi Kumar')
        ->call('export')
        ->assertFileDownloaded();
});

it('opens one student’s instalments in a drawer, and only theirs', function () {
    $a = ($this->makeStudent)(true, 'Ravi', false);
    $b = ($this->makeStudent)(true, 'Meena');
    ($this->bill)($a);
    ($this->bill)($b);
    [$q1, $q2] = ($this->tuitionLines)($a);
    ($this->tick)($a, [$q1, $q2]);

    $detail = app(RteClaimService::class)->studentDetail($this->session->id, $a->id);

    expect($detail['covered'])->toHaveCount(2)
        ->and($detail['parent'])->toHaveCount(6)
        ->and($detail['totals']['claim'])->toEqual(20000.0)
        ->and($detail['totals']['parent'])->toEqual(28000.0)
        ->and($detail['covered'][0]['marked_by'])->toBe($this->admin->name);

    $page = Livewire::test(RteClaims::class)
        ->assertSee('Ravi Kumar')
        ->call('showStudent', $a->id)
        ->assertSet('show', $a->id)
        ->assertSee('Paid by the government (RTE)')
        ->assertSee('With the parent')
        ->assertSee('Open in Collect fees')
        ->assertSee(route('fees.collect', ['class' => $this->five->id, 'student' => $a->id, 'view' => 'details']));

    $page->call('closeDetail')->assertSet('show', null)->assertDontSee('With the parent');
});

it('narrows the register, its totals and its export by class and section', function () {
    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = ($this->makeStudent)(true, 'Ravi');
    ($this->bill)($a);
    $d = ($this->makeStudent)(true, 'Zoya');
    Enrollment::where('student_id', $d->id)->update(['school_class_id' => $six->id]);

    $all = app(RteClaimService::class)->register($this->session->id);
    $five = app(RteClaimService::class)->register($this->session->id, ['class' => $this->five->id]);
    $sixth = app(RteClaimService::class)->register($this->session->id, ['class' => $six->id]);

    expect($all['totals']['students'])->toBe(2)
        ->and($five['totals'])->toMatchArray(['students' => 1, 'claim' => 40000.0, 'instalments' => 4])
        ->and($sixth['totals'])->toMatchArray(['students' => 1, 'claim' => 0.0, 'instalments' => 0]);

    // The export follows the same filters: Class VI holds Zoya alone.
    $rows = app(RteClaimService::class)->rows($this->session->id, ['class' => $six->id]);
    expect($rows->pluck('name')->all())->toBe(['Zoya Kumar']);

    Livewire::test(RteClaims::class)
        ->set('class', $six->id)
        ->assertSee('Zoya Kumar')
        ->assertDontSee('Ravi Kumar')
        ->assertSet('section', null)
        ->call('export')
        ->assertFileDownloaded('rte-claim-2026-27.xlsx');
});

it('keeps the RTE claims page from anybody without fees.rte', function () {
    $this->actingAs($this->userWithRole('teacher'));
    $this->get(route('fees.rte'))->assertForbidden();

    $this->actingAs($this->userWithRole('accountant'));
    $this->get(route('fees.rte'))->assertOk()->assertSee('RTE claims');
});

// ---------------------------------------------------------- fees:rte-sync

it('converts an old RTE concession: dry run keeps nothing, the real run converts once', function () {
    $student = ($this->makeStudent)(true, 'Ravi', false);
    ($this->bill)($student);

    $concessions = app(FeeConcessionService::class);
    $rule = $concessions->save(['code' => 'RTE', 'name' => 'RTE — free admission', 'amount' => 40000, 'reason_code' => 'EWS', 'requires_approval' => false, 'head_ids' => [$this->tuition->id]]);
    $concessions->grant($student, $rule, '2026-04-01', reason: 'RTE admission');
    $this->calc->refresh($student, '2026-04-01', $this->session->id);
    expect($this->feeLedger->balanceOf($student, $this->session->id))->toEqual(8000.0);

    // Nothing ticked yet: the run leaves the concession and says so.
    $this->artisan('fees:rte-sync', ['--dry-run' => true])
        ->expectsOutputToContain('needs marking on Collect fees')
        ->assertSuccessful();

    // Ticked straight in the table, as if before this change: the ticks
    // alone move nothing while the concession still takes the fee off.
    foreach (($this->tuitionLines)($student) as $demandId) {
        StudentRteDemand::query()->create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'fee_demand_id' => $demandId,
        ]);
    }

    $entries = FeeLedgerEntry::count();
    $vouchers = Voucher::count();

    $this->artisan('fees:rte-sync', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run')
        ->assertSuccessful();

    expect(FeeLedgerEntry::count())->toBe($entries)
        ->and(Voucher::count())->toBe($vouchers)
        ->and(FeeConcessionGrant::where('student_id', $student->id)->value('status'))->toBe(FeeConcessionGrant::ACTIVE);

    $this->artisan('fees:rte-sync')->assertSuccessful();

    expect(FeeConcessionGrant::where('student_id', $student->id)->value('status'))->toBe(FeeConcessionGrant::REVOKED)
        ->and(($this->claimed)($student))->toEqual(40000.0)
        ->and($this->calc->postedConcession(FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->tuition->id)->first()))->toEqual(0.0)
        ->and($this->feeLedger->balanceOf($student, $this->session->id))->toEqual(8000.0)
        // No fine slipped onto the tuition on its way to the claim.
        ->and(FeeLedgerEntry::where('student_id', $student->id)->where('type', FeeLedgerEntry::FINE)->whereHas('demand', fn ($q) => $q->where('fee_head_id', $this->tuition->id))->count())->toBe(0);

    $entries = FeeLedgerEntry::count();
    $this->artisan('fees:rte-sync')->assertSuccessful();
    expect(FeeLedgerEntry::count())->toBe($entries);
});

it('reports the RTE setup on fees:check, not a missing concession', function () {
    ($this->makeStudent)(true, 'Ravi', false);

    $this->artisan('fees:check')
        ->expectsOutputToContain('RTE students with nothing marked as paid by the government')
        ->doesntExpectOutputToContain('RTE students with no fee concession recorded');
});

// --------------------------------------------------------------- scoping

it('shows one school none of another school’s RTE rate or claim', function () {
    $this->rte->setRate('20000');
    $this->rte->claimFor($this->session->id);
    ($this->bill)(($this->makeStudent)(true));

    expect(RteRate::count())->toBe(1)->and(RteClaim::count())->toBe(1)->and(StudentRteDemand::count())->toBe(4);

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $context = app(SchoolContext::class);
    (fn () => $this->school = $other)->call($context);

    expect(RteRate::count())->toBe(0)
        ->and(RteClaim::count())->toBe(0)
        ->and(StudentRteDemand::count())->toBe(0);
});
