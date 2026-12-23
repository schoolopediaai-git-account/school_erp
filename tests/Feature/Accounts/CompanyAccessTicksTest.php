<?php

use App\Livewire\Staff\LoginAccess;
use App\Models\Staff;
use App\Support\Access\RoleAbilities;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| "Accounts companies" ticks on a member of staff's Login access page
| (multi-company plan §5.6): admin and principal tick which companies'
| books a login may open; admin logins always see every company.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    app(RoleAbilities::class)->forget();

    $this->accountant = $this->userWithRole('accountant');
    $this->staff = Staff::factory()->create(['first_name' => 'Ravi', 'last_name' => 'Kumar', 'user_id' => $this->accountant->id]);
});

it('shows no ticks while the school has one company', function () {
    Livewire::test(LoginAccess::class, ['staff' => $this->staff])
        ->assertOk()
        ->assertDontSee('Accounts companies');
});

it('saves the ticked companies, and the accountant then opens only those', function () {
    $b = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);
    app(AccountsContext::class)->forget();

    Livewire::test(LoginAccess::class, ['staff' => $this->staff])
        ->assertSee('Accounts companies')
        ->assertSee('RBSE School')
        ->set('companyIds', [(string) $b->id])
        ->call('saveCompanies')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    expect(DB::table('account_company_user')->where('user_id', $this->accountant->id)->pluck('company_id')->all())->toBe([$b->id]);

    app(AccountsContext::class)->forget();
    expect(app(AccountsContext::class)->allowedCompanies($this->accountant->fresh())->pluck('id')->all())->toBe([$b->id]);

    // Untick everything: the rows go.
    Livewire::test(LoginAccess::class, ['staff' => $this->staff])
        ->assertSet('companyIds', [(string) $b->id])
        ->set('companyIds', [])
        ->call('saveCompanies');

    expect(DB::table('account_company_user')->where('user_id', $this->accountant->id)->count())->toBe(0);
});

it('says “All companies” for an admin login, read only', function () {
    $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);
    $admin = $this->userWithRole('admin');
    $staff = Staff::factory()->create(['first_name' => 'Asha', 'last_name' => 'Rao', 'user_id' => $admin->id]);

    Livewire::test(LoginAccess::class, ['staff' => $staff])
        ->assertSee('All companies. Admin and super admin always see the books of every company.')
        ->assertDontSee('Save companies');
});

it('keeps the ticks from whoever cannot set companies up', function () {
    $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);
    $clerk = $this->userWithRole('clerk');
    DB::table('user_abilities')->insert(['user_id' => $clerk->id, 'ability' => 'staff.logins', 'granted' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(RoleAbilities::class)->forget();

    $page = Livewire::actingAs($clerk)->test(LoginAccess::class, ['staff' => $this->staff]);
    $page->assertDontSee('Accounts companies');

    $page->set('companyIds', ['1'])->call('saveCompanies')->assertForbidden();
    expect(DB::table('account_company_user')->count())->toBe(0);
});
