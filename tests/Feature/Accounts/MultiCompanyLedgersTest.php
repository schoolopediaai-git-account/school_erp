<?php

use App\Livewire\Accounts\Ledgers;
use App\Models\Accounts\Ledger;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Ledgers screen with two companies: a ledger or group name only has to be
| unique inside its own company, and a group of another company can never be
| picked as the parent.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->other = $this->makeCompany(['name' => 'RBSE Wing', 'short_name' => 'RBSE']);
});

/** Open the screen the way the user would: with company B chosen. */
function mcLedgersOpenIn($user, $company)
{
    app(AccountsContext::class)->switchTo($user, $company->id);
    app(AccountsContext::class)->forget();

    return Livewire::test(Ledgers::class);
}

it('lets company B use a ledger name company A already has', function () {
    $groupB = $this->inCompany($this->other, fn () => $this->chart->group('running_expenses'));

    mcLedgersOpenIn($this->admin, $this->other)
        ->call('startAdding', $groupB->id)
        ->set('form.name', 'Generator diesel')
        ->call('save')
        ->assertHasNoErrors();

    // Company A makes the same name: still allowed, it is a different book.
    app(AccountsContext::class)->switchTo($this->admin, $this->company->id);
    app(AccountsContext::class)->forget();

    Livewire::test(Ledgers::class)
        ->call('startAdding', $this->chart->group('running_expenses')->id)
        ->set('form.name', 'Generator diesel')
        ->call('save')
        ->assertHasNoErrors();

    $companies = Ledger::query()->withoutGlobalScope('company') // scope-exempt: test counts both companies
        ->where('name', 'Generator diesel')->pluck('company_id')->sort()->values()->all();

    expect($companies)->toBe(collect([$this->company->id, $this->other->id])->sort()->values()->all());
});

it('still refuses a duplicate name inside the same company', function () {
    $groupB = $this->inCompany($this->other, fn () => $this->chart->group('running_expenses'));

    mcLedgersOpenIn($this->admin, $this->other)
        ->call('startAdding', $groupB->id)
        ->set('form.name', 'Electricity')
        ->call('save')
        ->assertHasErrors(['form.name' => 'unique']);
});

it('refuses a group of the other company as the ledger group', function () {
    $groupA = $this->chart->group('running_expenses');

    mcLedgersOpenIn($this->admin, $this->other)
        ->call('startAdding', null)
        ->set('form.account_group_id', (string) $groupA->id)
        ->set('form.name', 'Borrowed group')
        ->call('save')
        ->assertHasErrors(['form.account_group_id' => 'exists']);
});

it('lets company B add a group whose name company A already uses', function () {
    $parentA = $this->chart->group('running_expenses');
    $groupNameInA = 'Hostel expenses';

    Livewire::test(Ledgers::class)
        ->call('startAddingGroup', $parentA->id)
        ->set('groupForm.name', $groupNameInA)
        ->call('saveGroup')
        ->assertHasNoErrors();

    $parentB = $this->inCompany($this->other, fn () => $this->chart->group($parentA->system_key));

    mcLedgersOpenIn($this->admin, $this->other)
        ->call('startAddingGroup', $parentB->id)
        ->set('groupForm.name', $groupNameInA)
        ->call('saveGroup')
        ->assertHasNoErrors();
});
