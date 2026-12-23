<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\VoucherEntry;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherEditLog;
use App\Models\Accounts\VoucherLine;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\RteReceiptQuery;
use App\Services\Accounts\VoucherEntryService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Money from the government for RTE (RTE claims plan §1-2): a Receipt line on
| RTE fee income says which session's claim it pays, a cancel takes it off
| that session, and RteReceiptQuery - the fee side's one door into the books -
| counts only posted, non-reversal Receipts on that ledger.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->current = AcademicSession::query()->where('name', '2026-27')->value('id');
    $this->previous = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ])->id;

    $this->rte = $this->ledger('rte_fee_income')->id;
    $this->bank = $this->ledger('bank')->id;
    $this->query = app(RteReceiptQuery::class);
});

/** A posted Receipt: Bank Dr, one RTE fee income Cr line per [amount, session]. */
function rteReceipt(object $t, array $parts, string $date = '2026-09-15', ?string $narration = 'RTE reimbursement'): Voucher
{
    $total = array_reduce($parts, fn ($s, $p) => bcadd($s, $p[0], 2), '0.00');
    $lines = [['ledger_id' => $t->bank, 'debit' => $total]];
    foreach ($parts as [$amount, $session]) {
        $lines[] = ['ledger_id' => $t->rte, 'credit' => $amount, 'academic_session_id' => $session];
    }

    return app(PostingService::class)->post(['type' => Voucher::RECEIPT, 'voucher_date' => $date, 'narration' => $narration], $lines);
}

it('stores the session on the line and copies it onto the reversal', function () {
    $v = rteReceipt($this, [['30000', $this->previous], ['12000', $this->current]]);

    expect($v->lines->pluck('academic_session_id')->all())->toBe([null, $this->previous, $this->current]);

    $reversal = $this->posting->cancel($v, 'Wrong bank');

    $lines = VoucherLine::query()->where('voucher_id', $reversal->id)->orderBy('sort_order')->get();
    expect($lines->pluck('academic_session_id')->all())->toBe([null, $this->previous, $this->current])
        ->and((string) $lines[1]->debit_amount)->toBe('30000.00');
});

it('sums the counted receipts by session, and leaves out cancelled ones and journals', function () {
    // One bank credit for two sessions, split in two lines.
    $split = rteReceipt($this, [['30000', $this->previous], ['12000.50', $this->current]], '2026-09-15');
    // Another for this session, later.
    $later = rteReceipt($this, [['8000', $this->current]], '2026-09-28', null);
    // Cancelled: does not count.
    $this->posting->cancel(rteReceipt($this, [['99999', $this->current]], '2026-09-20'), 'Entered twice');
    // A Journal on the ledger does not count, session or not.
    $this->posting->post(['type' => Voucher::JOURNAL, 'voucher_date' => '2026-09-10'], [
        ['ledger' => 'rte_receivable', 'debit' => '5000'],
        ['ledger_id' => $this->rte, 'credit' => '5000', 'academic_session_id' => $this->current],
    ]);
    // An old receipt with no session: unlinked.
    $old = $this->posting->income($this->rte, '1500', $this->bank, '2026-08-01', 'Old RTE receipt');

    expect($this->query->receivedBySession())->toBe([
        $this->current => '20000.50',
        $this->previous => '30000.00',
    ])->and($this->query->unlinkedTotal())->toBe('1500.00');

    expect($this->query->receipts($this->current))->toBe([
        ['voucher_id' => $later->id, 'number' => $later->number, 'date' => '2026-09-28', 'amount' => '8000.00', 'narration' => null],
        ['voucher_id' => $split->id, 'number' => $split->number, 'date' => '2026-09-15', 'amount' => '12000.50', 'narration' => 'RTE reimbursement'],
    ])->and($this->query->receipts($this->previous))->toBe([
        ['voucher_id' => $split->id, 'number' => $split->number, 'date' => '2026-09-15', 'amount' => '30000.00', 'narration' => 'RTE reimbursement'],
    ])->and($this->query->receipts(null))->toBe([
        ['voucher_id' => $old->id, 'number' => $old->number, 'date' => '2026-08-01', 'amount' => '1500.00', 'narration' => 'Old RTE receipt'],
    ]);
});

it('returns nothing when no RTE money has come', function () {
    $this->posting->income($this->ledger('donation')->id, '500', $this->bank, '2026-09-01');

    expect($this->query->receivedBySession())->toBe([])
        ->and($this->query->unlinkedTotal())->toBe('0.00')
        ->and($this->query->receipts(null))->toBe([])
        ->and($this->query->receipts($this->current))->toBe([]);
});

it('requires the session on an RTE fee income line of a Receipt, and only there', function () {
    $screen = Livewire::test(VoucherEntry::class)
        ->call('switchType', 'RV')
        ->set('accountId', $this->bank)
        ->set('lines.0.ledger_id', $this->rte)
        ->set('lines.0.amount', '25000')
        ->assertSee('RTE claim for session')
        ->call('save')
        ->assertHasErrors(['lines.0.academic_session_id']);

    expect(Voucher::query()->count())->toBe(0);

    // Options: the school's sessions, newest first.
    $screen->assertViewHas('sessionOptions', [$this->current => '2026-27', $this->previous => '2025-26'])
        ->set('lines.0.academic_session_id', (string) $this->previous)
        ->assertSet('lines.0.academic_session_id', $this->previous)
        ->call('save')
        ->assertHasNoErrors();

    expect(VoucherLine::query()->where('ledger_id', $this->rte)->value('academic_session_id'))->toBe($this->previous);

    // Another ledger: no field, nothing required, nothing stored.
    Livewire::test(VoucherEntry::class)
        ->call('switchType', 'RV')
        ->set('accountId', $this->bank)
        ->set('lines.0.ledger_id', $this->ledger('donation')->id)
        ->assertDontSee('RTE claim for session')
        ->set('lines.0.amount', '700')
        ->call('save')
        ->assertHasNoErrors();

    expect(VoucherLine::query()->where('ledger_id', $this->ledger('donation')->id)->value('academic_session_id'))->toBeNull();
});

it('drops the session when the line moves to another ledger', function () {
    Livewire::test(VoucherEntry::class)
        ->call('switchType', 'RV')
        ->set('accountId', $this->bank)
        ->set('lines.0.ledger_id', $this->rte)
        ->set('lines.0.academic_session_id', $this->current)
        ->set('lines.0.ledger_id', $this->ledger('donation')->id)
        ->assertSet('lines.0.academic_session_id', null);
});

it('takes one line per session in Dr/Cr lines mode', function () {
    Livewire::test(VoucherEntry::class)
        ->call('switchType', 'RV')
        ->call('toggleSingle')
        ->assertSet('single', false)
        ->set('lines.0.side', 'Dr')
        ->set('lines.0.ledger_id', $this->bank)
        ->set('lines.0.amount', '50000')
        ->set('lines.1.ledger_id', $this->rte)
        ->set('lines.1.amount', '35000')
        ->set('lines.1.academic_session_id', $this->previous)
        ->assertSet('lines.2.side', 'Cr')
        ->set('lines.2.ledger_id', $this->rte)
        ->call('save')
        ->assertHasErrors(['lines.2.academic_session_id'])
        ->set('lines.2.academic_session_id', $this->current)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->query->receivedBySession())->toBe([
        $this->current => '15000.00',
        $this->previous => '35000.00',
    ]);
});

it('refuses a session of another school or one that does not exist', function () {
    expect(fn () => app(VoucherEntryService::class)->post([
        'type' => 'RV', 'date' => '2026-09-15',
        'lines' => [
            ['ledger_id' => $this->bank, 'side' => 'Dr', 'amount' => '100'],
            ['ledger_id' => $this->rte, 'side' => 'Cr', 'amount' => '100', 'academic_session_id' => 999999],
        ],
    ], $this->admin))->toThrow(DomainRefusal::class, 'Choose a session from the list.');
});

it('loads the saved session on Alter and lets it change', function () {
    $v = rteReceipt($this, [['18000', $this->previous]]);
    // Hand-made, as Voucher entry makes them.
    expect($v->source_type)->toBeNull();

    Livewire::withQueryParams(['alter' => $v->id])->test(VoucherEntry::class)
        ->assertSet('single', true)
        ->assertSet('lines.0.ledger_id', $this->rte)
        ->assertSet('lines.0.academic_session_id', $this->previous)
        ->set('lines.0.academic_session_id', $this->current)
        ->call('save')
        ->assertHasNoErrors();

    expect($v->fresh()->status)->toBe(Voucher::CANCELLED)
        ->and($this->query->receivedBySession())->toBe([$this->current => '18000.00']);

    // The edit log shows the session moving, not two identical sides.
    $log = VoucherEditLog::query()->latest('id')->firstOrFail();
    $session = fn (array $values) => collect($values['lines'])->pluck('session')->filter()->values()->all();
    expect($session($log->old_values))->toBe([AcademicSession::find($this->previous)->name])
        ->and($session($log->new_values))->toBe([AcademicSession::find($this->current)->name]);
});

it('opens an old RTE receipt without a session in Alter and asks for one on save', function () {
    $old = $this->posting->income($this->rte, '9000', $this->bank, '2026-08-01', 'RTE 2025-26');

    $screen = Livewire::withQueryParams(['alter' => $old->id])->test(VoucherEntry::class)
        ->assertSet('lines.0.ledger_id', $this->rte)
        ->assertSet('lines.0.academic_session_id', null)
        ->assertSee('RTE claim for session')
        ->call('save')
        ->assertHasErrors(['lines.0.academic_session_id']);

    expect($old->fresh()->status)->toBe(Voucher::POSTED);

    $screen->set('lines.0.academic_session_id', $this->previous)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->query->unlinkedTotal())->toBe('0.00')
        ->and($this->query->receivedBySession())->toBe([$this->previous => '9000.00']);
});

it('keeps the lines and their session when switching between single entry and Dr/Cr lines', function () {
    Livewire::test(VoucherEntry::class)
        ->call('switchType', 'RV')
        ->set('accountId', $this->bank)
        ->set('lines.0.ledger_id', $this->rte)
        ->set('lines.0.amount', '4000')
        ->set('lines.0.academic_session_id', $this->current)
        ->call('toggleSingle')
        ->assertSet('single', false)
        ->assertSet('lines.0.ledger_id', $this->bank)
        ->assertSet('lines.0.side', 'Dr')
        ->assertSet('lines.0.amount', '4000.00')
        ->assertSet('lines.1.ledger_id', $this->rte)
        ->assertSet('lines.1.academic_session_id', $this->current)
        ->call('toggleSingle')
        ->assertSet('single', true)
        ->assertSet('accountId', $this->bank)
        ->assertSet('lines.0.ledger_id', $this->rte)
        ->assertSet('lines.0.academic_session_id', $this->current)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->query->receivedBySession())->toBe([$this->current => '4000.00']);
});
