<?php

use App\Events\FeePaymentRecorded;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Livewire\Accounts\Bank;
use App\Models\AcademicSession;
use App\Models\Accounts\BankClearance;
use App\Models\Accounts\Cheque;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Lookup;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\Accounts\ChequeService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| The cheque register (M10-22): a fee cheque is registered from the receipt
| event; deposit, clear and bounce; a fee cheque's bounce cancels the receipt.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->cheques = app(ChequeService::class);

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
});

it('registers a fee cheque in hand from the receipt, once', function () {
    $receipt = $this->counter->collect($this->student, 10000, ['mode_code' => 'CHEQUE', 'instrument_no' => '000123']);

    $cheque = Cheque::query()->sole();
    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));

    expect($cheque->direction)->toBe(Cheque::RECEIVED)
        ->and($cheque->status)->toBe(Cheque::IN_HAND)
        ->and($cheque->amount)->toBe('10000.00')
        ->and($cheque->fee_receipt_id)->toBe($receipt->id)
        ->and($this->cheques->voucherOf($cheque)?->id)->toBe($voucher->id)
        ->and($cheque->party)->toContain('Yashvi');

    // A replayed event writes nothing new.
    $this->cheques->recordFeeCheque(FeePaymentRecorded::fromReceipt($receipt));
    expect(Cheque::query()->count())->toBe(1);
});

it('does not register cash receipts', function () {
    $this->counter->collect($this->student, 5000, ['mode_code' => 'CASH']);

    expect(Cheque::query()->count())->toBe(0);
});

it('deposits and clears a cheque, marking its bank line cleared', function () {
    $this->counter->collect($this->student, 10000, ['mode_code' => 'CHEQUE', 'instrument_no' => '000123']);
    $cheque = Cheque::query()->sole();

    $this->cheques->deposit($cheque, '2026-10-02');
    $this->travelTo(Carbon::parse('2026-10-05 10:00:00'));
    $cleared = $this->cheques->clear($cheque->refresh(), '2026-10-05');

    expect($cleared->status)->toBe(Cheque::CLEARED)
        ->and($cleared->cleared_on->toDateString())->toBe('2026-10-05')
        ->and(BankClearance::query()->count())->toBe(1)
        ->and(BankClearance::query()->sole()->cleared_on->toDateString())->toBe('2026-10-05');

    expect(fn () => $this->cheques->bounce($cleared, '2026-10-05', 'Late'))->toThrow(DomainRefusal::class, 'already');
});

it('bounces a fee cheque by cancelling the receipt, which reverses the voucher', function () {
    $receipt = $this->counter->collect($this->student, 10000, ['mode_code' => 'CHEQUE', 'instrument_no' => '000123']);
    $cheque = Cheque::query()->sole();
    $this->cheques->deposit($cheque, '2026-10-02');

    $bounced = $this->cheques->bounce($cheque->refresh(), '2026-10-02', 'Insufficient funds');

    $voucher = $this->posting->bySourceKey(FeePoster::receiptKey($receipt->id));

    expect($bounced->status)->toBe(Cheque::BOUNCED)
        ->and($bounced->bounce_reason)->toBe('Insufficient funds')
        ->and($receipt->refresh()->status)->toBe(FeeReceipt::CANCELLED)
        ->and($receipt->cancel_reason)->toContain('Cheque bounced')
        ->and($voucher->refresh()->status)->toBe(Voucher::CANCELLED)
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('0.00');
});

it('cancels the cheque when its receipt is cancelled at the counter', function () {
    $receipt = $this->counter->collect($this->student, 10000, ['mode_code' => 'CHEQUE', 'instrument_no' => '000123']);

    $this->counter->cancel($receipt, 'Wrong student');

    expect(Cheque::query()->sole()->status)->toBe(Cheque::CANCELLED);
});

it('bounces a cheque registered by hand by cancelling its voucher', function () {
    $voucher = $this->posting->income($this->chart->ledgerId('donation'), '25000', $this->ledger('bank')->id, '2026-10-01', 'Donation by cheque');

    $cheque = $this->cheques->register([
        'direction' => 'received', 'instrument_no' => '445566', 'bank_code' => 'HDFC', 'instrument_date' => '2026-10-01',
        'amount' => '25000', 'party' => 'Mr Mehta', 'voucher_number' => $voucher->number,
    ]);

    $this->cheques->bounce($cheque, '2026-10-02', 'Signature differs');

    expect($voucher->refresh()->status)->toBe(Voucher::CANCELLED)
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('0.00');

    expect(fn () => $this->cheques->register(['direction' => 'issued', 'instrument_date' => '2026-10-01', 'amount' => '10', 'voucher_number' => 'PV/2026-27/9999']))
        ->toThrow(DomainRefusal::class)
        ->and(fn () => $this->cheques->register(['direction' => 'issued', 'instrument_date' => '2026-10-01', 'amount' => '0']))
        ->toThrow(DomainRefusal::class);
});

it('runs the cheque register from the screen', function () {
    Livewire::test(Bank::class)
        ->call('showTab', 'cheques')
        ->call('startCheque')
        ->set('chequeForm.instrument_no', '778899')
        ->set('chequeForm.amount', '4500')
        ->set('chequeForm.direction', 'issued')
        ->set('chequeForm.party', 'Sharma Stationers')
        ->call('saveCheque')
        ->assertHasNoErrors()
        ->assertSee('778899')
        ->assertSee('Sharma Stationers');

    $cheque = Cheque::query()->sole();

    Livewire::test(Bank::class)
        ->call('showTab', 'cheques')
        ->call('askCheque', $cheque->id, 'bounce')
        ->assertSee('no entry in the books')
        ->call('applyCheque')
        ->assertHasErrors('actionReason')
        ->set('actionReason', 'Stopped')
        ->call('applyCheque')
        ->assertHasNoErrors();

    expect($cheque->refresh()->status)->toBe(Cheque::BOUNCED);
});

it('stores a cheque bank by id and always shows and searches the name from the Banks list', function () {
    Livewire::test(Bank::class)
        ->call('showTab', 'cheques')
        ->call('startCheque')
        ->set('chequeForm.instrument_no', '112233')
        ->set('chequeForm.amount', '1500')
        ->set('chequeForm.bank_code', 'NOT-A-BANK')
        ->call('saveCheque')
        ->assertHasErrors('chequeForm.bank_code')
        ->set('chequeForm.bank_code', 'HDFC')
        ->call('saveCheque')
        ->assertHasNoErrors()
        ->assertSee('HDFC Bank');

    $cheque = Cheque::query()->sole();
    $hdfc = Lookup::query()->where('school_id', 0)->where('type', 'bank')->where('code', 'HDFC')->firstOrFail();
    expect($cheque->bank_id)->toBe($hdfc->id)
        ->and($cheque->bank_code)->toBe('HDFC');

    // Renamed once on Settings -> Lists: every cheque reads the new name.
    $hdfc->update(['name' => 'HDFC Bank Ltd (renamed)']);
    app(LookupCatalogue::class)->forget();

    Livewire::test(Bank::class)
        ->call('showTab', 'cheques')
        ->assertSee('HDFC Bank Ltd (renamed)')
        ->set('search', 'renamed')
        ->assertSee('112233')
        ->set('search', 'Punjab National')
        ->assertDontSee('112233');

    // Editing loads the bank back into the form, and an empty pick clears it.
    Livewire::test(Bank::class)
        ->call('showTab', 'cheques')
        ->call('startCheque', $cheque->id)
        ->assertSet('chequeForm.bank_code', 'HDFC')
        ->set('chequeForm.bank_code', '')
        ->call('saveCheque')
        ->assertHasNoErrors();

    expect($cheque->refresh()->bank_id)->toBeNull();

    expect(fn () => $this->cheques->register(['direction' => 'received', 'instrument_date' => '2026-10-01', 'amount' => '10', 'bank_code' => 'NOPE']))
        ->toThrow(DomainRefusal::class);
});

it('copies the bank of a fee receipt paid by cheque, by id', function () {
    $receipt = $this->counter->collect($this->student, 10000, ['mode_code' => 'CHEQUE', 'instrument_no' => '000777']);
    Cheque::query()->delete();

    $sbi = Lookup::query()->where('school_id', 0)->where('type', 'bank')->where('code', 'SBI')->value('id');
    FeeReceipt::query()->whereKey($receipt->id)->toBase()->update(['bank_id' => $sbi]);

    $cheque = $this->cheques->recordFeeCheque(new FeePaymentRecorded(
        schoolId: $this->school->id, receiptId: $receipt->id, receiptNo: (string) $receipt->receipt_no,
        receiptDate: $receipt->receipt_date->toDateString(), modeCode: 'CHEQUE', totalAmount: '10000.00', heads: [], fineAmount: '0.00', advanceAmount: '0.00',
    ));

    expect($cheque?->bank_id)->toBe($sbi)
        ->and($cheque?->bankName())->toBe('State Bank of India');
});

it('searches the cheque register by voucher number and amount, with % taken literally', function () {
    $voucher = $this->posting->income($this->chart->ledgerId('donation'), '25000', $this->ledger('bank')->id, '2026-10-01', 'Donation by cheque');
    $this->cheques->register([
        'direction' => 'received', 'instrument_no' => '445566', 'instrument_date' => '2026-10-01',
        'amount' => '25000', 'party' => 'Mr Mehta', 'voucher_number' => $voucher->number,
    ]);
    $this->cheques->register([
        'direction' => 'issued', 'instrument_no' => '778899', 'instrument_date' => '2026-10-01',
        'amount' => '4500', 'party' => 'Sharma 50% off',
    ]);

    Livewire::test(Bank::class)
        ->call('showTab', 'cheques')
        ->assertSee('445566')->assertSee('778899')
        ->set('search', $voucher->number)
        ->assertSee('445566')->assertDontSee('778899')
        ->set('search', '4,500')
        ->assertSee('778899')->assertDontSee('445566')
        ->set('search', '%')
        ->assertSee('778899')->assertDontSee('445566')
        ->set('search', 'nobody-like-this')
        ->assertSee('No cheque in these dates matches')
        ->assertDontSee('778899');

    // A search is for the list it was typed on: another tab starts clean.
    Livewire::test(Bank::class)
        ->call('showTab', 'cheques')
        ->set('search', '445566')
        ->call('showTab', 'closing')
        ->assertSet('search', '');
});
