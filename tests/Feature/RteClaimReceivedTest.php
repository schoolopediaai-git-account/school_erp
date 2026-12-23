<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\RteClaims;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\FeeStructureVersion;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\RteClaim;
use App\Models\RteClaimAdjustment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\Accounts\RteReceiptQuery;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\RteAdjustmentService;
use App\Services\RteClaimService;
use App\Services\RteService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| RTE claims: what the government has paid, and adjusting it to students
| (docs/design/rte-claim-received-plan.md §3-5).
|
| The fixture is RteFeesTest's: Class V, quarterly, Tuition 40,000 a year
| (10,000 a quarter) and Transport 8,000. Each RTE student has the four
| tuition instalments ticked as paid by the government, so each claims
| 40,000. Received is a Receipt in Accounts on RTE fee income whose line names
| the session (posted through PostingService, as the accountant's voucher
| entry does). Today is 2 Oct 2026.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $this->previous = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->rte = app(RteService::class);
    $this->adjust = app(RteAdjustmentService::class);
    $fees = app(FeeStructureService::class);

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    foreach ([$this->a, $this->b] as $section) {
        $this->five->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $fees->saveHead(['code' => 'TRN', 'name' => 'Transport', 'kind_code' => 'TRANSPORT']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $this->version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($this->version, [['head_code' => 'TUI', 'amount' => 40000], ['head_code' => 'TRN', 'amount' => 8000]]);
    $fees->setScopes($this->version, [['school_class_id' => $this->five->id]]);
    $fees->publish($this->version);

    /** An RTE student in Class V, billed, with all four tuition instalments on RTE: a claim of 40,000. */
    $this->student = function (string $name, ?Section $section = null, ?int $roll = null, bool $rte = true): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Kumar',
            'category_code' => 'GEN', 'is_rte' => $rte,
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->five->id,
            'section_id' => ($section ?? $this->a)->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);
        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assign($student, FeeStructureVersion::findOrFail($this->version->id)), '2026-04-01');

        if ($rte) {
            $lines = FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->tuition->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $this->rte->setCoverage($student, $lines, $this->session->id);
        }

        return $student;
    };

    /** The government's money: Bank Dr / RTE fee income Cr, the line naming the session (null: not linked). */
    $this->receive = fn (string $amount, ?int $sessionId, string $date = '2026-09-15', ?string $narration = 'RTE reimbursement') => $this->posting->post(
        ['type' => Voucher::RECEIPT, 'voucher_date' => $date, 'narration' => $narration],
        [
            ['ledger' => 'bank', 'debit' => $amount],
            ['ledger' => 'rte_fee_income', 'credit' => $amount, 'academic_session_id' => $sessionId],
        ],
    );

    $this->adjusted = fn (Student $s) => (float) RteClaimAdjustment::where('student_id', $s->id)->where('academic_session_id', $this->session->id)->value('amount');

    /** A role with RTE claims to view and nothing to change. */
    $this->viewer = function (): User {
        $role = Role::query()->where('code', 'clerk')->firstOrFail();
        RoleAbility::query()->insert([
            ['role_id' => $role->id, 'ability' => 'fees.rte', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $role->forceFill(['abilities_configured_at' => now()])->save();
        app(RoleAbilities::class)->forget();

        return $this->userWithRole('clerk');
    };
});

// ----------------------------------------------------------------- figures

it('shows the claim, received, still due and how many students are adjusted', function () {
    $ravi = ($this->student)('Ravi', $this->a, 1);
    $meena = ($this->student)('Meena', $this->a, 2);
    ($this->student)('Zoya', $this->a, 3);
    ($this->student)('Asha', $this->a, 4, rte: false);
    ($this->receive)('50000', $this->session->id);

    $s = $this->adjust->summary($this->session->id);

    expect($s)->toMatchArray([
        'claim' => 120000.0, 'received' => 50000.0, 'still_due' => 70000.0,
        'adjusted' => 0.0, 'available' => 50000.0, 'over_adjusted' => 0.0,
        'students' => 3, 'adjusted_students' => 0, 'part_students' => 0, 'pending_students' => 3,
        'status' => 'Draft',
    ]);

    $this->adjust->adjust($this->session->id, [$ravi->id, $meena->id]);

    $s = $this->adjust->summary($this->session->id);
    expect($s)->toMatchArray(['adjusted' => 50000.0, 'available' => 0.0, 'adjusted_students' => 1, 'part_students' => 1, 'pending_students' => 1])
        ->and(($this->adjusted)($ravi))->toEqual(40000.0)
        ->and(($this->adjusted)($meena))->toEqual(10000.0);

    // Adjusting posts nothing to Accounts: one voucher, the receipt.
    expect(Voucher::count())->toBe(1);

    Livewire::test(RteClaims::class)
        ->assertSeeHtml('dusk="rte-tile-received"')
        ->assertSee('₹50,000')
        ->assertSee('₹70,000')
        ->assertSee('1 of 3')
        ->assertSee('Adjusted')
        ->assertSee('Part')
        ->assertSee('Pending');
});

it('keeps each session’s money apart, and lists every session with a claim or money', function () {
    ($this->student)('Ravi');
    ($this->receive)('15000', $this->session->id);
    ($this->receive)('30000', $this->previous->id, '2026-08-10');
    ($this->receive)('2000', null, '2026-07-01');

    expect($this->adjust->received($this->session->id))->toEqual(15000.0)
        ->and($this->adjust->received($this->previous->id))->toEqual(30000.0)
        ->and($this->adjust->summary($this->session->id)['still_due'])->toEqual(25000.0);

    expect($this->adjust->allSessions())->toBe([
        ['session_id' => $this->session->id, 'session' => '2026-27', 'claim' => 40000.0, 'received' => 15000.0, 'still_due' => 25000.0, 'status' => 'Draft'],
        // A session with money and no claim on this roll still shows.
        ['session_id' => $this->previous->id, 'session' => '2025-26', 'claim' => 0.0, 'received' => 30000.0, 'still_due' => 0.0, 'status' => 'Draft'],
    ]);

    // Last year's money cannot be adjusted to this year's students.
    $this->adjust->adjust($this->session->id, [Student::first()->id]);
    expect($this->adjust->summary($this->session->id)['adjusted'])->toEqual(15000.0)
        ->and(fn () => $this->adjust->adjust($this->session->id, [Student::first()->id]))->toThrow(DomainRefusal::class);

    Livewire::test(RteClaims::class)
        ->assertSeeHtml('dusk="rte-all-sessions"')
        ->assertSee('2025-26')
        ->set('session', $this->previous->id)
        ->assertSee('₹30,000');
});

// ---------------------------------------------------------------- proposal

it('suggests students in class, section, roll order until the money runs out, the last one part', function () {
    $b1 = ($this->student)('Anil', $this->b, 1);
    $a2 = ($this->student)('Bela', $this->a, 2);
    $a1 = ($this->student)('Chetan', $this->a, 1);
    $a10 = ($this->student)('Divya', $this->a, 10);
    ($this->receive)('100000', $this->session->id);

    $p = $this->adjust->proposal($this->session->id);

    expect(array_column($p['students'], 'student_id'))->toBe([$a1->id, $a2->id, $a10->id, $b1->id])
        ->and(array_column($p['students'], 'suggested'))->toBe([40000.0, 40000.0, 20000.0, 0.0])
        ->and($p['suggested'])->toBe([$a1->id, $a2->id, $a10->id])
        ->and($p['available'])->toEqual(100000.0);

    // The register follows the same order.
    expect(app(RteClaimService::class)->rows($this->session->id)->pluck('student_id')->all())
        ->toBe([$a1->id, $a2->id, $a10->id, $b1->id]);

    // Ticked out of order, the money still goes in register order.
    $done = $this->adjust->adjust($this->session->id, [$b1->id, $a10->id]);
    expect($done)->toBe(['amount' => 80000.0, 'students' => 2])
        ->and(($this->adjusted)($a10))->toEqual(40000.0)
        ->and(($this->adjusted)($b1))->toEqual(40000.0);

    // The 20,000 left goes to the next ticked; adds to nobody already full.
    $this->adjust->adjust($this->session->id, [$a1->id, $b1->id]);
    expect(($this->adjusted)($a1))->toEqual(20000.0)
        ->and(($this->adjusted)($b1))->toEqual(40000.0);

    // The proposal now lists only those with a claim still pending.
    $p = $this->adjust->proposal($this->session->id);
    expect(array_column($p['students'], 'student_id'))->toBe([$a1->id, $a2->id])
        ->and($p['students'][0]['pending'])->toEqual(20000.0)
        ->and($p['suggested'])->toBe([]);
});

// -------------------------------------------------------------- save, undo

it('saves an adjustment from the panel, and Undo takes one student’s back after asking', function () {
    $ravi = ($this->student)('Ravi', $this->a, 1);
    $meena = ($this->student)('Meena', $this->a, 2);
    $zoya = ($this->student)('Zoya', $this->a, 3);
    ($this->receive)('60000', $this->session->id);

    $page = Livewire::test(RteClaims::class)
        ->call('openAdjust')
        ->assertSet('panel', 'adjust')
        ->assertSet('ticked', [(string) $ravi->id, (string) $meena->id])
        ->assertSeeHtml('dusk="rte-adjust-line"')
        ->assertSee('of ₹60,000.00 will be adjusted')
        // Untick Meena, tick Zoya: the government's list said so.
        ->set('ticked', [(string) $ravi->id, (string) $zoya->id])
        ->call('saveAdjustment')
        ->assertDispatched('toast')
        ->assertSet('panel', null);

    expect(($this->adjusted)($ravi))->toEqual(40000.0)
        ->and(($this->adjusted)($zoya))->toEqual(20000.0)
        ->and(RteClaimAdjustment::where('student_id', $meena->id)->exists())->toBeFalse()
        ->and(ActivityLog::where('action', 'fee.rte.adjust')->value('summary'))->toContain('₹60,000.00')->toContain('2 students');

    $page->call('showStudent', $zoya->id)
        ->assertSee('Received from the government')
        ->assertSee('₹20,000.00 of the claim of ₹40,000.00 is adjusted to this student.')
        ->call('askUndo', $zoya->id)
        ->assertSet('undoAsk', $zoya->id)
        ->assertSee('Undo this adjustment?')
        ->assertSee('₹20,000.00 adjusted to Zoya Kumar goes back')
        ->call('cancelUndo')
        ->assertSet('undoAsk', null);

    expect(($this->adjusted)($zoya))->toEqual(20000.0);

    $page->call('askUndo', $zoya->id)->call('confirmUndo')->assertDispatched('toast');

    expect(RteClaimAdjustment::where('student_id', $zoya->id)->exists())->toBeFalse()
        ->and($this->adjust->summary($this->session->id)['available'])->toEqual(20000.0)
        ->and(ActivityLog::where('action', 'fee.rte.adjust.undo')->exists())->toBeTrue();
});

it('refuses to adjust with nothing ticked or nothing received', function () {
    $ravi = ($this->student)('Ravi');

    expect(fn () => $this->adjust->adjust($this->session->id, []))->toThrow(DomainRefusal::class, 'Tick at least one student');
    expect(fn () => $this->adjust->adjust($this->session->id, [$ravi->id]))->toThrow(DomainRefusal::class, 'no received money left');

    ($this->receive)('5000', $this->session->id);
    // A student with no claim pending is no one to adjust to.
    $asha = ($this->student)('Asha', rte: false);
    expect(fn () => $this->adjust->adjust($this->session->id, [$asha->id]))->toThrow(DomainRefusal::class, 'None of the ticked students');
    expect(fn () => $this->adjust->undo($this->session->id, $ravi->id))->toThrow(DomainRefusal::class);

    Livewire::test(RteClaims::class)
        ->call('openAdjust')
        ->set('ticked', [])
        ->call('saveAdjustment')
        ->assertDispatched('toast', variant: 'error')
        ->assertSet('panel', 'adjust');

    expect(RteClaimAdjustment::count())->toBe(0);
});

it('warns when more is adjusted than received after a receipt is cancelled, and refuses more', function () {
    $ravi = ($this->student)('Ravi', $this->a, 1);
    $meena = ($this->student)('Meena', $this->a, 2);
    $receipt = ($this->receive)('50000', $this->session->id);
    $this->adjust->adjust($this->session->id, [$ravi->id, $meena->id]);

    $this->posting->cancel($receipt, 'Bank returned it');
    ($this->receive)('30000', $this->session->id, '2026-09-20');

    $s = $this->adjust->summary($this->session->id);
    expect($s['over_adjusted'])->toEqual(20000.0)
        ->and($s['available'])->toEqual(0.0);

    expect(fn () => $this->adjust->adjust($this->session->id, [$meena->id]))
        ->toThrow(DomainRefusal::class, '₹20,000.00 more is adjusted than received. Undo some adjustments.');

    Livewire::test(RteClaims::class)
        ->assertSeeHtml('dusk="rte-over-adjusted"')
        ->assertSee('₹20,000.00 more is adjusted than received. Undo some adjustments.');

    // Undoing Meena's 10,000 still leaves 10,000 too much; Ravi's clears it.
    $this->adjust->undo($this->session->id, $meena->id);
    expect($this->adjust->summary($this->session->id)['over_adjusted'])->toEqual(10000.0);
    $this->adjust->undo($this->session->id, $ravi->id);
    expect($this->adjust->summary($this->session->id))->toMatchArray(['over_adjusted' => 0.0, 'available' => 30000.0]);
});

// ------------------------------------------------------------ claim status

it('marks the claim submitted with a date and a reference, and edits it', function () {
    ($this->student)('Ravi');

    $page = Livewire::test(RteClaims::class)
        ->call('openSubmit')
        ->assertSet('panel', 'submit')
        ->assertSet('submittedOn', '2026-10-02')
        ->set('submittedOn', '')
        ->call('saveSubmitted')
        ->assertHasErrors('submittedOn')
        ->set('submittedOn', '2026-10-03')
        ->call('saveSubmitted')
        ->assertHasErrors('submittedOn')
        ->set('submittedOn', '2026-09-30')
        ->set('portalRef', str_repeat('X', 61))
        ->call('saveSubmitted')
        ->assertHasErrors('portalRef');

    expect(RteClaim::where('academic_session_id', $this->session->id)->value('status'))->toBe('draft');

    $page->set('portalRef', ' RTE/2026/0042 ')
        ->call('saveSubmitted')
        ->assertHasNoErrors()
        ->assertSet('panel', null)
        ->assertSee('Submitted on 30 Sep 2026 · ref RTE/2026/0042');

    $claim = RteClaim::where('academic_session_id', $this->session->id)->firstOrFail();
    expect($claim->status)->toBe(RteClaim::SUBMITTED)
        ->and($claim->submitted_on->toDateString())->toBe('2026-09-30')
        ->and($claim->portal_ref)->toBe('RTE/2026/0042')
        ->and(ActivityLog::where('action', 'fee.rte.submitted')->exists())->toBeTrue();

    // Opened again it holds what was saved; the reference can be taken off.
    $page->call('openSubmit')
        ->assertSet('submittedOn', '2026-09-30')
        ->assertSet('portalRef', 'RTE/2026/0042')
        ->set('portalRef', '')
        ->call('saveSubmitted')
        ->assertSee('Submitted on 30 Sep 2026')
        ->assertDontSee('ref RTE/2026/0042');

    expect(RteClaim::count())->toBe(1);
});

it('says Received once nothing is still due, while the claim keeps its own status', function () {
    $ravi = ($this->student)('Ravi');
    $this->rte->markSubmitted($this->session->id, '2026-09-01', 'P-1');
    ($this->receive)('40000', $this->session->id);

    expect($this->adjust->summary($this->session->id))->toMatchArray(['still_due' => 0.0, 'status' => 'Received'])
        ->and($this->adjust->allSessions()[0]['status'])->toBe('Received')
        ->and(RteClaim::where('academic_session_id', $this->session->id)->value('status'))->toBe('submitted');

    Livewire::test(RteClaims::class)->assertSee('The whole claim is received');

    // Nothing claimed: never "Received".
    expect($this->adjust->summary($this->previous->id)['status'])->toBe('Draft');
});

// -------------------------------------------------------------- permissions

it('shows a view-only user everything but no buttons that change it, and refuses the actions', function () {
    $ravi = ($this->student)('Ravi');
    ($this->receive)('40000', $this->session->id);
    $this->adjust->adjust($this->session->id, [$ravi->id]);

    $this->actingAs(($this->viewer)());

    $page = Livewire::test(RteClaims::class)
        ->assertSee('₹40,000')
        ->assertSeeHtml('dusk="rte-open-receipts"')
        ->assertDontSeeHtml('dusk="rte-open-submit"')
        ->assertDontSeeHtml('dusk="rte-open-adjust"');

    $page->call('openAdjust')->assertDispatched('toast')->assertSet('panel', null);
    $page->call('openSubmit')->assertSet('panel', null);
    $page->set('submittedOn', '2026-09-01')->call('saveSubmitted');
    $page->call('showStudent', $ravi->id)
        ->assertSee('Received from the government')
        ->assertDontSeeHtml('dusk="rte-undo"')
        ->call('askUndo', $ravi->id)
        ->assertSet('undoAsk', null);
    $page->set('undoAsk', $ravi->id)->call('confirmUndo');
    $page->set('ticked', [(string) $ravi->id])->call('saveAdjustment');

    expect(RteClaim::where('academic_session_id', $this->session->id)->value('status'))->toBe('draft')
        ->and(($this->adjusted)($ravi))->toEqual(40000.0);
});

it('lists the receipts behind Received, linking a voucher only for accounts.view, and the unlinked ones', function () {
    ($this->student)('Ravi');
    $voucher = ($this->receive)('15000', $this->session->id, '2026-09-15', 'RTE first part');
    ($this->receive)('2500', null, '2026-07-01', 'Old RTE money');

    $page = Livewire::test(RteClaims::class)
        ->assertSeeHtml('dusk="rte-unlinked-note"')
        ->call('openReceipts')
        ->assertSet('panel', 'receipts')
        ->assertSee('Receipts from the government')
        ->assertSee($voucher->number)
        ->assertSee('15 Sep 2026')
        ->assertSee('RTE first part')
        ->assertSeeHtml(route('accounts.voucher.print', $voucher->id))
        ->assertSee('₹2,500.00 of RTE receipts are not linked to a session. Open them in Accounts → Day Book, Alter, and pick the session.')
        ->assertSee('Old RTE money');

    $page->call('closePanel')->assertSet('panel', null)->assertDontSee('RTE first part');

    $this->actingAs(($this->viewer)());
    Livewire::test(RteClaims::class)
        ->call('openReceipts')
        ->assertSee($voucher->number)
        ->assertDontSeeHtml(route('accounts.voucher.print', $voucher->id));
});

it('says so when nothing is received for the session yet', function () {
    ($this->student)('Ravi');

    Livewire::test(RteClaims::class)
        ->assertDontSeeHtml('dusk="rte-unlinked-note"')
        ->call('openReceipts')
        ->assertSeeHtml('dusk="rte-receipts-empty"');
});

// ------------------------------------------------------- register, export

it('narrows the register by Adjusted, Part and Pending, totals over every page', function () {
    $ravi = ($this->student)('Ravi', $this->a, 1);
    $meena = ($this->student)('Meena', $this->a, 2);
    $zoya = ($this->student)('Zoya', $this->a, 3);
    ($this->receive)('60000', $this->session->id);
    $this->adjust->adjust($this->session->id, [$ravi->id, $meena->id]);

    $service = app(RteClaimService::class);
    expect($service->rows($this->session->id, ['state' => 'adjusted'])->pluck('student_id')->all())->toBe([$ravi->id])
        ->and($service->rows($this->session->id, ['state' => 'part'])->pluck('student_id')->all())->toBe([$meena->id])
        ->and($service->rows($this->session->id, ['state' => 'pending'])->pluck('student_id')->all())->toBe([$zoya->id])
        ->and($service->rows($this->session->id, ['state' => 'bogus'])->count())->toBe(3)
        ->and($service->register($this->session->id, [], 1, 1)['adjustedTotal'])->toEqual(60000.0);

    Livewire::test(RteClaims::class)
        ->set('state', 'pending')
        ->assertSee('Zoya Kumar')
        ->assertDontSee('Ravi Kumar')
        ->set('state', 'nonsense')
        ->assertSet('state', null)
        ->assertSee('Ravi Kumar')
        ->assertSeeHtml('data-rte');
});

it('exports Received and Adjusted, Part or Pending for each student', function () {
    $ravi = ($this->student)('Ravi', $this->a, 1);
    ($this->student)('Meena', $this->a, 2);
    ($this->receive)('30000', $this->session->id);
    $this->adjust->adjust($this->session->id, [$ravi->id]);

    $response = app(RteClaimService::class)->download($this->session->id, [], 'rte.xlsx', 'Draft');
    $file = tempnam(sys_get_temp_dir(), 'rte').'.xlsx';
    ob_start();
    $response->sendContent();
    file_put_contents($file, ob_get_clean());
    $rows = iterator_to_array(Sheet::rows($file));

    $headings = $rows[0];
    $received = array_search('Received', $headings, true);
    $tag = array_search('Adjusted / Part / Pending', $headings, true);

    expect($received)->not->toBeFalse()->and($tag)->not->toBeFalse()
        ->and($rows[1][1])->toBe('Ravi Kumar')
        ->and((float) $rows[1][$received])->toEqual(30000.0)
        ->and($rows[1][$tag])->toBe('Part')
        ->and((float) $rows[2][$received])->toEqual(0.0)
        ->and($rows[2][$tag])->toBe('Pending');

    Livewire::test(RteClaims::class)->call('export')->assertFileDownloaded('rte-claim-2026-27.xlsx');
});

// ----------------------------------------------------------------- scoping

it('shows one school none of another school’s received money or adjustments', function () {
    $ravi = ($this->student)('Ravi');
    ($this->receive)('40000', $this->session->id);
    $this->adjust->adjust($this->session->id, [$ravi->id]);

    expect(RteClaimAdjustment::count())->toBe(1);

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $context = app(SchoolContext::class);
    (fn () => $this->school = $other)->call($context);

    expect(RteClaimAdjustment::count())->toBe(0)
        ->and(app(RteReceiptQuery::class)->receivedBySession())->toBe([])
        ->and($this->adjust->received($this->session->id))->toEqual(0.0);
});

// ------------------------------------------------------------ tile links
//
// Every summary tile opens what is behind its figure (owner, 2026-11-13):
// the list below narrowed so it adds up to the tile, the receipts panel, or
// School settings for the rate.

/** Rate 30,000 a child: each covered student claims 30,000 and the school gives up 10,000. */
$tileFixture = function (): array {
    $this->rte->setRate('30000', $this->session->id);
    $ravi = ($this->student)('Ravi', $this->a, 1);
    $meena = ($this->student)('Meena', $this->a, 2);
    $zoya = ($this->student)('Zoya', $this->b, 1);

    // RTE, on the roll, nothing ticked as covered yet: listed, with no claim.
    $noor = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Noor', 'last_name' => 'Kumar',
        'category_code' => 'GEN', 'is_rte' => true,
    ]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $noor->id, 'school_class_id' => $this->five->id,
        'section_id' => $this->a->id, 'roll_no' => 3, 'status' => 'ACTIVE',
    ]);

    return compact('ravi', 'meena', 'zoya', 'noor');
};

it('makes every tile open what is behind its figure, the list adding up to the tile', function () use ($tileFixture) {
    ['ravi' => $ravi, 'meena' => $meena, 'zoya' => $zoya, 'noor' => $noor] = $tileFixture->call($this);
    ($this->receive)('40000', $this->session->id);
    $this->adjust->adjust($this->session->id, [$ravi->id, $meena->id]); // Ravi 30,000; Meena 10,000 of 30,000

    $summary = $this->adjust->summary($this->session->id);
    expect($summary)->toMatchArray([
        'claim' => 90000.0, 'still_due' => 50000.0, 'available' => 0.0,
        'students' => 3, 'adjusted_students' => 1, 'part_students' => 1, 'pending_students' => 1,
    ]);

    $ids = fn ($page) => $page->viewData('rows')->getCollection()->pluck('student_id')->all();

    $page = Livewire::test(RteClaims::class)
        ->assertSeeHtml('wire:click.prevent="showAll"')
        ->assertSeeHtml('wire:click.prevent="showOnly(&#039;claim&#039;)"')
        ->assertSeeHtml('wire:click.prevent="showOnly(&#039;shortfall&#039;)"')
        ->assertSeeHtml('wire:click.prevent="openReceipts"')
        ->assertSeeHtml('wire:click.prevent="showOnly(&#039;due&#039;)"')
        ->assertSeeHtml('wire:click.prevent="showState(&#039;adjusted&#039;)"')
        ->assertSeeHtml('wire:click.prevent="showState(&#039;pending&#039;)"')
        ->assertSeeHtml('id="rte-list"')
        ->assertSeeHtml('aria-label="Show the pending students"');

    // RTE students: every RTE student on the roll, Noor (no claim yet) too.
    expect($page->viewData('totals')['students'])->toBe(4);
    $claimTile = $page->viewData('totals')['claim'];
    $shortfallTile = $page->viewData('totals')['shortfall'];

    // Claim on the government: the three with a claim, adding up to the tile.
    $page->call('showOnly', 'claim')->assertSet('only', 'claim')->assertDispatched('rte-list-shown')
        ->assertSeeHtml('dusk="rte-chip-only"')->assertSee('With a claim on the government');
    expect($ids($page))->toBe([$ravi->id, $meena->id, $zoya->id])
        ->and($page->viewData('totals')['claim'])->toEqual($claimTile)->toEqual(90000.0);

    // Shortfall: the three billed above the rate.
    $page->call('showOnly', 'shortfall')->assertSet('only', 'shortfall');
    expect($ids($page))->toBe([$ravi->id, $meena->id, $zoya->id])
        ->and($page->viewData('totals')['shortfall'])->toEqual($shortfallTile)->toEqual(30000.0);

    // Still due is the whole session: a class or section chosen is dropped.
    $page->set('class', $this->five->id)->set('section', $this->a->id)
        ->call('showOnly', 'due')
        ->assertSet('only', 'due')->assertSet('class', null)->assertSet('section', null)->assertSet('state', null)
        ->assertDontSeeHtml('dusk="rte-due-note"');
    expect($ids($page))->toBe([$meena->id, $zoya->id])
        ->and($page->viewData('rows')->getCollection()->sum('pending'))->toEqual($summary['still_due']);

    // Students adjusted and Pending: the session's students with that tag.
    $page->call('showState', 'adjusted')->assertSet('state', 'adjusted')->assertSet('only', null)
        ->assertSeeHtml('dusk="rte-chip-state"')->assertSee('Received: Adjusted');
    expect($page->viewData('rows')->total())->toBe($summary['adjusted_students'])
        ->and($ids($page))->toBe([$ravi->id]);

    $page->call('showState', 'pending')->assertSet('state', 'pending');
    expect($page->viewData('rows')->total())->toBe($summary['pending_students'])
        ->and($ids($page))->toBe([$zoya->id]);

    // RTE students: nothing narrowing it any more.
    $page->call('showAll')->assertSet('state', null)->assertSet('only', null)->assertDontSeeHtml('dusk="rte-chips"');
    expect($page->viewData('rows')->total())->toBe(4)
        ->and($ids($page))->toContain($noor->id);

    // Received opens the receipts panel.
    $page->call('openReceipts')->assertSet('panel', 'receipts')->assertSee('Receipts from the government');

    // A tile closes a panel or a student's drawer, so the list is what shows.
    $page->call('showStudent', $ravi->id)->call('showState', 'pending')->assertSet('show', null)->assertSet('panel', null);
});

it('keeps the class chosen for the first row of tiles, which count only that class', function () use ($tileFixture) {
    ['zoya' => $zoya] = $tileFixture->call($this);

    $page = Livewire::test(RteClaims::class)->set('class', $this->five->id)->set('section', $this->b->id);
    expect($page->viewData('totals')['students'])->toBe(1);

    $page->call('showOnly', 'claim')->assertSet('class', $this->five->id)->assertSet('section', $this->b->id);
    expect($page->viewData('rows')->getCollection()->pluck('student_id')->all())->toBe([$zoya->id]);

    $page->set('state', 'pending')->call('showAll')->assertSet('section', $this->b->id)->assertSet('state', null);
    expect($page->viewData('rows')->total())->toBe(1);
});

it('lets a chip be taken off, refuses a filter it does not know, and reads one from the address', function () use ($tileFixture) {
    $tileFixture->call($this);

    Livewire::test(RteClaims::class)
        ->call('showOnly', 'nonsense')->assertSet('only', null)->assertNotDispatched('rte-list-shown')
        ->call('showState', 'nonsense')->assertSet('state', null)
        ->call('showOnly', 'claim')->call('clearChip', 'only')->assertSet('only', null)
        ->call('showState', 'pending')->call('clearChip', 'state')->assertSet('state', null)
        ->call('clearChip', 'session')->assertSet('session', $this->session->id)
        ->set('only', 'bogus')->assertSet('only', null)
        ->call('showOnly', 'due')->call('clearFilters')->assertSet('only', null);

    // A link (or the back button) opens the list narrowed the same way.
    Livewire::withQueryParams(['only' => 'shortfall'])->test(RteClaims::class)
        ->assertSet('only', 'shortfall')->assertSee('With a shortfall');
    Livewire::withQueryParams(['only' => 'bogus'])->test(RteClaims::class)->assertSet('only', null);

    // The export is every row the filters match, `only` included.
    expect(app(RteClaimService::class)->rows($this->session->id, ['only' => 'claim'])->count())->toBe(3)
        ->and(app(RteClaimService::class)->rows($this->session->id, ['only' => 'bogus'])->count())->toBe(4);
});

it('says when the students’ due is more than Still due, money received but not yet adjusted', function () use ($tileFixture) {
    ['ravi' => $ravi] = $tileFixture->call($this);
    ($this->receive)('50000', $this->session->id);
    $this->adjust->adjust($this->session->id, [$ravi->id]); // 30,000 adjusted, 20,000 not yet

    Livewire::test(RteClaims::class)
        ->call('showOnly', 'due')
        ->assertSeeHtml('dusk="rte-due-note"')
        ->assertSee('₹20,000.00 received is not yet adjusted to students');
});

it('says so when a tile leaves the list empty', function () {
    ($this->student)('Ravi'); // no government rate: no shortfall

    Livewire::test(RteClaims::class)
        ->call('showState', 'adjusted')->assertSee('No student here is adjusted')
        ->call('showOnly', 'shortfall')->assertSet('state', 'adjusted')
        ->call('clearChip', 'state')
        ->assertSee('No student here has a shortfall')
        ->assertSee('Press the cross on the filter above the list to see every student.');
});

it('links the rate tile to School settings only for who may open it', function () use ($tileFixture) {
    $tileFixture->call($this);
    $settings = route('settings.school').'#rte';

    Livewire::test(RteClaims::class)
        ->assertSee('₹30,000')
        ->assertSeeHtml('href="'.$settings.'"')
        ->assertSeeHtml('aria-label="Open School settings to change the government rate"');

    $this->actingAs(($this->viewer)());
    expect(Gate::allows('settings.school'))->toBeFalse();

    Livewire::test(RteClaims::class)
        ->assertDontSeeHtml($settings)
        ->assertSeeHtml('dusk="rte-tile-rate"')
        // The list tiles are this page, which the viewer may open.
        ->assertSeeHtml('wire:click.prevent="showState(&#039;pending&#039;)"');
});

// ---------------------------------------------------------- search, LWTC

it('finds a student on the claim by name or admission number, the totals following', function () use ($tileFixture) {
    ['ravi' => $ravi, 'zoya' => $zoya] = $tileFixture->call($this);

    $page = Livewire::test(RteClaims::class)
        ->assertSeeHtml('dusk="rte-search"')
        ->set('search', 'Zoy');
    expect($page->viewData('rows')->getCollection()->pluck('student_id')->all())->toBe([$zoya->id])
        ->and($page->viewData('totals'))->toMatchArray(['students' => 1, 'claim' => 30000.0, 'shortfall' => 10000.0]);

    $page->set('search', (string) $ravi->admission_no);
    expect($page->viewData('rows')->getCollection()->pluck('student_id')->all())->toBe([$ravi->id]);

    // With a tile's filter and a class at the same time.
    $page->set('search', 'Kumar')->set('class', $this->five->id)->set('section', $this->b->id)->call('showOnly', 'claim');
    expect($page->viewData('rows')->getCollection()->pluck('student_id')->all())->toBe([$zoya->id]);

    $page->set('section', null)->set('search', 'nobody-like-this')
        ->assertSee('No RTE student matches “nobody-like-this”')
        ->call('clearFilters')->assertSet('search', '');
    expect($page->viewData('rows')->total())->toBe(4);

    Livewire::withQueryParams(['search' => 'Meena'])->test(RteClaims::class)
        ->assertSee('Meena Kumar')->assertDontSee('Zoya Kumar');
});

it('marks an LWTC student on the claim, in the drawer and the export, and keeps them listed', function () use ($tileFixture) {
    ['ravi' => $ravi, 'meena' => $meena, 'zoya' => $zoya] = $tileFixture->call($this);
    $ravi->forceFill(['status' => 'LWTC'])->save();
    Enrollment::where('student_id', $meena->id)->update(['status' => 'LWTC']);

    $rows = app(RteClaimService::class)->rows($this->session->id)->keyBy('student_id');
    expect($rows)->toHaveCount(4)
        ->and($rows[$ravi->id]['is_lwtc'])->toBeTrue()
        ->and($rows[$meena->id]['is_lwtc'])->toBeTrue()
        ->and($rows[$zoya->id]['is_lwtc'])->toBeFalse();

    $page = Livewire::test(RteClaims::class);
    expect($page->viewData('totals')['students'])->toBe(4)
        ->and(substr_count($page->html(), 'data-lwtc'))->toBe(2);

    $page->call('showStudent', $ravi->id)->assertSeeHtml('dusk="rte-detail-lwtc"');
    $page->call('showStudent', $zoya->id)->assertDontSeeHtml('dusk="rte-detail-lwtc"');

    $response = app(RteClaimService::class)->download($this->session->id, [], 'rte.xlsx', 'Draft');
    $file = tempnam(sys_get_temp_dir(), 'rte').'.xlsx';
    ob_start();
    $response->sendContent();
    file_put_contents($file, ob_get_clean());
    $sheet = iterator_to_array(Sheet::rows($file));
    $col = array_search('LWTC', $sheet[0], true);
    $byName = collect(array_slice($sheet, 1))->keyBy(1);

    expect($col)->not->toBeFalse()
        ->and($byName['Ravi Kumar'][$col])->toBe('Yes')
        ->and($byName['Zoya Kumar'][$col])->toBe('No');
});

it('offers the sections of the session picked on the page, and drops one that session does not run', function () {
    // Last year Class V ran only section C.
    $c = Section::create(['school_id' => $this->school->id, 'name' => 'C']);
    $this->five->sectionsIn($this->previous->id)->attach($c->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $page = Livewire::test(RteClaims::class)
        ->set('class', $this->five->id)
        ->set('section', $this->b->id);

    expect($page->viewData('sections'))->toBe([$this->a->id => 'A', $this->b->id => 'B']);

    $page->set('session', $this->previous->id)->assertSet('section', null);

    expect($page->viewData('sections'))->toBe([$c->id => 'C']);
});
