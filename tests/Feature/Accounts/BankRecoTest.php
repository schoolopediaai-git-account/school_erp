<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Bank;
use App\Models\Accounts\BankClearance;
use App\Models\Accounts\BankStatementLine;
use App\Models\Accounts\VoucherLine;
use App\Services\Accounts\BankReconciliationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;
use Tests\Fakes\RecordingProgressStream;

/*
| Bank reconciliation (M10-23): statement upload, auto-match by amount and
| date, manual clearing, posting charges from the statement, and the BRS
| agreeing with the statement's closing balance.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00:00'));
    $this->setUpAccounts();
    $this->reco = app(BankReconciliationService::class);
    $this->bankId = $this->ledger('bank')->id;

    // Books: opening 50,000; a fee deposit of 8,000 on 2 Oct; electricity
    // paid by cheque 3,000 on 3 Oct (not yet presented); 1,200 deposited on
    // 9 Oct (not yet credited).
    $this->posting->transfer($this->ledger('capital_fund')->id, $this->bankId, '50000', '2026-09-30', 'Opening');
    $this->posting->income($this->chart->ledgerId('misc_income'), '8000', $this->bankId, '2026-10-02', 'Fees deposited');
    $this->posting->expense($this->chart->ledgerId('electricity'), '3000', $this->bankId, '2026-10-03', 'Electricity cheque 112');
    $this->posting->income($this->chart->ledgerId('misc_income'), '1200', $this->bankId, '2026-10-09', 'Cash deposited');

    $this->csv = function (string $body): string {
        $path = tempnam(sys_get_temp_dir(), 'stmt').'.csv';
        file_put_contents($path, $body);

        return $path;
    };
});

it('reads a statement with the bank’s own headings and skips a second upload', function () {
    $path = ($this->csv)("SBI Account Statement\nAccount No: 1234\n\nTxn Date,Narration,Chq./Ref.No.,Withdrawal Amt.,Deposit Amt.,Closing Balance\n30-Sep-2026,OPENING CREDIT,,,\"50,000.00\",\"50,000.00\"\n04/10/2026,BY CLG FEES,,,8000.00,58000.00\n05/10/2026,SMS CHARGES,,17.70,,57982.30\n");

    $read = $this->reco->inspect($path);

    expect($read['header_row'])->toBe(3)
        ->and($read['mapping'])->toBe(['date' => 0, 'description' => 1, 'reference' => 2, 'withdrawal' => 3, 'deposit' => 4, 'balance' => 5]);

    $first = $this->reco->import($this->bankId, $path, $read['header_row'], $read['mapping']);
    $second = $this->reco->import($this->bankId, $path, $read['header_row'], $read['mapping']);

    expect($first['imported'])->toBe(3)
        ->and($second['imported'])->toBe(0)
        ->and($second['duplicates'])->toBe(3)
        ->and(BankStatementLine::query()->where('debit_amount', '17.70')->sole()->txn_date->toDateString())->toBe('2026-10-05');
});

it('auto-matches by amount within three days, posts the charge, and the BRS agrees', function () {
    $path = ($this->csv)("Date,Description,Reference,Withdrawal,Deposit,Balance\n30/09/2026,Opening,,,50000,50000\n04/10/2026,BY CLG FEES,,,8000,58000\n05/10/2026,SMS CHARGES,,17.70,,57982.30\n08/10/2026,INTEREST,,,45.00,58027.30\n");
    $read = $this->reco->inspect($path);
    $this->reco->import($this->bankId, $path, $read['header_row'], $read['mapping']);

    expect($this->reco->autoMatch($this->bankId))->toBe(2); // opening and fees

    $brs = $this->reco->brs($this->bankId, '2026-10-10');

    // Books 56,200 - 1,200 not yet credited + 3,000 not yet presented - 17.70 charges + 45 interest.
    expect($brs['books'])->toBe('56200.00')
        ->and($brs['deposits_total'])->toBe('1200.00')
        ->and($brs['payments_total'])->toBe('3000.00')
        ->and($brs['bank_debits_total'])->toBe('17.70')
        ->and($brs['bank_credits_total'])->toBe('45.00')
        ->and($brs['per_bank'])->toBe('58027.30')
        ->and($brs['statement_closing'])->toBe('58027.30')
        ->and($brs['agrees'])->toBeTrue();

    // Post the charges and the interest straight from the statement.
    foreach (BankStatementLine::query()->whereIn('debit_amount', ['17.70'])->orWhere('credit_amount', '45.00')->get() as $line) {
        $this->reco->postFromStatement($line->id);
    }

    $after = $this->reco->brs($this->bankId, '2026-10-10');

    expect($after['books'])->toBe('56227.30')
        ->and($after['bank_debits_total'])->toBe('0.00')
        ->and($after['bank_credits_total'])->toBe('0.00')
        ->and($after['agrees'])->toBeTrue()
        ->and($this->balances->balance($this->chart->ledgerId('bank_charges')))->toBe('17.70');

    // Posting the same line twice is refused.
    $charge = BankStatementLine::query()->where('debit_amount', '17.70')->sole();
    expect(fn () => $this->reco->postFromStatement($charge->id))->toThrow(DomainRefusal::class);
});

it('clears and un-clears by hand, and a typed closing that differs is shown', function () {
    $cheque = $this->reco->uncleared($this->bankId)->first(fn ($l) => (string) $l->credit_amount === '3000.00');

    $this->reco->clear($cheque->id, '2026-10-07');
    $this->reco->clear($cheque->id, '2026-10-07'); // twice is once

    expect(BankClearance::query()->count())->toBe(1)
        ->and($this->reco->brs($this->bankId, '2026-10-06')['payments_total'])->toBe('3000.00') // not yet cleared on the 6th
        ->and($this->reco->brs($this->bankId, '2026-10-10')['payments_total'])->toBe('0.00');

    $this->reco->unclear($cheque->id);
    expect(BankClearance::query()->count())->toBe(0);

    $brs = $this->reco->brs($this->bankId, '2026-10-10', '60000');
    expect($brs['agrees'])->toBeFalse()
        ->and($brs['statement_source'])->toBe('typed');

    // Only bank lines clear.
    $cashLine = VoucherLine::query()->where('ledger_id', $this->chart->ledgerId('misc_income'))->first();
    expect(fn () => $this->reco->clear($cashLine->id, '2026-10-07'))->toThrow(DomainRefusal::class);
});

it('leaves a cancelled voucher and its reversal out of the uncleared items', function () {
    $voucher = $this->posting->expense($this->chart->ledgerId('repairs'), '700', $this->bankId, '2026-10-08');
    $this->posting->cancel($voucher, 'Paid in cash instead');

    $amounts = $this->reco->uncleared($this->bankId)->map(fn ($l) => (string) ($l->debit_amount > 0 ? $l->debit_amount : $l->credit_amount))->all();

    expect($amounts)->not->toContain('700.00');
});

it('uploads, maps and matches from the screen', function () {
    Storage::fake('local');

    $content = 'Date,Particulars,Debit,Credit
04/10/2026,FEES,,8000
';

    $page = Livewire::test(Bank::class)
        ->call('showTab', 'reconcile')
        ->call('startUpload')
        ->set('statementFile', UploadedFile::fake()->createWithContent('statement.csv', $content))
        ->assertHasNoErrors();

    // Livewire's test upload keeps only the size of a fake file, not its
    // content: put the statement where the page saved it, and map the
    // columns as the mapping step would (the guess itself is covered above).
    $path = $page->get('statementPath');
    expect($path)->toStartWith('bank-statements/');
    Storage::disk('local')->put($path, $content);

    $page->set('mapping', ['date' => '0', 'description' => '1', 'reference' => '', 'withdrawal' => '2', 'deposit' => '3', 'balance' => ''])
        ->call('importStatement')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        ->assertSee('Bank Reconciliation Statement');

    expect(Storage::disk('local')->exists($path))->toBeFalse();
    expect(BankStatementLine::query()->sole()->matched_voucher_line_id)->not->toBeNull();
});

it('downloads the BRS as a PDF', function () {
    Livewire::test(Bank::class)
        ->call('showTab', 'reconcile')
        ->call('downloadBrs')
        ->assertRedirectContains('/print/');
});

it('shows the statement upload step by step: read, checked, saved, matched - with real counts', function () {
    Storage::fake('local');
    $progress = RecordingProgressStream::bind();

    // Four rows: two to save (the 8,000 matches the books), one with no
    // amount (nothing to save), one total row with no date (a problem).
    $content = 'Date,Particulars,Debit,Credit
04/10/2026,FEES,,8000
05/10/2026,SMS CHARGES,17.70,
06/10/2026,NOTHING,,
TOTAL,,17.70,8000
';

    $page = Livewire::test(Bank::class)
        ->call('showTab', 'reconcile')
        ->call('startUpload')
        ->set('statementFile', UploadedFile::fake()->createWithContent('statement.csv', $content));
    Storage::disk('local')->put($page->get('statementPath'), $content);
    $progress->forget();

    $page->set('mapping', ['date' => '0', 'description' => '1', 'reference' => '', 'withdrawal' => '2', 'deposit' => '3', 'balance' => ''])
        ->call('importStatement')
        ->assertHasNoErrors();

    $messages = $progress->messages();
    expect($messages[0]['steps'])->toBe(['Reading the statement', 'Checking the lines', 'Saving the lines', 'Matching with the books'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3, 4])
        ->and($progress->counts())->toContain('4 of 4 lines read', '4 of 4 lines', '2 of 2 lines')
        ->and(end($messages))->toMatchArray(['finished' => true, 'percent' => 100])
        ->and(array_column($messages, 'percent'))->toBe(collect($messages)->pluck('percent')->sort()->values()->all())
        ->and(BankStatementLine::query()->count())->toBe(2)
        ->and(BankStatementLine::query()->whereNotNull('matched_voucher_line_id')->count())->toBe(1);
});

it('reports nothing from the service when no progress callable is given, and counts the same either way', function () {
    $body = 'Date,Particulars,Debit,Credit
04/10/2026,FEES,,8000
05/10/2026,SMS,17.70,
';
    $seen = [];

    $first = $this->reco->import($this->bankId, ($this->csv)($body), 0, ['date' => 0, 'description' => 1, 'withdrawal' => 2, 'deposit' => 3]);
    $second = $this->reco->import($this->bankId, ($this->csv)($body), 0, ['date' => 0, 'description' => 1, 'withdrawal' => 2, 'deposit' => 3], null,
        function (int $done, ?int $total = null, ?string $phase = null) use (&$seen) {
            $seen[] = [$phase, $done, $total];
        });

    expect($first)->toMatchArray(['imported' => 2, 'duplicates' => 0])
        ->and($second)->toMatchArray(['imported' => 0, 'duplicates' => 2])
        ->and(array_values(array_unique(array_column($seen, 0))))->toBe(['read', 'check', 'save'])
        ->and(end($seen))->toBe(['save', 0, 0]);
});

it('gives back the lines not uploaded as they were, with why, and takes that file back fixed (owner 2026-11-13)', function () {
    Storage::fake('local');

    // 04/10 is in from an earlier statement.
    $earlier = ($this->csv)("Date,Particulars,Debit,Credit\n04/10/2026,FEES,,8000\n");
    $this->reco->import($this->bankId, $earlier, 0, ['date' => 0, 'description' => 1, 'withdrawal' => 2, 'deposit' => 3]);

    $content = "Date,Particulars,Debit,Credit\n04/10/2026,FEES,,8000\n05/1O/2026,SMS CHARGES,17.70,\n06/10/2026,CHQ 114,abc,\n07/10/2026,MIXED,10,20\n08/10/2026,INTEREST,,55\nTotal,,27.70,8075\n";

    $page = Livewire::test(Bank::class)
        ->call('showTab', 'reconcile')
        ->call('startUpload')
        ->set('statementFile', UploadedFile::fake()->createWithContent('statement.csv', $content));
    Storage::disk('local')->put($page->get('statementPath'), $content);

    $page->set('mapping', ['date' => '0', 'description' => '1', 'reference' => '', 'withdrawal' => '2', 'deposit' => '3', 'balance' => ''])
        ->call('importStatement')
        ->assertHasNoErrors()
        // Lines were left out: the panel stays on what happened.
        ->assertSet('drawer', 'upload')
        ->assertSet('uploaded.imported', 1)
        ->assertSet('uploaded.left_out', 5)
        ->assertSee('Download 5 rows not imported (Excel)');

    $file = downloadedWorkbook($page->call('downloadNotImported'));
    $rows = workbookSheets($file)['Statement'];

    // The statement's own columns, the lines as they were, and why - the
    // total line too: it has amounts but no date.
    expect($rows[0])->toBe(['Date', 'Particulars', 'Debit', 'Credit', 'Why not imported'])
        ->and($rows)->toHaveCount(6)
        ->and($rows[1])->toBe(['04/10/2026', 'FEES', '', 8000, 'Row 2: Already uploaded on 10/10/2026.'])
        ->and($rows[2])->toBe(['05/1O/2026', 'SMS CHARGES', '17.70', '', 'Row 3: The date could not be read. Write it as dd/mm/yyyy.'])
        ->and($rows[3])->toBe(['06/10/2026', 'CHQ 114', 'abc', '', 'Row 4: The amount could not be read. Write it as a number, like 1500.00.'])
        ->and($rows[4][4])->toBe('Row 5: This line has both a withdrawal and a deposit. Keep one of them.')
        ->and($rows[5])->toBe(['Total', '', '27.70', 8075, 'Row 7: The date could not be read. Write it as dd/mm/yyyy.']);

    // Two fixed, the mixed line not: uploaded again as it is.
    $fixed = fixedWorkbook($file, function (array $rows) {
        $rows[2][0] = '05/10/2026';
        $rows[3][2] = 250;

        return $rows;
    });
    $path = (string) $fixed->getRealPath();
    $read = $this->reco->inspect($path);

    expect($read['header_row'])->toBe(0)
        ->and(array_slice($read['mapping'], 0, 5))->toBe(['date' => 0, 'description' => 1, 'reference' => null, 'withdrawal' => 2, 'deposit' => 3]);

    $again = $this->reco->import($this->bankId, $path, $read['header_row'], $read['mapping']);

    expect($again['imported'])->toBe(2)
        ->and($again['duplicates'])->toBe(1)
        ->and(array_column($again['left_out'], 'line'))->toBe([2, 5, 6])
        ->and(BankStatementLine::query()->where('description', 'FEES')->count())->toBe(1)
        ->and(BankStatementLine::query()->count())->toBe(4);
});

it('searches the statement lines, the uncleared and the cleared book lines', function () {
    $path = ($this->csv)("Txn Date,Narration,Chq./Ref.No.,Withdrawal Amt.,Deposit Amt.,Closing Balance\n05/10/2026,SMS CHARGES,,17.70,,57982.30\n06/10/2026,NEFT FROM TRUST,UTR998877,,500.00,58482.30\n");
    $read = $this->reco->inspect($path);
    $this->reco->import($this->bankId, $path, $read['header_row'], $read['mapping']);

    // The 8,000 fee deposit is cleared; the electricity cheque and the 1,200 are not.
    $fees = $this->reco->uncleared($this->bankId)->first(fn ($l) => (string) $l->debit_amount === '8000.00');
    $this->reco->clear($fees->id, '2026-10-04');

    $page = Livewire::test(Bank::class)
        ->call('showTab', 'reconcile')
        ->assertSee('SMS CHARGES')->assertSee('NEFT FROM TRUST')
        ->set('search', 'sms')
        ->assertSee('SMS CHARGES')->assertDontSee('NEFT FROM TRUST')
        ->set('search', '998877')
        ->assertSee('NEFT FROM TRUST')->assertDontSee('SMS CHARGES')
        ->set('search', '17.70')
        ->assertSee('SMS CHARGES')->assertDontSee('NEFT FROM TRUST');

    // Book lines: by narration, by the other ledger of the voucher, by amount.
    $page->set('search', 'cheque 112')
        ->assertSee('Electricity cheque 112')->assertDontSee('Cash deposited')
        ->set('search', 'Electricity')
        ->assertSee('Electricity cheque 112')->assertDontSee('Cash deposited')
        ->set('search', '1,200')
        ->assertSee('Cash deposited')->assertDontSee('Electricity cheque 112')
        // The cleared list (last 45 days) narrows too.
        ->set('search', 'Fees deposited')
        ->assertSee('Fees deposited')->assertDontSee('Electricity cheque 112')
        ->set('search', 'nothing like this')
        ->assertSee('No unmatched statement line matches')
        ->assertSee('No uncleared book entry matches')
        ->assertDontSee('Fees deposited');

    // The service, directly.
    expect($this->reco->uncleared($this->bankId, '2026-10-10', '3,000'))->toHaveCount(1)
        ->and($this->reco->uncleared($this->bankId, '2026-10-10', '_'))->toHaveCount(0)
        ->and($this->reco->recentlyCleared($this->bankId, '2026-09-01', '2026-10-10', '8000'))->toHaveCount(1)
        ->and($this->reco->recentlyCleared($this->bankId, '2026-09-01', '2026-10-10', '1200'))->toHaveCount(0)
        ->and($this->reco->statementLines($this->bankId, search: 'UTR998877')->count())->toBe(1);
});
