<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\VoucherEntry;
use App\Models\AcademicSession;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherEditLog;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\VendorService;
use App\Services\Accounts\VoucherEntryService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Voucher entry, Tally's way (M10-66 to M10-71): every type posts balanced
| lines, bill-wise New Ref / Agst Ref / Advance, Debit and Credit Notes,
| Alter with the same number and an edit log, and the refusals.
|
| Keyboard-agnostic: the keys only call these same methods.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->vendors = app(VendorService::class);
    $this->sharma = $this->vendors->createVendor(['name' => 'Sharma Stationers']);
});

/** Debits and credits of a voucher's lines, by ledger id. */
function linesOf(Voucher $v): array
{
    return $v->lines()->get()->map(fn ($l) => [$l->ledger_id, (string) $l->debit_amount, (string) $l->credit_amount])->all();
}

function aBill(object $t, string $amount, string $no = 'SS/221'): OpenItem
{
    return $t->vendors->recordBill($t->sharma->id, [
        'bill_no' => $no, 'bill_date' => '2026-09-20',
        'lines' => [['ledger_id' => app(ChartOfAccountsService::class)->ledgerId('stationery'), 'amount' => $amount]],
    ]);
}

it('posts a Payment in single entry: Dr the particular, Cr the account', function () {
    Livewire::test(VoucherEntry::class)
        ->assertSet('type', 'PV')
        ->assertSet('single', true)
        ->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('electricity')->id)
        ->set('lines.0.amount', '1,840.50')
        ->set('lines.0.narration', 'September bill')
        ->set('narration', 'PSPCL')
        ->call('save')
        ->assertHasNoErrors();

    $v = Voucher::query()->sole();
    expect($v->type)->toBe('PV')
        ->and($v->number)->toBe('PV/2026-27/0001')
        ->and($v->total_amount)->toBe('1840.50')
        ->and($v->source_type)->toBe(VoucherEntryService::SOURCE_TYPE)
        ->and(linesOf($v))->toBe([
            [$this->ledger('cash')->id, '0.00', '1840.50'],
            [$this->ledger('electricity')->id, '1840.50', '0.00'],
        ])
        ->and($v->lines()->get()[1]->narration)->toBe('September bill');
});

it('posts a Receipt, a Contra, a Journal and a Sales voucher, each balanced', function () {
    Livewire::test(VoucherEntry::class)
        ->call('switchType', 'RV')
        ->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('donation')->id)
        ->set('lines.0.amount', '5000')
        ->call('save')->assertHasNoErrors()
        // Contra: cash into the bank.
        ->call('switchType', 'CV')
        ->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('bank')->id)
        ->set('lines.0.amount', '3000')
        ->call('save')->assertHasNoErrors()
        // Journal in Dr/Cr lines: the difference fills the next line.
        ->call('switchType', 'JV')
        ->assertSet('single', false)
        ->set('lines.0.side', 'Dr')
        ->set('lines.0.ledger_id', $this->ledger('electricity')->id)
        ->set('lines.0.amount', '750')
        ->assertSet('lines.1.side', 'Cr')
        ->assertSet('lines.1.amount', '750.00')
        ->assertSet('lines.1.auto', true)
        ->set('lines.1.ledger_id', $this->ledger('suspense')->id)
        ->call('save')->assertHasNoErrors()
        // Sales as a plain voucher: Dr cash, Cr the sale ledger.
        ->call('switchType', 'SV')
        ->set('lines.0.ledger_id', $this->ledger('cash')->id)
        ->set('lines.0.amount', '1200')
        ->set('lines.1.ledger_id', $this->ledger('uniform_book_sale')->id)
        ->call('save')->assertHasNoErrors();

    $byType = Voucher::query()->get()->keyBy('type');
    expect($byType->keys()->sort()->values()->all())->toBe(['CV', 'JV', 'RV', 'SV']);

    expect(linesOf($byType['RV']))->toBe([[$this->ledger('cash')->id, '5000.00', '0.00'], [$this->ledger('donation')->id, '0.00', '5000.00']])
        ->and(linesOf($byType['CV']))->toBe([[$this->ledger('cash')->id, '0.00', '3000.00'], [$this->ledger('bank')->id, '3000.00', '0.00']])
        ->and(linesOf($byType['JV']))->toBe([[$this->ledger('electricity')->id, '750.00', '0.00'], [$this->ledger('suspense')->id, '0.00', '750.00']])
        ->and(linesOf($byType['SV']))->toBe([[$this->ledger('cash')->id, '1200.00', '0.00'], [$this->ledger('uniform_book_sale')->id, '0.00', '1200.00']]);

    foreach (Voucher::query()->get() as $v) {
        $dr = $v->lines()->sum('debit_amount');
        $cr = $v->lines()->sum('credit_amount');
        expect(bccomp((string) $dr, (string) $cr, 2))->toBe(0);
    }
});

it('refuses an unbalanced journal and a cash ledger on a journal', function () {
    Livewire::test(VoucherEntry::class)
        ->call('switchType', 'JV')
        ->set('lines.0.ledger_id', $this->ledger('electricity')->id)
        ->set('lines.0.amount', '100')
        ->set('lines.1.ledger_id', $this->ledger('suspense')->id)
        ->set('lines.1.amount', '90')
        ->call('save');

    expect(Voucher::query()->count())->toBe(0);

    expect(fn () => app(VoucherEntryService::class)->post([
        'type' => 'JV', 'date' => '2026-10-02',
        'lines' => [
            ['ledger_id' => $this->ledger('cash')->id, 'side' => 'Dr', 'amount' => '100'],
            ['ledger_id' => $this->ledger('suspense')->id, 'side' => 'Cr', 'amount' => '100'],
        ],
    ], $this->admin))->toThrow(DomainRefusal::class);
});

it('settles a vendor bill Agst Ref from a Payment, and opens a new bill from a Purchase', function () {
    $bill = aBill($this, '5000');

    Livewire::test(VoucherEntry::class)
        ->set('accountId', $this->ledger('bank')->id)
        ->set('lines.0.ledger_id', $this->sharma->id)
        ->assertSet('activeLine', 0)
        ->call('toggleBill', $bill->id)
        // Ticking the bill builds the amount up.
        ->assertSet('lines.0.amount', '5000.00')
        ->call('save')->assertHasNoErrors();

    expect($bill->fresh()->status)->toBe(OpenItem::SETTLED)
        ->and($this->vendors->remaining($bill->fresh()))->toBe('0.00')
        ->and($this->balances->balance($this->sharma->id))->toBe('0.00');

    // Purchase, the vendor on the credit side with its bill number: New Ref.
    Livewire::test(VoucherEntry::class)
        ->call('switchType', 'PU')
        ->set('lines.0.ledger_id', $this->ledger('stationery')->id)
        ->set('lines.0.amount', '2400')
        ->set('lines.1.ledger_id', $this->sharma->id)
        ->set('lines.1.billNo', 'SS/300')
        ->call('save')->assertHasNoErrors();

    $new = OpenItem::query()->where('reference', 'SS/300')->sole();
    expect($new->kind)->toBe(OpenItem::BILL)->and($new->amount)->toBe('2400.00')->and($new->status)->toBe(OpenItem::OPEN);
});

it('keeps a payment beyond the bills on account as an advance', function () {
    $bill = aBill($this, '1000');

    app(VoucherEntryService::class)->post([
        'type' => 'PV', 'date' => '2026-10-02',
        'lines' => [
            ['ledger_id' => $this->sharma->id, 'side' => 'Dr', 'amount' => '1500', 'refs' => [['kind' => 'agst', 'open_item_id' => $bill->id, 'amount' => '1000']]],
            ['ledger_id' => $this->ledger('bank')->id, 'side' => 'Cr', 'amount' => '1500'],
        ],
    ], $this->admin);

    $advance = OpenItem::query()->where('kind', OpenItem::ADVANCE)->sole();
    expect($advance->amount)->toBe('500.00')->and($bill->fresh()->status)->toBe(OpenItem::SETTLED);
});

it('refuses paying more against a bill than is pending', function () {
    $bill = aBill($this, '1000');

    expect(fn () => app(VoucherEntryService::class)->post([
        'type' => 'PV', 'date' => '2026-10-02',
        'lines' => [
            ['ledger_id' => $this->sharma->id, 'side' => 'Dr', 'amount' => '1500', 'refs' => [['kind' => 'agst', 'open_item_id' => $bill->id, 'amount' => '1500']]],
            ['ledger_id' => $this->ledger('bank')->id, 'side' => 'Cr', 'amount' => '1500'],
        ],
    ], $this->admin))->toThrow(DomainRefusal::class);

    expect(Voucher::query()->where('type', 'PV')->count())->toBe(0);
});

it('posts a Debit Note against a vendor bill and the bill’s pending falls (M10-70)', function () {
    $bill = aBill($this, '10000');

    Livewire::test(VoucherEntry::class)
        ->call('switchType', 'DN')
        ->assertSet('type', 'DN')
        ->set('lines.0.ledger_id', $this->sharma->id)
        ->call('toggleBill', $bill->id)
        ->set('lines.0.allocs.'.$bill->id, '2000')
        ->set('lines.0.amount', '2000')
        ->set('lines.1.ledger_id', $this->ledger('stationery')->id)
        ->call('save')->assertHasNoErrors();

    $dn = Voucher::query()->where('type', 'DN')->sole();
    expect($dn->number)->toBe('DN/2026-27/0001')
        ->and(linesOf($dn))->toBe([[$this->sharma->id, '2000.00', '0.00'], [$this->ledger('stationery')->id, '0.00', '2000.00']])
        ->and($this->vendors->remaining($bill->fresh()))->toBe('8000.00')
        ->and($this->balances->balance($this->sharma->id))->toBe('-8000.00');
});

it('posts a Credit Note that opens a bill for the extra the vendor charged', function () {
    $cn = app(VoucherEntryService::class)->post([
        'type' => 'CN', 'date' => '2026-10-02',
        'lines' => [
            ['ledger_id' => $this->ledger('stationery')->id, 'side' => 'Dr', 'amount' => '300'],
            ['ledger_id' => $this->sharma->id, 'side' => 'Cr', 'amount' => '300', 'refs' => [['kind' => 'new', 'reference' => 'SS/221-A', 'amount' => '300']]],
        ],
    ], $this->admin);

    expect($cn->number)->toBe('CN/2026-27/0001')
        ->and(OpenItem::query()->where('reference', 'SS/221-A')->value('amount'))->toBe('300.00');
});

it('alters a voucher: same number, the old one cancelled, the edit log holds both (M10-69)', function () {
    $component = Livewire::test(VoucherEntry::class)
        ->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('electricity')->id)
        ->set('lines.0.amount', '500')
        ->call('save')->assertHasNoErrors();

    $original = Voucher::query()->sole();

    Livewire::withQueryParams(['alter' => $original->id])
        ->test(VoucherEntry::class)
        ->assertSet('alterId', $original->id)
        ->assertSet('lines.0.amount', '500.00')
        ->set('lines.0.amount', '700')
        ->set('alterReason', 'Wrong amount typed')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('alterId', null);

    $all = Voucher::query()->where('number', $original->number)->orderBy('revision')->get();
    expect($all)->toHaveCount(3)
        ->and($all->pluck('revision')->all())->toBe([0, 1, 2])
        ->and($all[0]->status)->toBe(Voucher::CANCELLED)
        ->and($all[1]->reversal_of_id)->toBe($original->id)
        ->and($all[2]->status)->toBe(Voucher::POSTED)
        ->and($all[2]->altered_from_id)->toBe($original->id)
        ->and($all[2]->total_amount)->toBe('700.00');

    // No number was taken from the series: the next payment is 0002.
    expect(Voucher::query()->where('number', 'like', 'PV/2026-27/0002')->exists())->toBeFalse();

    expect($this->balances->balance($this->ledger('electricity')->id))->toBe('700.00')
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('-700.00');

    $log = VoucherEditLog::query()->sole();
    expect($log->number)->toBe($original->number)
        ->and($log->original_voucher_id)->toBe($original->id)
        ->and($log->voucher_id)->toBe($all[2]->id)
        ->and($log->user_id)->toBe($this->admin->id)
        ->and($log->reason)->toBe('Wrong amount typed')
        ->and($log->old_values['total'])->toBe('500.00')
        ->and($log->new_values['total'])->toBe('700.00')
        ->and($log->old_values['lines'][1]['ledger'])->toBe('Electricity');

    // The next fresh payment takes 0002.
    $component->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('water')->id)
        ->set('lines.0.amount', '50')
        ->call('save')->assertHasNoErrors();
    expect(Voucher::query()->latest('id')->value('number'))->toBe('PV/2026-27/0002');
});

it('alters a bill-wise payment: the bills are undone and settled again', function () {
    $bill = aBill($this, '5000');
    $service = app(VoucherEntryService::class);

    $pv = $service->post([
        'type' => 'PV', 'date' => '2026-10-02',
        'lines' => [
            ['ledger_id' => $this->sharma->id, 'side' => 'Dr', 'amount' => '5000', 'refs' => [['kind' => 'agst', 'open_item_id' => $bill->id, 'amount' => '5000']]],
            ['ledger_id' => $this->ledger('bank')->id, 'side' => 'Cr', 'amount' => '5000'],
        ],
    ], $this->admin);

    expect($bill->fresh()->status)->toBe(OpenItem::SETTLED);

    // The form opens with the bill ticked, and its pending counts this voucher back in.
    Livewire::withQueryParams(['alter' => $pv->id])->test(VoucherEntry::class)
        ->assertSet('lines.0.allocs', [$bill->id => '5000.00'])
        ->set('lines.0.allocs.'.$bill->id, '3000')
        ->set('lines.0.amount', '3000')
        ->call('save')->assertHasNoErrors();

    expect($this->vendors->remaining($bill->fresh()))->toBe('2000.00')
        ->and($bill->fresh()->status)->toBe(OpenItem::OPEN)
        ->and(OpenItem::query()->where('kind', OpenItem::ADVANCE)->where('status', OpenItem::OPEN)->count())->toBe(0);
});

it('refuses Alter in a locked month', function () {
    $pv = $this->posting->expense($this->ledger('electricity')->id, '400', $this->ledger('cash')->id, '2026-09-10');
    app(FinancialYearService::class)->lockMonth('2026-09-10');

    expect(fn () => app(VoucherEntryService::class)->alter($pv, [
        'date' => '2026-09-10',
        'lines' => [
            ['ledger_id' => $this->ledger('electricity')->id, 'side' => 'Dr', 'amount' => '450'],
            ['ledger_id' => $this->ledger('cash')->id, 'side' => 'Cr', 'amount' => '450'],
        ],
    ], $this->admin))->toThrow(DomainRefusal::class, 'locked');

    Livewire::withQueryParams(['alter' => $pv->id])->test(VoucherEntry::class)
        ->assertSee(__(':number cannot be altered here', ['number' => $pv->number]))
        ->assertSee('September 2026 is locked', false);

    expect($pv->fresh()->status)->toBe(Voucher::POSTED)
        ->and(VoucherEditLog::query()->count())->toBe(0);
});

it('refuses Alter of an entry Fees posted, and says where to go', function () {
    $fee = $this->posting->post([
        'type' => 'RV', 'voucher_date' => '2026-10-01', 'source_key' => 'fee_receipt:1:paid', 'source_type' => 'fee_receipt',
    ], [
        ['ledger' => 'cash', 'debit' => '2500'],
        ['ledger' => 'donation', 'credit' => '2500'],
    ]);

    expect(fn () => app(VoucherEntryService::class)->alter($fee, [
        'date' => '2026-10-01',
        'lines' => [
            ['ledger_id' => $this->ledger('cash')->id, 'side' => 'Dr', 'amount' => '2000'],
            ['ledger_id' => $this->ledger('donation')->id, 'side' => 'Cr', 'amount' => '2000'],
        ],
    ], $this->admin))->toThrow(DomainRefusal::class, 'came from Fees');

    Livewire::withQueryParams(['alter' => $fee->id])->test(VoucherEntry::class)
        ->assertSee('This entry came from Fees; cancel the receipt there.')
        ->assertSee(route('fees.collect'), false);

    expect($fee->fresh()->status)->toBe(Voucher::POSTED);
});

it('cancels with Alt+X: a reversal, and the bill is open again', function () {
    $bill = aBill($this, '1000');

    $component = Livewire::test(VoucherEntry::class)
        ->set('accountId', $this->ledger('bank')->id)
        ->set('lines.0.ledger_id', $this->sharma->id)
        ->call('toggleBill', $bill->id)
        ->call('save')->assertHasNoErrors();

    expect($bill->fresh()->status)->toBe(OpenItem::SETTLED);

    $component->call('askCancel')
        ->assertSet('cancelling', true)
        ->call('confirmCancel')
        ->assertHasErrors('cancelReason')
        ->set('cancelReason', 'Cheque bounced')
        ->call('confirmCancel')
        ->assertHasNoErrors()
        ->assertSet('cancelling', false);

    $pv = Voucher::query()->where('type', 'PV')->whereNull('reversal_of_id')->sole();
    expect($pv->status)->toBe(Voucher::CANCELLED)
        ->and($bill->fresh()->status)->toBe(OpenItem::OPEN)
        ->and($this->vendors->remaining($bill->fresh()))->toBe('1000.00');
});

it('duplicates the voucher just posted with Alt+2, without its bills', function () {
    Livewire::test(VoucherEntry::class)
        ->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('water')->id)
        ->set('lines.0.amount', '90')
        ->call('save')->assertHasNoErrors()
        ->call('duplicate')
        ->assertSet('lines.0.ledger_id', $this->ledger('water')->id)
        ->assertSet('lines.0.amount', '90.00')
        ->call('save')->assertHasNoErrors();

    expect(Voucher::query()->pluck('number')->sort()->values()->all())->toBe(['PV/2026-27/0001', 'PV/2026-27/0002']);
});

it('creates a ledger inline with Alt+C and puts it on the line', function () {
    $group = $this->chart->group('vendors');

    Livewire::test(VoucherEntry::class)
        ->call('startLedger', 0)
        ->assertSet('creatingLedger', true)
        ->set('newLedgerName', 'Gupta Traders')
        ->set('newLedgerGroup', $group->id)
        ->call('saveLedger')
        ->assertHasNoErrors()
        ->assertSet('creatingLedger', false)
        ->assertSet('lines.0.ledger_id', fn ($id) => $id !== null && $this->vendors->isVendor((int) $id));
});

it('keeps the screen and the journal types to those allowed', function () {
    $this->actingAs($this->userWithRole('auditor'))->get(route('accounts.voucher'))->assertForbidden();

    // A clerk has no accounts abilities (owner, 2026-10-14); a cashier holds entry only.
    $this->actingAs($this->userWithRole('clerk'))->get(route('accounts.voucher'))->assertForbidden();

    $clerk = $this->cashier();
    $this->actingAs($clerk)->get(route('accounts.voucher'))->assertOk();

    Livewire::actingAs($clerk)->test(VoucherEntry::class)
        ->call('switchType', 'JV')
        ->assertSet('type', 'PV');

    expect(fn () => app(VoucherEntryService::class)->post([
        'type' => 'JV', 'date' => '2026-10-02',
        'lines' => [
            ['ledger_id' => $this->ledger('electricity')->id, 'side' => 'Dr', 'amount' => '10'],
            ['ledger_id' => $this->ledger('suspense')->id, 'side' => 'Cr', 'amount' => '10'],
        ],
    ], $clerk))->toThrow(DomainRefusal::class);
});

it('renders the screen with the reference layout parts', function () {
    $this->get(route('accounts.voucher'))
        ->assertOk()
        ->assertSee('Voucher entry')
        ->assertSee('Pending bills')
        ->assertSee('Accounting entry (auto)')
        ->assertSee('Save &amp; print', false)
        ->assertSee('Post voucher');
});

// ------------------------------------------- the top-bar session (2026-12-06)

/** Picks a session in the top bar for the signed-in user; makes 2025-26 when it is not there. */
function voucherEntryPickSession(string $name): void
{
    $user = auth()->user();
    $session = AcademicSession::query()->where('name', $name)->first()
        ?? AcademicSession::create([
            'school_id' => $user->school_id, 'name' => $name,
            'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
        ]);

    $user->forceFill(['academic_session_id' => $session->id])->save();
    app(SchoolContext::class)->forget();
}

it('starts the date on today inside the session, and on its last day for an old session', function () {
    Livewire::test(VoucherEntry::class)->assertSet('date', '2026-10-02');

    voucherEntryPickSession('2025-26');

    Livewire::test(VoucherEntry::class)->assertSet('date', '2026-03-31');
});

it('refuses a voucher dated outside the top-bar session, on the date box, and writes nothing', function () {
    $screen = Livewire::test(VoucherEntry::class)
        ->set('date', '2026-03-15')
        ->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('electricity')->id)
        ->set('lines.0.amount', '500')
        ->call('save')
        ->assertHasErrors(['date']);

    expect($screen->errors()->first('date'))->toBe('This date is outside session 2026-27. Change the session in the top bar.')
        ->and(Voucher::query()->count())->toBe(0);
});

it('posts a voucher dated in an old session once that session is picked, and keeps the date after saving', function () {
    voucherEntryPickSession('2025-26');

    Livewire::test(VoucherEntry::class)
        ->set('date', '2026-03-15')
        ->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('electricity')->id)
        ->set('lines.0.amount', '500')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('date', '2026-03-15');

    expect(Voucher::query()->sole()->voucher_date->toDateString())->toBe('2026-03-15');
});

it('refuses to alter a voucher to a date outside the session', function () {
    Livewire::test(VoucherEntry::class)
        ->set('accountId', $this->ledger('cash')->id)
        ->set('lines.0.ledger_id', $this->ledger('electricity')->id)
        ->set('lines.0.amount', '500')
        ->call('save')->assertHasNoErrors();

    $original = Voucher::query()->sole();

    Livewire::withQueryParams(['alter' => $original->id])
        ->test(VoucherEntry::class)
        ->assertSet('alterId', $original->id)
        ->set('date', '2027-04-02')
        ->set('alterReason', 'Wrong date typed')
        ->call('save')
        ->assertHasErrors(['date'])
        ->assertSet('alterId', $original->id);

    expect(Voucher::query()->count())->toBe(1)
        ->and($original->fresh()->status)->toBe(Voucher::POSTED);
});

it('leaves vouchers the system posts itself unchecked: a fee-style receipt outside the session still posts', function () {
    // Fee receipts, payroll, late fees and transport all post through
    // PostingService; the session check lives only on the entry screens.
    $voucher = $this->posting->income($this->ledger('donation')->id, '1200', $this->ledger('cash')->id, '2026-03-20', 'Fee receipt');

    expect($voucher->voucher_date->toDateString())->toBe('2026-03-20')
        ->and(app(AccountsSessionWindow::class)->contains('2026-03-20'))->toBeFalse();
});
