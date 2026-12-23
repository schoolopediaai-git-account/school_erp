<?php

use App\Listeners\Accounts\FeePoster;
use App\Models\Accounts\Voucher;
use App\Models\FeeHead;
use App\Models\Student;
use App\Services\Accounts\LedgerMasterService;
use App\Services\FeeCollectionService;
use App\Services\PreviousYearDuesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsUpAccounts;

/*
| Previous year pending fees in Accounts (owner, 2026-10-24): cash basis.
| Adding the line posts nothing; the money comes on the normal fee receipt,
| an RV crediting "Previous year fees" (previous_year_fees, under Fee income)
| through ChartOfAccountsService::FEE_HEAD_LEDGERS.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-24 10:00:00'));
    $this->setUpAccounts();

    $this->service = app(PreviousYearDuesService::class);
    $this->counter = app(FeeCollectionService::class);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'category_code' => 'GEN']);

    $this->addLine = fn (string $amount = '4500') => $this->service->add($this->student, ['amount' => $amount, 'for_year' => '2025-26'], $this->admin->id);
});

it('posts nothing when the line is added', function () {
    $before = Voucher::query()->count();

    ($this->addLine)();

    expect(Voucher::query()->count())->toBe($before)
        ->and($this->balances->balance($this->ledger('previous_year_fees')->id))->toBe('0.00');
});

it('credits Previous year fees when it is collected, not a ledger of its own', function () {
    $demandId = ($this->addLine)();

    $receipt = $this->counter->collect($this->student, 3000, ['mode_code' => 'CASH', 'demand_ids' => [$demandId]]);
    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));
    $income = $this->ledger('previous_year_fees');

    expect($voucher)->not->toBeNull()
        ->and($voucher->type)->toBe(Voucher::RECEIPT)
        ->and($voucher->total_amount)->toBe('3000.00')
        ->and((float) $voucher->lines->where('ledger_id', $this->ledger('cash')->id)->sum('debit_amount'))->toEqual(3000.0)
        ->and((float) $voucher->lines->where('ledger_id', $income->id)->sum('credit_amount'))->toEqual(3000.0)
        ->and($income->account_group_id)->toBe($this->chart->group('fee_income')->id)
        ->and($income->name)->toBe('Previous year fees')
        ->and($this->balances->balance($income->id))->toBe('-3000.00');

    // No "fee_head:<id>" ledger was made for the system head.
    $head = FeeHead::query()->where('system_key', 'previous_year_dues')->value('id');
    // scope-exempt: checking no ledger of that key exists in this school.
    expect(DB::table('ledgers')->where('school_id', $this->school->id)->where('system_key', 'fee_head:'.$head)->exists())->toBeFalse();
});

it('takes the money back out of Accounts when the receipt is cancelled', function () {
    $demandId = ($this->addLine)();
    $receipt = $this->counter->collect($this->student, 4500, ['mode_code' => 'CASH', 'demand_ids' => [$demandId]]);

    $this->counter->cancel($receipt, 'Wrong student');

    expect($this->balances->balance($this->ledger('previous_year_fees')->id))->toBe('0.00')
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('0.00')
        // Unpaid again, so it can be removed now.
        ->and($this->service->lines($this->student)[0]['removable'])->toBeTrue();
});

it('puts the ledger in place on first use for a chart laid down before it', function () {
    // scope-exempt: the test takes the ledger away as an older chart would not have it.
    DB::table('ledgers')->where('school_id', $this->school->id)->where('system_key', 'previous_year_fees')->delete();
    $this->chart->forget();

    $demandId = ($this->addLine)();
    $receipt = $this->counter->collect($this->student, 4500, ['mode_code' => 'CASH', 'demand_ids' => [$demandId]]);

    expect($this->posting->bySourceKey(FeePoster::receiptKey($receipt->id)))->not->toBeNull()
        ->and($this->ledger('previous_year_fees')->account_group_id)->toBe($this->chart->group('fee_income')->id)
        ->and($this->balances->balance($this->ledger('previous_year_fees')->id))->toBe('-4500.00');
});

it('cannot be switched off on Ledgers, since receipts post to it', function () {
    expect(app(LedgerMasterService::class)->maySwitchOff($this->ledger('previous_year_fees')))->toBeFalse();
});
