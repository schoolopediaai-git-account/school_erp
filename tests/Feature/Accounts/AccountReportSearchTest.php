<?php

use App\Livewire\Accounts\Ledgers;
use App\Livewire\Accounts\Reports;
use App\Models\Accounts\Ledger;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\VoucherLineSearch;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| The search box on the line reports (cash book, bank book, Ledger Vouchers,
| Group Vouchers) and in the Ledger Vouchers drawer on Accounts → Ledgers:
| a voucher number, a ledger or party name, narration or an amount narrows
| the lines; the opening and closing stay the books' own figures.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $id = fn (string $key) => $this->ledger($key)->id;

    $this->vendor = Ledger::query()->create([
        'account_group_id' => $this->chart->group('vendors')->id, 'name' => 'Kota Paper Mart', 'kind' => 'party', 'is_active' => true,
    ]);

    $this->fine = $this->posting->income($id('late_fine'), '5000', $id('cash'), '2026-05-10', 'Late fines');
    $this->stationery = $this->posting->expense($id('stationery'), '1200', $id('cash'), '2026-07-05', 'Registers', ['party_ledger_id' => $this->vendor->id]);
    $this->forms = $this->posting->income($id('form_sale'), '300', $id('cash'), '2026-08-05', 'Admission forms');
});

function searchCashBook(): Testable
{
    return Livewire::withQueryParams(['report' => 'cash', 'from' => '2026-04-01', 'to' => '2026-09-30'])->test(Reports::class);
}

it('narrows the cash book to a voucher number', function () {
    searchCashBook()
        ->assertSee('Late fines')
        ->assertSee('Registers')
        ->set('search', $this->fine->number)
        ->assertSee('Late fines')
        ->assertDontSee('Registers')
        ->assertDontSee('Admission forms')
        ->assertSee('Filtered:')
        // The opening and closing lines stay.
        ->assertSee('Opening balance')
        ->assertSee('Closing balance');
});

it('narrows the cash book to a ledger name and to a party name', function () {
    searchCashBook()
        ->set('search', $this->ledger('form_sale')->name)
        ->assertSee('Admission forms')
        ->assertDontSee('Late fines')
        ->assertDontSee('Registers')
        ->set('search', 'kota paper')
        ->assertSee('Registers')
        ->assertDontSee('Late fines')
        ->assertDontSee('Admission forms');
});

it('narrows the cash book to an amount, with or without commas', function () {
    searchCashBook()
        ->set('search', '5,000')
        ->assertSee('Late fines')
        ->assertDontSee('Registers')
        ->assertDontSee('Admission forms')
        ->set('search', '1200.00')
        ->assertSee('Registers')
        ->assertDontSee('Late fines');
});

it('says nothing matches instead of drawing an empty book', function () {
    searchCashBook()
        ->set('search', 'no such entry anywhere')
        ->assertDontSee('Late fines')
        ->assertDontSee('Registers')
        ->assertSee('No entries match "no such entry anywhere" in these dates.')
        ->set('search', '')
        ->assertSee('Late fines')
        ->assertDontSee('Filtered:');
});

it('goes back to page one when the search changes', function () {
    searchCashBook()
        ->call('gotoPage', 3)
        ->set('search', 'Registers')
        ->assertSet('paginators.page', 1);
});

it('searches the Ledger Vouchers report narration too', function () {
    Livewire::withQueryParams(['report' => 'ledger', 'ledger' => $this->ledger('cash')->id, 'from' => '2026-04-01', 'to' => '2026-09-30'])
        ->test(Reports::class)
        ->set('search', 'admission')
        ->assertSee('Admission forms')
        ->assertDontSee('Late fines');
});

it('keeps only the matching body lines and the books\' own opening and totals', function () {
    $reports = app(AccountReportService::class);
    $table = $reports->table($reports->cashBook('2026-04-01', '2026-09-30'));
    $narrowed = app(VoucherLineSearch::class)->tableRows($table, $this->stationery->number);

    expect(count($table['rows']))->toBe(3 + 3)
        ->and(count($narrowed['rows']))->toBe(1 + 3)
        ->and($narrowed['rows'][1]['voucher_id'])->toBe($this->stationery->id)
        ->and($narrowed['rows'][0])->toBe($table['rows'][0])
        ->and(array_slice($narrowed['rows'], -2))->toBe(array_slice($table['rows'], -2))
        ->and(app(VoucherLineSearch::class)->tableRows($table, '  '))->toBe($table);
});

it('carries the search into the Excel and PDF files', function () {
    $q = ['report' => 'cash', 'from' => '2026-04-01', 'to' => '2026-09-30', 'search' => 'Registers'];

    $this->get(route('accounts.reports.export', ['format' => 'xlsx'] + $q))->assertOk();
    $this->get(route('accounts.reports.export', ['format' => 'pdf', 'pdf' => 1] + $q))->assertOk()->assertHeader('Content-Type', 'application/pdf');

    searchCashBook()->set('search', 'Registers')->assertSeeHtml('search=Registers');
});

it('narrows the Ledger Vouchers drawer by voucher number, ledger name and amount', function () {
    $cash = $this->ledger('cash');

    Livewire::test(Ledgers::class)
        ->call('openStatement', $cash->id)
        ->assertSee($this->fine->number)
        ->assertSee($this->stationery->number)
        ->set('statementSearch', $this->fine->number)
        ->assertSee($this->fine->number)
        ->assertDontSee($this->stationery->number)
        ->assertSee('Filtered:')
        ->set('statementSearch', $this->ledger('stationery')->name)
        ->assertSee($this->stationery->number)
        ->assertDontSee($this->fine->number)
        ->set('statementSearch', '300')
        ->assertSee($this->forms->number)
        ->assertDontSee($this->fine->number)
        ->assertDontSee($this->stationery->number)
        ->set('statementSearch', 'no such entry anywhere')
        ->assertSee('No entries match "no such entry anywhere".')
        ->assertDontSee($this->forms->number);
});

it('clears the drawer search when the drawer closes or another ledger opens', function () {
    Livewire::test(Ledgers::class)
        ->call('openStatement', $this->ledger('cash')->id)
        ->set('statementSearch', 'Registers')
        ->call('closeStatement')
        ->assertSet('statementSearch', '')
        ->call('openStatement', $this->ledger('cash')->id)
        ->set('statementSearch', 'Registers')
        ->call('openStatement', $this->ledger('stationery')->id)
        ->assertSet('statementSearch', '');
});
