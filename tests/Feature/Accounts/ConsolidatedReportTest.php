<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Consolidated;
use App\Models\AcademicSession;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\ConsolidatedReportService;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Consolidated reports (M10-101, multi-company plan §6 "Dono milakar"): the
| Balance Sheet, Income & Expenditure and Trial Balance of several companies,
| one column each and a Total; each column is that company's own report.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->companyB = $this->makeCompany(['name' => 'Second School', 'short_name' => 'SS']);
    $this->service = app(ConsolidatedReportService::class);

    // A: capital 50,000 in the bank, late fine 5,000 and stationery 1,200 in cash.
    // B: capital 20,000, late fine 7,000, stationery 300, and electricity 800 (A has none).
    $this->inCompany($this->company, function () {
        $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-04-01', 'narration' => 'Capital'], [
            ['ledger' => 'bank', 'debit' => '50000'], ['ledger' => 'capital_fund', 'credit' => '50000'],
        ]);
        $this->posting->income($this->ledger('late_fine')->id, '5000', $this->ledger('cash')->id, '2026-09-10', 'Late fines');
        $this->posting->expense($this->ledger('stationery')->id, '1200', $this->ledger('cash')->id, '2026-09-12', 'Registers');
    });
    $this->inCompany($this->companyB, function () {
        $this->posting->post(['type' => 'JV', 'voucher_date' => '2026-04-01', 'narration' => 'Capital'], [
            ['ledger' => 'bank', 'debit' => '20000'], ['ledger' => 'capital_fund', 'credit' => '20000'],
        ]);
        $this->posting->income($this->ledger('late_fine')->id, '7000', $this->ledger('cash')->id, '2026-09-10', 'Late fines');
        $this->posting->expense($this->ledger('stationery')->id, '300', $this->ledger('cash')->id, '2026-09-12', 'Registers');
        $this->posting->expense($this->ledger('electricity')->id, '800', $this->ledger('cash')->id, '2026-09-15', 'Power');
    });

    $this->ids = [$this->company->id, $this->companyB->id];

    /** The table row whose first cell is $name. */
    $this->rowOf = fn (array $table, string $name) => collect($table['rows'])->first(fn ($r) => $r['cells'][0] === $name);
});

it('lays two companies side by side with a total, each column its own report', function () {
    $d = $this->service->report('income', $this->ids, '2026-04-01', '2026-10-02');
    $t = $this->service->table($d);

    $own = fn ($company) => $this->inCompany($company, fn () => app(AccountReportService::class)->tally()->incomeExpenditure('2026-04-01', '2026-10-02'));

    expect(array_column($t['columns'], 'label'))->toBe(['Particulars', 'Test School', 'SS', 'Total'])
        ->and(($this->rowOf)($t, 'Total income')['cells'])->toBe(['Total income', '5000.00', '7000.00', '12000.00'])
        ->and(($this->rowOf)($t, 'Total expenditure')['cells'])->toBe(['Total expenditure', '1200.00', '1100.00', '2300.00'])
        ->and(collect($t['rows'])->last()['cells'])->toBe(['Surplus (deficit shows with a minus)', $own($this->company)['surplus'], $own($this->companyB)['surplus'], '9700.00']);

    // The same ledger in both companies is one row, though its ids differ.
    $fine = $this->inCompany($this->company, fn () => $this->ledger('late_fine')->name);
    $fineRows = collect($t['rows'])->filter(fn ($r) => $r['cells'][0] === $fine);
    expect($fineRows)->toHaveCount(1)->and($fineRows->first()['cells'])->toBe([$fine, '5000.00', '7000.00', '12000.00']);

    // A ledger only B has still shows, with nothing for A.
    $power = $this->inCompany($this->companyB, fn () => $this->ledger('electricity')->name);
    expect(($this->rowOf)($t, $power)['cells'])->toBe([$power, '0.00', '800.00', '800.00']);
});

it('balances the consolidated Balance Sheet and Trial Balance', function () {
    $bs = $this->service->table($this->service->report('balance', $this->ids, '2026-04-01', '2026-10-02'));
    $tb = $this->service->table($this->service->report('trial', $this->ids, '2026-04-01', '2026-10-02'));

    expect(($this->rowOf)($bs, 'Total assets')['cells'])->toBe(['Total assets', '53800.00', '25900.00', '79700.00'])
        ->and(($this->rowOf)($bs, 'Total liabilities')['cells'])->toBe(['Total liabilities', '53800.00', '25900.00', '79700.00'])
        ->and(collect($bs['summary'])->firstWhere('label', 'Check')['text'])->toBe('Both sides agree')
        // No difference line when every company agrees.
        ->and(($this->rowOf)($bs, 'Difference (assets less liabilities)'))->toBeNull()
        ->and(count($tb['columns']))->toBe(7)
        ->and(collect($tb['rows'])->last()['cells'])->toBe(['Grand total', '55000.00', '55000.00', '27000.00', '27000.00', '82000.00', '82000.00'])
        ->and(collect($tb['summary'])->firstWhere('label', 'Check')['text'])->toBe('Debit equals credit');
});

it('reads one company alone the same as its own report', function () {
    $t = $this->service->table($this->service->report('income', [$this->companyB->id], '2026-04-01', '2026-10-02'));
    $own = $this->inCompany($this->companyB, fn () => app(AccountReportService::class)->tally()->incomeExpenditure('2026-04-01', '2026-10-02'));

    expect(collect($t['rows'])->last()['cells'])->toBe(['Surplus (deficit shows with a minus)', $own['surplus'], $own['surplus']]);
});

it('refuses a company the user may not open, none, and a stranger', function () {
    $accountant = $this->userWithRole('accountant');
    $accountant->accountCompanies()->sync([$this->company->id]);
    app(AccountsContext::class)->forget();

    expect(fn () => $this->service->report('balance', $this->ids, '2026-04-01', '2026-10-02', $accountant))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->report('balance', [], '2026-04-01', '2026-10-02'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->report('balance', [999999], '2026-04-01', '2026-10-02'))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->report('cash', $this->ids, '2026-04-01', '2026-10-02'))->toThrow(DomainRefusal::class)
        ->and(array_keys($this->service->companyOptions($accountant)))->toBe([$this->company->id]);
});

it('shows the screen with every company ticked, and switches reports', function () {
    Livewire::test(Consolidated::class)
        ->assertOk()
        ->assertSet('companies', array_map('strval', $this->ids))
        ->assertSee('Consolidated Balance Sheet')
        ->assertSee('79,700.00')
        ->call('show', 'trial')
        ->assertSee('Grand total')
        ->call('show', 'income')
        ->assertSee('9,700.00')
        ->set('companies', [(string) $this->company->id])
        ->assertSee('3,800.00')
        ->set('companies', [])
        ->assertSee('Pick at least one company.');
});

it('ticks only the companies an accountant may open', function () {
    $accountant = $this->userWithRole('accountant');
    $accountant->accountCompanies()->sync([$this->companyB->id]);
    app(AccountsContext::class)->forget();

    Livewire::actingAs($accountant)->withQueryParams(['companies' => $this->ids])->test(Consolidated::class)
        ->assertSet('companies', [(string) $this->companyB->id])
        ->assertSee('Second School')
        ->assertDontSee('53,800.00');
});

it('refuses the screen and the files without accounts.reports', function () {
    $this->actingAs($this->userWithRole('clerk'));

    $this->get(route('accounts.consolidated'))->assertForbidden();
    $this->get(route('accounts.consolidated.export', ['format' => 'pdf', 'report' => 'balance', 'from' => '2026-04-01', 'to' => '2026-10-02', 'companies' => $this->ids]))->assertForbidden();
});

it('downloads Excel and PDF of the same table', function () {
    $q = ['report' => 'trial', 'from' => '2026-04-01', 'to' => '2026-10-02', 'companies' => $this->ids];

    $this->get(route('accounts.consolidated', $q))->assertOk()->assertSee('Consolidated Trial Balance');

    $xlsx = $this->get(route('accounts.consolidated.export', ['format' => 'xlsx'] + $q));
    $xlsx->assertOk();
    expect($xlsx->headers->get('content-disposition'))->toContain('consolidated-trial-balance-as-of-2026-10-02.xlsx');

    $pdf = $this->get(route('accounts.consolidated.export', ['format' => 'pdf', 'detailed' => 1, 'pdf' => 1] + $q));
    $pdf->assertOk();
    expect($pdf->headers->get('content-type'))->toContain('pdf');

    // A company the user may not open is a validation error, not a file.
    $accountant = $this->userWithRole('accountant');
    $accountant->accountCompanies()->sync([$this->company->id]);
    app(AccountsContext::class)->forget();
    $this->actingAs($accountant)->get(route('accounts.consolidated.export', ['format' => 'xlsx'] + $q))->assertSessionHasErrors('companies');
});

it('opens on the session in the top bar and its quick picks read that session', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    Livewire::test(Consolidated::class)
        ->assertSet('from', '2026-04-01')->assertSet('to', '2026-10-02')
        ->call('quick', 'previous-session')->assertSet('from', '2025-04-01')->assertSet('to', '2026-03-31')
        ->assertSee('This session')->assertSee('Previous session');

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(Consolidated::class)
        ->assertSet('from', '2025-04-01')->assertSet('to', '2026-03-31')
        ->call('quick', 'month')->assertSet('from', '2026-03-01')->assertSet('to', '2026-03-31')
        ->call('quick', 'session')->assertSet('from', '2025-04-01')->assertSet('to', '2026-03-31')
        ->set('from', '2022-04-01')->assertSet('from', '2022-04-01');
});
