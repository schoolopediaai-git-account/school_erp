<?php

use App\Events\FeePaymentRecorded;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Livewire\Fees\CollectFees;
use App\Models\AcademicSession;
use App\Models\Accounts\BankClearance;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Enrollment;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Accounts\ChequeService;
use App\Services\Accounts\FinancialYearService;
use App\Services\FeeCollectionService;
use App\Services\FeeEntryRemovalService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\StudentErasureService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Fee money reaching accounts (M10-17 events, M10-04 listener, M10-09 check).
|
| Cash basis: a receipt is an RV (Dr cash/bank, Cr each fee head, Cr late
| fine), a cancellation reverses it, a refund is a PV. What the fee side
| collected and what accounts credited to fee income must always agree.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $this->fees = app(FeeStructureService::class);
    $this->feeLedger = app(FeeLedgerService::class);
    $this->counter = app(FeeCollectionService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->transport = $this->fees->saveHead(['code' => 'TRN', 'name' => 'Transport', 'kind_code' => 'TRANSPORT']);

    $plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $this->fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'TRN', 'amount' => 8000],
    ]);
    $this->fees->setScopes($version, [['school_class_id' => $five->id]]);
    $this->fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Yashvi', 'last_name' => 'Lalwani', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE',
    ]);

    $assignment = $this->feeLedger->assign($this->student, $version);
    $this->feeLedger->raiseDemands($assignment, '2026-04-01');

    /** Credits to fee income (each head + late fine + advance) over a range. */
    $this->creditedToFees = function (string $from, string $to): string {
        $ids = [
            $this->chart->ledgerForFeeHead($this->tuition->id)->id,
            $this->chart->ledgerForFeeHead($this->transport->id)->id,
            $this->chart->ledgerId('late_fine'),
            $this->chart->ledgerId('advance_fee'),
        ];

        $net = '0.00';
        foreach ($this->balances->movements($ids, $from, $to) as $m) {
            $net = bcsub($net, $m['net'], 2); // income is credit: -net
        }

        return $net;
    };
});

it('posts a receipt as one RV: Dr the money ledger, Cr each fee head and the late fine', function () {
    $receipt = $this->counter->collect($this->student, 20000, ['mode_code' => 'CASH']);

    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));

    expect($voucher)->not->toBeNull()
        ->and($voucher->type)->toBe(Voucher::RECEIPT)
        ->and($voucher->voucher_date->toDateString())->toBe('2026-10-02')
        ->and($voucher->total_amount)->toBe('20000.00')
        ->and($voucher->source_type)->toBe('fee_receipt');

    // Both quarters are past due, so a fine was collected too.
    expect((float) $receipt->fine_amount)->toBeGreaterThan(0.0);

    $lines = $voucher->lines;
    expect($lines->where('ledger_id', $this->ledger('cash')->id)->sum('debit_amount'))->toEqual(20000.0);
    expect((float) $lines->where('ledger_id', $this->ledger('late_fine')->id)->sum('credit_amount'))->toEqual((float) $receipt->fine_amount);

    $headCredit = (float) $lines->whereIn('ledger_id', [
        $this->chart->ledgerForFeeHead($this->tuition->id)->id,
        $this->chart->ledgerForFeeHead($this->transport->id)->id,
    ])->sum('credit_amount');
    expect(round($headCredit, 2))->toEqual(round((float) $receipt->lines->sum('principal_amount'), 2));

    expect($this->balances->balance($this->ledger('cash')->id))->toBe('20000.00');
});

it('sends a UPI receipt to the bank ledger', function () {
    $receipt = $this->counter->collect($this->student, 5000, ['mode_code' => 'UPI']);

    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));
    expect($voucher->lines->first()->ledger_id)->toBe($this->chart->ledgerForPaymentMode('UPI')->id)
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('5000.00')
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('0.00');
});

it('sends a receipt to the bank account picked at the counter, and keeps it on the receipt', function () {
    $sbi = Ledger::query()->create(['account_group_id' => $this->chart->group('bank_accounts')->id, 'name' => 'Fees A/c', 'kind' => 'bank', 'account_no' => '30123456789', 'is_active' => true]);

    $receipt = $this->counter->collect($this->student, 5000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $sbi->id]);

    expect($receipt->deposit_ledger_id)->toBe($sbi->id)
        ->and($receipt->depositAccount->moneyLabel())->toContain('6789')
        ->and($this->balances->balance($sbi->id))->toBe('5000.00')
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('0.00');
});

it('refuses a deposit account that is not one of the school bank accounts in use', function () {
    $closed = Ledger::query()->create(['account_group_id' => $this->chart->group('bank_accounts')->id, 'name' => 'Old A/c', 'kind' => 'bank', 'is_active' => false]);

    expect(fn () => $this->counter->collect($this->student, 5000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $closed->id]))
        ->toThrow(DomainRefusal::class);
    expect(fn () => $this->counter->collect($this->student, 5000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->ledger('cash')->id]))
        ->toThrow(DomainRefusal::class);
});

it('keeps cash in the cash ledger even when an account was picked', function () {
    $receipt = $this->counter->collect($this->student, 2000, ['mode_code' => 'CASH', 'deposit_ledger_id' => $this->ledger('bank')->id]);

    expect($receipt->deposit_ledger_id)->toBeNull()
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('2000.00');
});

it('offers the bank accounts with their account number on Collect fees, the mode own account first', function () {
    $sbi = Ledger::query()->create(['account_group_id' => $this->chart->group('bank_accounts')->id, 'name' => 'Fees A/c', 'kind' => 'bank', 'account_no' => '30123456789', 'is_active' => true]);

    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        // The field itself, not its name: the walk-through names it too.
        ->assertDontSeeHtml('name="depositLedgerId"')
        ->set('modeCode', 'UPI')
        ->assertSeeHtml('name="depositLedgerId"')
        ->assertSee('A/c 30123456789')
        ->assertSet('depositLedgerId', (string) $this->chart->ledgerForPaymentMode('UPI')->id)
        ->set('depositLedgerId', (string) $sbi->id)
        ->call('selectAll', true)
        ->set('amount', '1500')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    expect(FeeReceipt::query()->latest('id')->value('deposit_ledger_id'))->toBe($sbi->id)
        ->and($this->balances->balance($sbi->id))->toBe('1500.00');
});

it('agrees with the fee side: total collected equals total credited to fee income over a range (M10-09)', function () {
    $this->counter->collect($this->student, 7000, ['mode_code' => 'CASH']);
    $this->counter->collect($this->student, 3333.33, ['mode_code' => 'UPI']);
    $this->travelTo(Carbon::parse('2026-10-05 11:00:00'));
    $this->counter->collect($this->student, 12500, ['mode_code' => 'CHEQUE', 'instrument_no' => '000123']);
    // An over-payment beyond everything owed is held as an advance.
    $this->counter->collect($this->student, 30000, ['mode_code' => 'CASH']);

    $collected = number_format((float) FeeReceipt::query()->issued()
        ->whereBetween('receipt_date', ['2026-10-01', '2026-10-31'])->sum('total_amount'), 2, '.', '');

    expect(($this->creditedToFees)('2026-10-01', '2026-10-31'))->toBe($collected);

    $money = bcadd(
        $this->balances->balance($this->ledger('cash')->id),
        $this->balances->balance($this->ledger('bank')->id),
        2,
    );
    expect($money)->toBe($collected);
});

it('nets a cancelled receipt to zero', function () {
    $keep = $this->counter->collect($this->student, 4000, ['mode_code' => 'CASH']);
    $receipt = $this->counter->collect($this->student, 6000, ['mode_code' => 'CASH']);

    $this->counter->cancel($receipt, 'Wrong student');

    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));
    expect($voucher->status)->toBe(Voucher::CANCELLED)
        ->and($voucher->reversal)->not->toBeNull();

    expect($this->balances->balance($this->ledger('cash')->id))->toBe('4000.00');
    expect(($this->creditedToFees)('2026-04-01', '2027-03-31'))->toBe('4000.00');
    expect($this->posting->bySourceKey(FeePoster::receiptKey($keep->id))->status)->toBe(Voucher::POSTED);
});

it('posts one voucher however many times the event is heard', function () {
    $receipt = $this->counter->collect($this->student, 2500, ['mode_code' => 'CASH']);

    foreach (range(1, 5) as $i) {
        event(FeePaymentRecorded::fromReceipt($receipt));
    }

    expect(Voucher::query()->where('source_key', FeePoster::receiptKey($receipt->id))->count())->toBe(1)
        ->and(Voucher::query()->count())->toBe(1)
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('2500.00');
});

it('pays a refund out of cash, from the advance the student held', function () {
    $this->counter->collect($this->student, 60000, ['mode_code' => 'CASH']); // more than owed: an advance

    $advance = (float) FeeReceipt::query()->latest('id')->value('advance_amount');
    expect($advance)->toBeGreaterThan(0.0);

    $entry = $this->feeLedger->refund($this->student, 1000, 'Paid twice by mistake');

    $voucher = $this->posting->bySourceKey(FeePoster::refundKey($entry->id));
    expect($voucher->type)->toBe(Voucher::PAYMENT)
        ->and($voucher->total_amount)->toBe('1000.00');

    expect($this->balances->balance($this->ledger('cash')->id))->toBe('59000.00');
    expect($this->balances->balance($this->ledger('advance_fee')->id))
        ->toBe(number_format(-($advance - 1000), 2, '.', ''));
    expect($this->balances->balance($this->ledger('suspense')->id))->toBe('0.00');
});

it('never breaks a receipt when accounts refuses, and the back-fill posts it later, once', function () {
    app(FinancialYearService::class)->lockMonth('2026-10-02');

    $receipt = $this->counter->collect($this->student, 8000, ['mode_code' => 'CASH']);

    // The receipt stands; accounts has nothing yet.
    expect($receipt->status)->toBe(FeeReceipt::ISSUED)
        ->and($this->posting->bySourceKey(FeePoster::receiptKey($receipt->id)))->toBeNull();

    app(FinancialYearService::class)->unlockMonth('2026-10-02');

    $this->artisan('accounts:post-fees', ['--dry-run' => true])->assertSuccessful();
    expect(Voucher::query()->count())->toBe(0);

    $this->artisan('accounts:post-fees')->assertSuccessful();
    expect($this->posting->bySourceKey(FeePoster::receiptKey($receipt->id)))->not->toBeNull();

    $count = Voucher::query()->count();
    $this->artisan('accounts:post-fees')->assertSuccessful();
    expect(Voucher::query()->count())->toBe($count);
    expect($this->balances->balance($this->ledger('cash')->id))->toBe('8000.00');
});

it('back-fills a receipt cancelled before accounts saw it as a voucher and its reversal', function () {
    app(FinancialYearService::class)->lockMonth('2026-10-02');
    $receipt = $this->counter->collect($this->student, 3000, ['mode_code' => 'CASH']);
    $this->counter->cancel($receipt, 'Duplicate');
    app(FinancialYearService::class)->unlockMonth('2026-10-02');

    $this->artisan('accounts:post-fees')->assertSuccessful();

    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));
    expect($voucher->status)->toBe(Voucher::CANCELLED)
        ->and(Voucher::query()->count())->toBe(2)
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('0.00');

    $this->artisan('accounts:post-fees')->assertSuccessful();
    expect(Voucher::query()->count())->toBe(2);
});

it('posts nothing for a waiver in cash basis', function () {
    $this->counter->waiveOff($this->student, 500, 'Hardship');

    expect(Voucher::query()->count())->toBe(0);
});

it('parks a refund that names no head and had no advance behind it in suspense', function () {
    $this->counter->collect($this->student, 5000, ['mode_code' => 'CASH']);

    $entry = $this->feeLedger->refund($this->student, 700, 'Fee returned on leaving');

    expect($this->posting->bySourceKey(FeePoster::refundKey($entry->id))->total_amount)->toBe('700.00')
        ->and($this->balances->balance($this->ledger('suspense')->id))->toBe('700.00')
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('4300.00');
});

it('takes a deleted receipt out of accounts, its reversal too, and moves no other balance', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($admin);
    $removal = app(FeeEntryRemovalService::class);

    $kept = $this->counter->collect($this->student, 2000, ['mode_code' => 'CASH']);
    $gone = $this->counter->collect($this->student, 5000, ['mode_code' => 'CASH']);

    $removal->receipt($gone, 'Entered twice', $admin);

    // In no book: one voucher left, and its lines are the only ones.
    expect(Voucher::query()->count())->toBe(1)
        ->and(VoucherLine::query()->distinct()->pluck('voucher_id')->all())->toBe([Voucher::query()->value('id')])
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('2000.00')
        ->and(($this->creditedToFees)('2026-10-01', '2026-10-31'))->toBe('2000.00');

    // Kept behind, as a pair; the event heard again changes nothing.
    $hidden = Voucher::query()->withoutGlobalScope(Voucher::NOT_REMOVED)->whereNotNull('removed_at')->get();
    expect($hidden)->toHaveCount(2);
    $this->artisan('accounts:post-fees')->assertSuccessful();
    expect(Voucher::query()->count())->toBe(1);

    // One cancelled first, then deleted.
    $this->counter->cancel($kept, 'Wrong amount');
    expect(Voucher::query()->count())->toBe(2);
    $removal->receipt($kept, 'Wrong amount', $admin);
    expect(Voucher::query()->count())->toBe(0)
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('0.00');

    // The next voucher does not take a number already used.
    $next = $this->counter->collect($this->student, 1000, ['mode_code' => 'CASH']);
    expect($hidden->pluck('number')->all())->not->toContain($this->posting->bySourceKey(FeePoster::receiptKey($next->id))->number);
});

it('refuses to delete a receipt in a locked month or matched with the bank, and changes nothing', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($admin);
    $removal = app(FeeEntryRemovalService::class);

    $receipt = $this->counter->collect($this->student, 5000, ['mode_code' => 'UPI']);
    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));
    $line = $voucher->lines->firstWhere('ledger_id', $this->ledger('bank')->id);

    $clearance = BankClearance::query()->create([
        'school_id' => $this->school->id, 'company_id' => $voucher->company_id, 'voucher_line_id' => $line->id,
        'cleared_on' => '2026-10-02',
    ]);
    expect(fn () => $removal->receipt($receipt, 'Entered twice', $admin))->toThrow(DomainRefusal::class, 'matched with the bank');
    $clearance->delete();

    app(FinancialYearService::class)->lockMonth('2026-10-02', $admin->id);
    expect(fn () => $removal->receipt($receipt, 'Entered twice', $admin))->toThrow(DomainRefusal::class, 'locked');

    expect($receipt->refresh()->status)->toBe(FeeReceipt::ISSUED)
        ->and(Voucher::query()->count())->toBe(1)
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('5000.00');
});

it('deletes one fee of a receipt everywhere and keeps the rest of it', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($admin);
    $removal = app(FeeEntryRemovalService::class);

    $receipt = $this->counter->collect($this->student, 20000, ['mode_code' => 'CASH']);
    $parts = $removal->parts($receipt);
    expect(count($parts))->toBeGreaterThan(2);

    $lineId = array_key_first($parts);
    $gone = $parts[$lineId]['amount'];
    $owed = $this->feeLedger->balanceOf($this->student);
    $old = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id))->number;

    expect(fn () => $removal->receipt($receipt, 'Wrong fee', $admin, []))->toThrow(DomainRefusal::class, 'Tick the fees')
        ->and(fn () => $removal->receipt($receipt, 'Wrong fee', $admin, [999999]))->toThrow(DomainRefusal::class, 'Tick the fees');

    $removal->receipt($receipt, 'Wrong fee', $admin, [$lineId]);
    $left = FeeReceipt::query()->with('lines')->findOrFail($receipt->id);

    // The receipt: same number, less that fee.
    expect($left->receipt_no)->toBe($receipt->receipt_no)
        ->and($left->status)->toBe(FeeReceipt::ISSUED)
        ->and((float) $left->total_amount)->toBe(round(20000 - $gone, 2))
        ->and($left->lines)->toHaveCount(count($parts) - 1)
        ->and(round((float) $left->lines->sum('principal_amount') + (float) $left->lines->sum('fine_amount') + (float) $left->advance_amount, 2))->toBe((float) $left->total_amount);

    // The student owes it again, and the statement shows neither the payment nor a reversal.
    expect(round($this->feeLedger->balanceOf($this->student) - $owed, 2))->toBeGreaterThanOrEqual($gone)
        ->and(FeeLedgerEntry::query()->where('student_id', $this->student->id)->where('type', 'reversal')->count())->toBe(0)
        ->and(FeeLedgerEntry::query()->where('student_id', $this->student->id)->where('type', 'payment')->count())->toBe(count($parts) - 1);

    // Accounts: one voucher, for what is left, agreeing with the fee side.
    expect(Voucher::query()->count())->toBe(1)
        ->and((float) Voucher::query()->value('total_amount'))->toBe((float) $left->total_amount)
        ->and(Voucher::query()->value('number'))->not->toBe($old)
        ->and((float) $this->balances->balance($this->ledger('cash')->id))->toBe((float) $left->total_amount)
        ->and((float) ($this->creditedToFees)('2026-10-01', '2026-10-31'))->toBe((float) $left->total_amount);

    // Another one, then the rest: nothing is left anywhere.
    $removal->receipt($left, 'Wrong fee', $admin, [array_key_first($removal->parts($left))]);
    $left = FeeReceipt::query()->findOrFail($receipt->id);
    $this->artisan('accounts:post-fees')->assertSuccessful();
    expect((float) $this->balances->balance($this->ledger('cash')->id))->toBe((float) $left->total_amount);

    $removal->receipt($left, 'Wrong fee', $admin, array_keys($removal->parts($left)));
    expect(FeeReceipt::query()->count())->toBe(0)
        ->and(Voucher::query()->count())->toBe(0)
        ->and(FeeLedgerEntry::query()->where('student_id', $this->student->id)->whereIn('type', ['payment', 'reversal'])->count())->toBe(0)
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('0.00');
});

it('lowers the cheque when one fee goes, and takes it off the list when the receipt goes', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($admin);
    $removal = app(FeeEntryRemovalService::class);
    $list = fn () => app(ChequeService::class)->registerQuery(null, null, '2026-04-01', '2027-03-31')->get();

    $receipt = $this->counter->collect($this->student, 20000, ['mode_code' => 'CHEQUE', 'instrument_no' => '004512', 'instrument_date' => '2026-10-02']);
    expect($list())->toHaveCount(1);

    $removal->receipt($receipt, 'Wrong fee', $admin, [array_key_first($removal->parts($receipt))]);
    $left = FeeReceipt::query()->findOrFail($receipt->id);
    expect((float) $list()->first()->amount)->toBe((float) $left->total_amount);

    $removal->receipt($left, 'Wrong', $admin);
    expect($list())->toHaveCount(0);
});

it('keeps a fee that is counted as collected and one deleted apart in the next payment', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($admin);

    $receipt = $this->counter->collect($this->student, 5000, ['mode_code' => 'CASH']);
    app(FeeEntryRemovalService::class)->receipt($receipt, 'Wrong child', $admin);

    // Collecting again works, and cancelling that one undoes only that one.
    $again = $this->counter->collect($this->student, 5000, ['mode_code' => 'CASH']);
    $before = $this->feeLedger->balanceOf($this->student);
    $this->counter->cancel($again, 'Test');
    expect(round($this->feeLedger->balanceOf($this->student) - $before, 2))->toBe(5000.0)
        ->and($again->receipt_no)->not->toBe($receipt->receipt_no);
});

it('lets the super admin erase a student with every fee record and its Accounts vouchers, moving no other balance', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($admin);

    $other = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Rohit', 'category_code' => 'GEN']);
    $otherReceipt = $this->counter->collect($other, 1500, ['mode_code' => 'CASH']);

    $kept = $this->counter->collect($this->student, 2000, ['mode_code' => 'CASH']);
    $this->counter->cancel($kept, 'Wrong amount');
    $this->counter->collect($this->student, 5000, ['mode_code' => 'CASH']);

    $counts = app(StudentErasureService::class)->eraseWithLinks($this->student, $admin);

    expect(Student::withTrashed()->find($this->student->id))->toBeNull()
        ->and(FeeReceipt::query()->withoutGlobalScopes()->where('student_id', $this->student->id)->exists())->toBeFalse()
        ->and(FeeLedgerEntry::query()->withoutGlobalScopes()->where('student_id', $this->student->id)->exists())->toBeFalse()
        ->and($counts['vouchers'] ?? 0)->toBe(3)
        // Only the other student's voucher is left, with its lines.
        ->and(Voucher::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(Voucher::query()->value('source_id'))->toBe($otherReceipt->id)
        ->and(VoucherLine::query()->withoutGlobalScopes()->distinct()->pluck('voucher_id')->all())->toBe([Voucher::query()->value('id')])
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('1500.00');
});

it('refuses erasing with linked records when a voucher is matched with the bank, and changes nothing', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($admin);

    $receipt = $this->counter->collect($this->student, 5000, ['mode_code' => 'UPI']);
    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));
    BankClearance::query()->create([
        'school_id' => $this->school->id, 'company_id' => $voucher->company_id,
        'voucher_line_id' => $voucher->lines->firstWhere('ledger_id', $this->ledger('bank')->id)->id,
        'cleared_on' => '2026-10-02',
    ]);

    expect(fn () => app(StudentErasureService::class)->eraseWithLinks($this->student, $admin))
        ->toThrow(DomainRefusal::class, 'matched with the bank');

    expect(Student::find($this->student->id))->not->toBeNull()
        ->and($receipt->refresh()->status)->toBe(FeeReceipt::ISSUED)
        ->and(Voucher::query()->count())->toBe(1);
});

it('never lets anyone but the super admin erase with linked records', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    expect(fn () => app(StudentErasureService::class)->eraseWithLinks($this->student, $admin))
        ->toThrow(DomainRefusal::class, 'Only the super admin');
    expect(Student::find($this->student->id))->not->toBeNull();
});
