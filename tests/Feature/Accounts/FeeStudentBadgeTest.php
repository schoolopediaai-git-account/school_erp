<?php

use App\Livewire\Accounts\Bank;
use App\Livewire\Accounts\Dashboard;
use App\Livewire\Accounts\DayBook;
use App\Livewire\Accounts\Ledgers;
use App\Livewire\Accounts\Reports;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Services\Accounts\FeeReceiptStudents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/* The admission number under every fee voucher in Accounts, opening Collect fees. */

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'admission_no' => 'ADM7988']);
    $receipt = FeeReceipt::query()->create([
        'school_id' => $this->school->id, 'academic_session_id' => AcademicSession::query()->value('id'),
        'student_id' => $this->student->id, 'receipt_no' => 'T/1', 'receipt_date' => '2026-10-02',
        'mode_code' => 'CASH', 'total_amount' => 500, 'status' => FeeReceipt::ISSUED,
    ]);
    $this->voucher = $this->posting->post([
        'type' => Voucher::RECEIPT, 'voucher_date' => '2026-10-02', 'narration' => 'Fee receipt T/1',
        'source_key' => "fee_receipt:{$receipt->id}:paid", 'source_type' => 'fee_receipt', 'source_id' => $receipt->id,
    ], [
        ['ledger_id' => $this->ledger('bank')->id, 'debit' => '500'],
        ['ledger_id' => $this->ledger('late_fine')->id, 'credit' => '500'],
    ]);
    $this->link = e(route('fees.collect', ['search' => 'ADM7988', 'student' => $this->student->id]));
    $this->range = ['from' => '2026-10-01', 'to' => '2026-10-02'];
});

it('shows the admission number with its Collect fees link on every Accounts screen', function () {
    $bank = $this->ledger('bank')->id;

    foreach ([['report' => 'ledger', 'ledger' => $bank], ['report' => 'bank', 'ledger' => $bank]] as $q) {
        Livewire::withQueryParams($q + $this->range)->test(Reports::class)->assertSee('ADM7988')->assertSeeHtml($this->link);
    }

    Livewire::withQueryParams($this->range)->test(DayBook::class)->assertSeeHtml($this->link)
        ->call('show', $this->voucher->id)->assertSeeHtml($this->link);
    Livewire::test(Ledgers::class)->call('openStatement', $bank)->assertSeeHtml($this->link);
    Livewire::test(Dashboard::class)->assertSeeHtml($this->link);
    Livewire::withQueryParams(['tab' => 'reconcile'])->test(Bank::class)
        ->set('tab', 'reconcile')->set('bankLedgerId', $bank)->assertSeeHtml($this->link);

    foreach (['closing', 'petty', 'cheques'] as $tab) {
        Livewire::test(Bank::class)->set('tab', $tab)->assertOk();
    }
});

it('finds the student of a reversal, and none for a voucher typed by hand', function () {
    $reversal = $this->posting->cancel($this->voucher, 'Wrong');
    $hand = $this->posting->income($this->ledger('donation')->id, '10', $this->ledger('cash')->id, '2026-10-02', 'Donation');

    $found = app(FeeReceiptStudents::class)->forVouchers([$this->voucher->id, $reversal->id, $hand->id, null]);

    expect(array_keys($found))->toEqualCanonicalizing([$this->voucher->id, $reversal->id])
        ->and($found[$reversal->id]['id'])->toBe($this->student->id);
});

it('shows the number without a link to somebody who may not collect fees', function () {
    Gate::before(fn ($user, string $ability) => $ability === 'fees.collect' ? false : null);

    $this->blade('<x-fee-student-badge :student="$s" />', ['s' => ['id' => 1, 'admission_no' => 'ADM7988', 'name' => 'A', 'lwtc' => false]])
        ->assertSee('ADM7988')->assertDontSee('href');
});

it('finds a fee receipt by its number on Receipts & Payments, leaving the report as it is', function () {
    $this->posting->income($this->ledger('donation')->id, '10', $this->ledger('cash')->id, '2026-10-02', 'A donation');
    $page = Livewire::withQueryParams(['report' => 'receipts'] + $this->range)->test(Reports::class)->assertDontSee('Search result');
    $before = $page->viewData('table');

    $page->set('search', 'T/1')->assertSee('Search result')->assertSee('1 entry found.')->assertSee('Fee receipt T/1')->assertSeeHtml($this->link)->assertDontSee('A donation');
    expect($page->viewData('table'))->toEqual($before);

    $page->set('search', $this->voucher->number)->assertSee('Fee receipt T/1');
    $page->set('search', 'zzz-none')->assertSee('No entries match');
    $page->set('search', 'T/1')->set('from', '2026-09-01')->set('to', '2026-09-30')->assertSee('No entries match');
});
