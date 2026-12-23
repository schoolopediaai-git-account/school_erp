<?php

use App\Livewire\Dashboard;
use App\Services\Accounts\CompanySetupService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| The dashboard's Company filter (multi-company plan §6), on the web and in
| the app's home: one company the user may open, or all of theirs added up.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    app(RoleAbilities::class)->forget();

    $this->companyB = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);
    app(AccountsContext::class)->forget();

    // This month: 3,500 spent in the default company, 800 in company B.
    $this->posting->expense($this->ledger('electricity')->id, '3500', $this->ledger('cash')->id, '2026-10-01');
    $this->inCompany($this->companyB, fn () => $this->posting->expense($this->ledger('electricity')->id, '800', $this->ledger('cash')->id, '2026-10-01'));
    app(AccountsContext::class)->forget();
});

it('offers the companies and adds them up by default, one at a time when picked', function () {
    $all = Livewire::test(Dashboard::class);
    $all->assertSee('All companies')->assertSee('RBSE School');
    expect($all->html())->toContain('4,300');

    $b = Livewire::test(Dashboard::class)->set('company', (string) $this->companyB->id);
    expect($b->html())->toContain('800')->not->toContain('4,300')->not->toContain('3,500');

    // A company that is not theirs reads as all.
    Livewire::test(Dashboard::class)->set('company', '999999')->assertSet('company', '');
});

it('offers no filter while the user may open one company only', function () {
    $accountant = $this->userWithRole('accountant');
    app(CompanySetupService::class)->setUserCompanies($accountant, [$this->companyB->id]);
    app(AccountsContext::class)->forget();

    $page = Livewire::actingAs($accountant)->test(Dashboard::class);
    $page->assertDontSee('All companies');
    expect($page->html())->not->toContain('4,300')->not->toContain('3,500');
});

it('filters the app’s money block the same way, and lists the companies', function () {
    Sanctum::actingAs($this->admin, Abilities::for($this->admin));

    $all = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.money');
    expect($all['expense_month'])->toBe('4300.00')
        ->and($all['company'])->toBeNull()
        ->and(collect($all['companies'])->pluck('id')->all())->toBe([$this->company->id, $this->companyB->id]);

    app(AccountsContext::class)->forget();
    $b = $this->getJson('/api/v1/dashboard?company='.$this->companyB->id)->assertOk()->json('data.money');
    expect($b['expense_month'])->toBe('800.00')->and($b['company'])->toBe($this->companyB->id);

    app(AccountsContext::class)->forget();
    expect($this->getJson('/api/v1/dashboard?company=999999')->json('data.money.expense_month'))->toBe('4300.00');
});

it('sends an empty companies list while there is only one to open', function () {
    $accountant = $this->userWithRole('accountant');
    app(CompanySetupService::class)->setUserCompanies($accountant, [$this->companyB->id]);
    app(AccountsContext::class)->forget();
    Sanctum::actingAs($accountant, Abilities::for($accountant));

    $money = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.money');
    expect($money['companies'])->toBe([])->and($money['expense_month'])->toBe('800.00');
});
