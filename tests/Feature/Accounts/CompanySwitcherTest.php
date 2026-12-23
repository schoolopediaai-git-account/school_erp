<?php

use App\Livewire\Accounts\CompanySwitcher;
use App\Services\Accounts\CompanySetupService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| The company chip and picker on every Accounts page (multi-company plan
| §6), and the refusal for somebody who may open none of the companies.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    app(RoleAbilities::class)->forget();
});

it('shows no chip while the school keeps one set of books, and names the company on the Gateway', function () {
    $this->get(route('accounts.gateway'))
        ->assertOk()
        ->assertDontSee('Alt+F3 to change')
        ->assertSee('dusk="gateway-company"', false)
        ->assertSee('Test School');
});

it('shows the open company’s chip on every Accounts page once there are two', function () {
    $b = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RBSE']);
    app(AccountsContext::class)->forget();

    foreach (['accounts.gateway', 'accounts.daybook', 'accounts.ledgers'] as $route) {
        $this->get(route($route))->assertOk()->assertSee('Alt+F3 to change')->assertSee('dusk="company-chip"', false);
    }

    Livewire::test(CompanySwitcher::class)
        ->assertSee('Test School')
        ->call('show')
        ->assertSee('Open which company’s books?')
        ->assertSee('RBSE School')
        ->call('switchTo', $b->id)
        ->assertRedirect();

    expect((int) $this->admin->refresh()->account_company_id)->toBe($b->id);

    // The next Accounts page reads company B's books and says so.
    app(AccountsContext::class)->forget();
    $this->get(route('accounts.gateway'))->assertOk()->assertSee('RBSE School')->assertSee('RBSE');
});

it('lets a ticked accountant open only their companies', function () {
    $b = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RBSE']);
    $c = $this->makeCompany(['name' => 'Night School', 'short_name' => 'NS']);
    $accountant = $this->userWithRole('accountant');
    app(CompanySetupService::class)->setUserCompanies($accountant, [$b->id, $c->id]);
    app(AccountsContext::class)->forget();

    $this->actingAs($accountant);

    // The default company is not theirs: they land in the first one they have.
    $this->get(route('accounts.gateway'))->assertOk()->assertSee('RBSE School')->assertDontSee('No accounts company for you');

    Livewire::actingAs($accountant)->test(CompanySwitcher::class)
        ->call('show')
        ->assertSee('Night School')
        ->assertDontSee('Test School')
        ->call('switchTo', $this->company->id)
        ->assertNoRedirect()
        ->assertDispatched('toast');

    expect($accountant->refresh()->account_company_id)->toBeNull();
});

it('refuses Accounts to somebody given none of two companies: a panel on the page, 403 on a print', function () {
    $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RBSE']);
    $voucher = $this->posting->expense($this->ledger('water')->id, '500', $this->ledger('cash')->id, '2026-09-10');
    $accountant = $this->userWithRole('accountant');
    app(AccountsContext::class)->forget();

    $this->actingAs($accountant);

    $this->get(route('accounts.gateway'))
        ->assertOk()
        ->assertSee('No accounts company for you')
        ->assertDontSee('Cash-in-Hand')
        ->assertDontSee('Gateway of Accounts</h1>', false);

    app(AccountsContext::class)->forget();
    $this->get(route('accounts.voucher.print', $voucher))->assertForbidden();
});

it('still lets one company through for everybody while the school has only one', function () {
    $accountant = $this->userWithRole('accountant');
    $this->actingAs($accountant)->get(route('accounts.gateway'))->assertOk()->assertDontSee('No accounts company for you');
});
