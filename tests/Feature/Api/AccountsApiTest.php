<?php

use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\School;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\VendorService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use Illuminate\Support\Carbon;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SetsUpAccounts;

/*
| /api/v1/accounts (M10-08): read only, each route behind the ability the
| matching screen carries, every figure the screens' own service's.
|
| Friday 2 October 2026.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->cash = $this->ledger('cash')->id;
    $this->bank = $this->ledger('bank')->id;

    // September: a donation in, the electricity bill out; one in October.
    $this->posting->income($this->ledger('donation')->id, '50000', $this->bank, '2026-09-05', 'Alumni donation');
    $this->bill = $this->posting->expense($this->ledger('electricity')->id, '8400', $this->bank, '2026-09-10', 'September bill');
    $this->posting->income($this->ledger('form_sale')->id, '1500', $this->cash, '2026-10-01', 'Admission forms');
    $this->posting->expense($this->ledger('water')->id, '700', $this->cash, '2026-10-02', 'Water tanker');
    $this->posting->expense($this->ledger('repairs')->id, '15000', $this->cash, '2026-10-02', 'Roof', ['status' => Voucher::PENDING]);

    $this->vendors = app(VendorService::class);
    $this->sharma = $this->vendors->createVendor(['name' => 'Sharma Stationers', 'phone' => '9876543210', 'gstin' => '08abcde1234f1z5']);
    $this->vendors->recordBill($this->sharma->id, [
        'bill_no' => 'SS/221', 'bill_date' => '2026-02-15',
        'lines' => [['ledger_id' => $this->ledger('stationery')->id, 'amount' => '40000']],
    ]);

    $this->token = fn (array $abilities) => Sanctum::actingAs($this->userWithRole('accountant'), $abilities);
});

// ---------------------------------------------------------------- summary

it('gives the money, the month, pending approvals and what vendors are owed', function () {
    ($this->token)(['accounts.view']);

    $this->getJson('/api/v1/accounts/summary')
        ->assertOk()
        ->assertJsonPath('data.as_of', '2026-10-02')
        // 1,500 in, 700 out; the pending 15,000 is not counted.
        ->assertJsonPath('data.money.cash', '800.00')
        ->assertJsonPath('data.money.bank', '41600.00')
        ->assertJsonPath('data.this_month.income', '1500.00')
        ->assertJsonPath('data.this_month.expense', '700.00')
        ->assertJsonPath('data.this_month.surplus', '800.00')
        ->assertJsonPath('data.pending_approvals', 1)
        ->assertJsonPath('data.vendors.payable', '40000.00')
        ->assertJsonPath('data.vendors.owed_to', 1)
        ->assertJsonStructure(['data' => ['money' => ['ledgers' => [['id', 'name', 'kind', 'balance', 'side']]], 'this_month' => ['label']]]);
});

it('refuses each route without its own ability, naming it', function () {
    ($this->token)(['accounts.reports', 'accounts.vendors']);

    foreach (['/api/v1/accounts/summary', '/api/v1/accounts/vouchers', "/api/v1/accounts/vouchers/{$this->bill->id}"] as $url) {
        $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'missing_ability');
    }

    ($this->token)(['accounts.view']);
    $this->getJson('/api/v1/accounts/reports/trial-balance')->assertForbidden()
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'accounts.reports'));
    $this->getJson('/api/v1/accounts/vendors')->assertForbidden()
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'accounts.vendors'));
});

it('turns down a request with no token', function () {
    auth()->logout();

    $this->getJson('/api/v1/accounts/summary')->assertUnauthorized();
});

it('closes accounts when the licence switches the fees module off', function () {
    ($this->token)(['accounts.view']);
    $this->getJson('/api/v1/accounts/summary')->assertOk();

    License::fake(new LicenseState(reason: null, modules: array_values(array_diff(LicenseModules::CODES, ['fees']))));
    app(RoleAbilities::class)->forget();

    $this->getJson('/api/v1/accounts/summary')->assertForbidden()->assertJsonPath('code', 'missing_ability');
});

// ---------------------------------------------------------------- vouchers

it('pages the day book with its filters', function () {
    ($this->token)(['accounts.view']);

    // No dates: today, as on the screen.
    $this->getJson('/api/v1/accounts/vouchers')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonStructure(['data' => [['id', 'number', 'type', 'type_label', 'date', 'status', 'amount', 'party', 'created_by']], 'links', 'meta']);

    $this->getJson('/api/v1/accounts/vouchers?from=2026-09-01&to=2026-10-02&type=PV&status=posted')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.type', 'PV')
        ->assertJsonPath('data.1.amount', '8400.00');

    $this->getJson('/api/v1/accounts/vouchers?from=2026-01-01&to=2026-10-02&per_page=2')
        ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 6);

    $this->getJson('/api/v1/accounts/vouchers?per_page=5000')->assertOk()->assertJsonPath('meta.per_page', 100);

    $this->getJson('/api/v1/accounts/vouchers?from=02/10/2026&type=XX')
        ->assertStatus(422)
        ->assertJson(['code' => 'validation_failed'])
        ->assertJsonStructure(['errors' => ['from', 'type']]);
});

it('reads one voucher with its lines, and a cancelled one with its reversal', function () {
    ($this->token)(['accounts.view']);

    $this->getJson("/api/v1/accounts/vouchers/{$this->bill->id}")
        ->assertOk()
        ->assertJsonPath('data.number', $this->bill->number)
        ->assertJsonPath('data.lines.0.ledger.name', 'Electricity')
        ->assertJsonPath('data.lines.0.debit', '8400.00')
        ->assertJsonPath('data.lines.1.credit', '8400.00')
        ->assertJsonPath('data.cancelled', null);

    $reversal = $this->posting->cancel($this->bill, 'Entered twice');

    $this->getJson("/api/v1/accounts/vouchers/{$this->bill->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancelled.reason', 'Entered twice')
        ->assertJsonPath('data.reversed_by.number', $reversal->number);

    $this->getJson('/api/v1/accounts/vouchers/999999')->assertNotFound()->assertJsonPath('code', 'not_found');
});

// ---------------------------------------------------------------- reports

it('gives every report in the table shape the screen draws', function () {
    ($this->token)(['accounts.reports']);

    foreach (['income-expenditure', 'receipts-payments', 'trial-balance', 'balance-sheet', 'cash-book', 'bank-book', 'month-wise', 'expense-by-category'] as $report) {
        $this->getJson("/api/v1/accounts/reports/{$report}?from=2026-04-01&to=2026-10-02")
            ->assertOk()
            ->assertJsonPath('data.report', $report)
            ->assertJsonStructure(['data' => ['title', 'period', 'summary', 'columns' => [['label', 'align', 'money']], 'rows' => [['kind', 'cells']]]]);
    }

    // The same figures the screen shows, from the same method.
    $service = app(AccountReportService::class);
    $expected = $service->table($service->report('trial', '2026-04-01', '2026-10-02'));
    $this->getJson('/api/v1/accounts/reports/trial-balance?from=2026-04-01&to=2026-10-02')
        ->assertJsonPath('data.rows', $expected['rows'])
        ->assertJsonPath('data.summary', $expected['summary']);

    // A ledger statement needs its ledger; the refusal is the screen's sentence.
    $this->getJson('/api/v1/accounts/reports/ledger-statement')
        ->assertStatus(422)->assertJsonPath('code', 'domain_refusal')->assertJsonPath('message', 'Pick a ledger.');
    $this->getJson("/api/v1/accounts/reports/ledger-statement?ledger={$this->bank}&from=2026-04-01&to=2026-10-02")
        ->assertOk()->assertJsonPath('meta.total', 2);

    $this->getJson('/api/v1/accounts/reports/profit-and-loss')->assertNotFound();
    $this->getJson('/api/v1/accounts/reports/trial-balance?from=2026-10-05&to=2026-10-01')
        ->assertStatus(422)->assertJsonPath('code', 'domain_refusal');
});

it('pages a book between its opening and its closing', function () {
    ($this->token)(['accounts.reports']);

    $response = $this->getJson("/api/v1/accounts/reports/bank-book?ledger={$this->bank}&from=2026-04-01&to=2026-10-02&per_page=1&page=2")
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.last_page', 2);

    $rows = $response->json('data.rows');
    expect($rows)->toHaveCount(4)
        ->and($rows[0]['kind'])->toBe('note')
        ->and($rows[1]['cells'][1])->toBe($this->bill->number)
        ->and($rows[3]['kind'])->toBe('total');
});

// ---------------------------------------------------------------- vendors

it('lists vendors with what is owed and the oldest bill’s age', function () {
    ($this->token)(['accounts.vendors']);
    $this->vendors->createVendor(['name' => 'Anand Traders']);

    $this->getJson('/api/v1/accounts/vendors')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'Anand Traders')
        ->assertJsonPath('data.0.oldest_bill', null)
        ->assertJsonPath('data.1.outstanding.bills', '40000.00')
        ->assertJsonPath('data.1.outstanding.net', '40000.00')
        ->assertJsonPath('data.1.oldest_bill.date', '2026-02-15')
        ->assertJsonPath('data.1.oldest_bill.age_days', 229)
        ->assertJsonPath('data.1.gstin', '08ABCDE1234F1Z5')
        ->assertJsonStructure(['links', 'meta']);

    $this->getJson('/api/v1/accounts/vendors?q=sharma')->assertOk()->assertJsonCount(1, 'data');
});

// ---------------------------------------------------------------- scoping

it('shows one school none of another school’s books', function () {
    ($this->token)(['accounts.view', 'accounts.vendors']);

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    (fn () => $this->school = $other)->call(app(SchoolContext::class));

    $this->getJson("/api/v1/accounts/vouchers/{$this->bill->id}")->assertNotFound();
    $this->getJson('/api/v1/accounts/vouchers?from=2026-01-01&to=2026-10-02')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/accounts/vendors')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/accounts/summary')->assertOk()
        ->assertJsonPath('data.pending_approvals', 0)
        ->assertJsonPath('data.vendors.payable', '0.00');
});

// ---------------------------------------------------------- the session

it('opens the reports, the day book and the summary on the user’s session', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    // The current session: from its first day to today.
    ($this->token)(['accounts.view', 'accounts.reports']);
    $this->getJson('/api/v1/accounts/reports/trial-balance')
        ->assertOk()->assertJsonPath('data.from', '2026-04-01')->assertJsonPath('data.to', '2026-10-02');

    // An old session picked: all of it; the day book and the summary on its last day.
    $user = $this->userWithRole('accountant');
    $user->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();
    Sanctum::actingAs($user, ['accounts.view', 'accounts.reports']);

    $this->getJson('/api/v1/accounts/reports/trial-balance')
        ->assertOk()->assertJsonPath('data.from', '2025-04-01')->assertJsonPath('data.to', '2026-03-31');
    $this->getJson('/api/v1/accounts/summary')->assertOk()->assertJsonPath('data.as_of', '2026-03-31');

    // Any dates may still be asked for.
    $this->getJson('/api/v1/accounts/reports/trial-balance?from=2026-09-01&to=2026-09-30')
        ->assertOk()->assertJsonPath('data.from', '2026-09-01');
    $this->getJson('/api/v1/accounts/vouchers?from=2026-09-01&to=2026-09-30')
        ->assertOk()->assertJsonFragment(['number' => $this->bill->number]);
});
