<?php

use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\ReceiptModeChange;
use App\Livewire\Reports\ReceiptModeChanges;
use App\Models\AcademicSession;
use App\Models\Accounts\Cheque;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\VoucherEditLog;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\FeeReceiptModeChange;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Accounts\ChequeService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeReceiptModeChangeService;
use App\Services\FeeStructureService;
use App\Services\ReceiptModeChangeReportService;
use App\Support\Access\RoleAbilities;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| "Change mode" on a receipt (owner, 2026-11-20): Online to Cash, one bank
| account to another. The receipt takes the new mode, the Accounts voucher
| is altered with the same number so the money moves ledger, and every
| change is kept - change row, voucher edit log, activity log.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $session = AcademicSession::query()->firstOrFail();
    $fees = app(FeeStructureService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Yashvi', 'last_name' => 'Lalwani', 'category_code' => 'GEN']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $session->id, 'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE']);

    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assign($this->student, $version), '2026-04-01');

    $this->counter = app(FeeCollectionService::class);
    $this->changes = app(FeeReceiptModeChangeService::class);

    $bankGroup = $this->chart->group('bank_accounts')->id;
    $this->sbi = Ledger::query()->create(['account_group_id' => $bankGroup, 'name' => 'SBI Fees A/c', 'kind' => 'bank', 'account_no' => '30123456789', 'is_active' => true]);
    $this->hdfc = Ledger::query()->create(['account_group_id' => $bankGroup, 'name' => 'HDFC Fees A/c', 'kind' => 'bank', 'account_no' => '50100200300', 'is_active' => true]);
});

it('moves the money from one bank account to the other, keeping the voucher number', function () {
    $receipt = $this->counter->collect($this->student, 5000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id]);
    $number = app(FeePoster::class)->liveVoucher($receipt->id)->number;

    expect($this->balances->balance($this->sbi->id))->toBe('5000.00');

    $change = $this->changes->change($receipt, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->hdfc->id], 'Parent paid into HDFC');

    $voucher = app(FeePoster::class)->liveVoucher($receipt->id);

    expect($receipt->fresh()->deposit_ledger_id)->toBe($this->hdfc->id)
        ->and($this->balances->balance($this->sbi->id))->toBe('0.00')
        ->and($this->balances->balance($this->hdfc->id))->toBe('5000.00')
        ->and($voucher->number)->toBe($number)
        ->and($voucher->id)->toBe($change->voucher_id)
        ->and(VoucherEditLog::query()->where('voucher_id', $voucher->id)->exists())->toBeTrue()
        ->and($change->from_deposit_ledger_id)->toBe($this->sbi->id)
        ->and($change->to_deposit_ledger_id)->toBe($this->hdfc->id)
        ->and($change->changed_by)->toBe($this->admin->id);

    $log = ActivityLog::query()->where('action', 'receipt.mode_changed')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($this->admin->id)
        ->and($log->summary)->toContain('SBI Fees A/c')->toContain('HDFC Fees A/c')->toContain('Parent paid into HDFC');
});

it('turns an online receipt into cash: the bank gives it up, cash takes it', function () {
    $receipt = $this->counter->collect($this->student, 3000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id, 'instrument_no' => 'UTR123']);

    $this->changes->change($receipt, ['mode_code' => 'CASH', 'deposit_ledger_id' => $this->sbi->id], 'Paid in cash at the counter');

    $fresh = $receipt->fresh();
    expect($fresh->mode_code)->toBe('CASH')
        ->and($fresh->deposit_ledger_id)->toBeNull()
        ->and($fresh->instrument_no)->toBeNull()
        ->and($this->balances->balance($this->sbi->id))->toBe('0.00')
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('3000.00');
});

it('keeps the cheque register in step: a cheque comes in hand, and goes when the mode moves off it', function () {
    $receipt = $this->counter->collect($this->student, 2000, ['mode_code' => 'CASH']);

    $this->changes->change($receipt, ['mode_code' => 'CHEQUE', 'deposit_ledger_id' => $this->sbi->id, 'instrument_no' => '000777'], 'It was a cheque');

    $cheque = Cheque::query()->where('fee_receipt_id', $receipt->id)->first();
    expect($cheque)->not->toBeNull()
        ->and($cheque->status)->toBe(Cheque::IN_HAND)
        ->and($cheque->instrument_no)->toBe('000777')
        ->and($cheque->amount)->toBe('2000.00');

    $this->changes->change($receipt->fresh(), ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id], 'Cheque returned, paid by UPI');

    expect($cheque->fresh()->status)->toBe(Cheque::CANCELLED);
});

it('refuses once the cheque is deposited in Banking, and changes nothing', function () {
    $receipt = $this->counter->collect($this->student, 2000, ['mode_code' => 'CHEQUE', 'instrument_no' => '000555']);
    $cheque = Cheque::query()->where('fee_receipt_id', $receipt->id)->firstOrFail();
    app(ChequeService::class)->deposit($cheque, '2026-10-02');

    expect(fn () => $this->changes->change($receipt, ['mode_code' => 'CASH'], 'Wrong mode'))->toThrow(DomainRefusal::class);

    expect($receipt->fresh()->mode_code)->toBe('CHEQUE')
        ->and(FeeReceiptModeChange::query()->count())->toBe(0);
});

it('refuses a change with no reason, with nothing different, or on a cancelled receipt', function () {
    $receipt = $this->counter->collect($this->student, 1000, ['mode_code' => 'CASH']);

    expect(fn () => $this->changes->change($receipt, ['mode_code' => 'UPI'], '  '))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->changes->change($receipt, ['mode_code' => 'CASH'], 'Same'))->toThrow(DomainRefusal::class);

    $this->counter->cancel($receipt, 'Wrong student');

    expect(fn () => $this->changes->change($receipt->fresh(), ['mode_code' => 'UPI'], 'Too late'))->toThrow(DomainRefusal::class);
});

it('changes the mode from the Receipts list: details, a confirm box, then it is done and listed', function () {
    $receipt = $this->counter->collect($this->student, 4000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id]);

    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->assertSeeHtml('dusk="change-mode-'.$receipt->id.'"');

    Livewire::test(ReceiptModeChange::class)
        ->call('open', $receipt->id)
        ->assertSet('modeCode', 'UPI')
        ->set('depositLedgerId', (string) $this->hdfc->id)
        ->call('review')
        ->assertHasErrors('reason')
        ->set('reason', 'Went to HDFC')
        ->call('review')
        ->assertSet('step', 'confirm')
        ->assertSee('SBI Fees A/c')
        ->assertSee('HDFC Fees A/c')
        ->call('save')
        ->assertDispatched('receipt-mode-changed');

    expect($receipt->fresh()->deposit_ledger_id)->toBe($this->hdfc->id);

    Livewire::test(ReceiptModeChanges::class)
        ->assertSee($receipt->receipt_no)
        ->assertSee('Went to HDFC')
        ->assertSee($this->admin->name);
});

it('offers no Change mode to a cashier who may not cancel receipts', function () {
    $receipt = $this->counter->collect($this->student, 1000, ['mode_code' => 'CASH']);
    $cashier = $this->cashier();

    if ($cashier->can('fees.receipt.cancel')) {
        $this->markTestSkipped('This school\'s cashier may cancel receipts.');
    }

    $this->actingAs($cashier);

    Livewire::test(ReceiptModeChange::class)->call('open', $receipt->id)->assertForbidden();
});

// ------------------------------------------------------------------ export

it('exports every mode change the filters select, all pages, as an Excel file', function () {
    $first = $this->counter->collect($this->student, 4000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id]);
    $this->changes->change($first, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->hdfc->id], 'Went to HDFC');
    $second = $this->counter->collect($this->student, 1500, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id]);
    $this->changes->change($second, ['mode_code' => 'CASH'], 'Paid in cash after all');

    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])
        ->test(ReceiptModeChanges::class)
        ->assertSee('Export to Excel')
        ->call('export')
        ->assertFileDownloaded('receipt-mode-changes-2026-10-01-to-2026-10-31.xlsx');

    // The file holds what the screen's filters select: the search narrows it.
    $report = app(ReceiptModeChangeReportService::class);
    $file = tempnam(sys_get_temp_dir(), 'rmc').'.xlsx';
    $report->writeWorkbook($file, ['from' => '2026-10-01', 'to' => '2026-10-31', 'search' => '']);
    $all = iterator_to_array(Sheet::rows($file), false);
    $report->writeWorkbook($file, ['from' => '2026-10-01', 'to' => '2026-10-31', 'search' => $first->receipt_no]);
    $one = iterator_to_array(Sheet::rows($file), false);
    $report->writeWorkbook($file, ['from' => '2026-11-01', 'to' => '2026-11-30', 'search' => '']);
    $none = iterator_to_array(Sheet::rows($file), false);
    @unlink($file);

    expect($all[0])->toBe($report->headings())
        ->and($all)->toHaveCount(3)
        // Newest first, as on the screen; the amount a number, not "1,500.00".
        ->and($all[1][0])->toBe($second->receipt_no)
        ->and((float) $all[1][4])->toBe(1500.0)
        ->and($all[1][8])->toBe(FeeReceiptModeChange::query()->latest('id')->firstOrFail()->toMode?->name)
        ->and($all[1][11])->toBe('Paid in cash after all')
        ->and($all[2][0])->toBe($first->receipt_no)
        ->and($all[2][6])->toBe('SBI Fees A/c')
        ->and($all[2][9])->toBe('HDFC Fees A/c')
        ->and($all[2][12])->toBe($this->admin->name)
        ->and($all[2][13])->toBe('02/10/2026 10:00 AM')
        ->and($one)->toHaveCount(2)
        ->and($one[1][0])->toBe($first->receipt_no)
        ->and($none)->toHaveCount(1);
});

it('offers no export when nothing changed in the range', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])
        ->test(ReceiptModeChanges::class)
        ->assertSee('No mode changes in this range')
        ->assertDontSee('Export to Excel');
});

it('refuses the export to a person without fees.dues', function () {
    $receipt = $this->counter->collect($this->student, 4000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->sbi->id]);
    $this->changes->change($receipt, ['mode_code' => 'CASH'], 'Paid in cash');

    $role = Role::query()->forceCreate([
        'code' => 'rmc_no_dues', 'name' => 'No dues', 'scope' => 'staff', 'is_system' => false, 'abilities_configured_at' => now(),
    ]);
    DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => 'fees.collect', 'created_at' => now(), 'updated_at' => now()]);
    app(RoleAbilities::class)->forget();
    $clerk = User::factory()->create(['role_id' => $role->id]);

    $page = Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(ReceiptModeChanges::class);

    $this->actingAs($clerk);

    $page->call('export')->assertNoFileDownloaded();
    Livewire::test(ReceiptModeChanges::class)->assertForbidden();
});
