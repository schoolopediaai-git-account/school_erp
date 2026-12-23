<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Donations;
use App\Models\Accounts\Donation;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\DonationService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Donations and the 80G receipt (M10-27).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->donations = app(DonationService::class);
});

function m10Donation(array $over = []): Donation
{
    return app(DonationService::class)->record(array_merge([
        'date' => '2026-10-01', 'donor_name' => 'R. K. Gupta', 'amount' => '25000',
        'ledger_id' => app(ChartOfAccountsService::class)->ledgerId('donation'), 'through_id' => app(ChartOfAccountsService::class)->ledgerId('bank'),
    ], $over), auth()->user());
}

it('posts a receipt voucher to the donation ledger and numbers the receipt per year', function () {
    $a = m10Donation();
    $b = m10Donation(['ledger_id' => $this->ledger('building_fund')->id, 'purpose' => 'New lab']);

    expect($a->receipt_no)->toBe('DON/2026-27/0001')
        ->and($b->receipt_no)->toBe('DON/2026-27/0002')
        ->and($a->voucher->type)->toBe('RV')
        ->and($this->balances->balance($this->ledger('donation')->id))->toBe('-25000.00')
        ->and($this->balances->balance($this->ledger('building_fund')->id))->toBe('-25000.00')
        ->and($this->balances->balance($this->ledger('bank')->id))->toBe('50000.00');

    expect(m10Donation(['date' => '2027-04-02'])->receipt_no)->toBe('DON/2027-28/0001');
});

it('needs a PAN and the registration number for an 80G receipt, and refuses a wrong ledger', function () {
    expect(fn () => m10Donation(['is_80g' => true, 'registration_80g' => 'AAATS1234F20214']))->toThrow(DomainRefusal::class);
    expect(fn () => m10Donation(['ledger_id' => $this->ledger('surplus')->id]))->toThrow(DomainRefusal::class);
    expect(fn () => m10Donation(['through_id' => $this->ledger('electricity')->id]))->toThrow(DomainRefusal::class);

    $d = m10Donation(['is_80g' => true, 'donor_pan' => 'abcde1234f', 'registration_80g' => 'AAATS1234F20214']);
    expect($d->donor_pan)->toBe('ABCDE1234F')->and($d->is_80g)->toBeTrue();

    $this->get(route('accounts.donations.receipt', $d))->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('cancels a donation by reversing its voucher', function () {
    $d = m10Donation();
    $this->donations->cancel($d, 'Cheque returned', $this->admin);

    expect($d->voucher->fresh()->status)->toBe('cancelled')
        ->and($this->balances->balance($this->ledger('donation')->id))->toBe('0.00');
    expect(fn () => $this->donations->cancel($d, 'x', $this->userWithRole('clerk')))->toThrow(DomainRefusal::class);
});

it('records a donation from the screen, with validation, and guards the route', function () {
    Livewire::test(Donations::class)
        ->assertSee('No donations recorded yet')
        ->call('startAdding')
        ->set('form.donor_name', 'Meera Shah')
        ->set('form.amount', '5100')
        ->set('form.donor_pan', 'BAD')
        ->call('save')
        ->assertHasErrors(['form.donor_pan'])
        ->set('form.donor_pan', '')
        ->set('form.is_80g', true)
        ->call('save')
        ->assertHasErrors(['form.registration_80g'])
        ->set('form.is_80g', false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('adding', false)
        ->assertSee('DON/2026-27/0001');

    $this->actingAs($this->userWithRole('auditor'))->get(route('accounts.donations'))->assertForbidden();
    $this->actingAs($this->cashier())->get(route('accounts.donations'))->assertOk();
    Livewire::test(Donations::class)->call('askCancel', 1)->assertForbidden();
});

it('searches donations by receipt or voucher number, donor, purpose, cheque reference and amount', function () {
    $gupta = m10Donation(['reference' => 'UTR5544', 'donor_pan' => 'ABCDE1234F']);
    $iyer = m10Donation(['donor_name' => 'Meera Iyer', 'amount' => '7500', 'purpose' => 'Library books']);

    Livewire::test(Donations::class)
        ->assertSee('R. K. Gupta')->assertSee('Meera Iyer')
        ->set('search', $gupta->voucher->number)
        ->assertSee('R. K. Gupta')->assertDontSee('Meera Iyer')
        ->set('search', $iyer->receipt_no)
        ->assertSee('Meera Iyer')->assertDontSee('R. K. Gupta')
        ->set('search', '7,500')
        ->assertSee('Meera Iyer')->assertDontSee('R. K. Gupta')
        ->set('search', 'library')
        ->assertSee('Meera Iyer')->assertDontSee('R. K. Gupta')
        ->set('search', 'UTR5544')
        ->assertSee('R. K. Gupta')->assertDontSee('Meera Iyer')
        ->set('search', 'abcde1234')
        ->assertSee('R. K. Gupta')->assertDontSee('Meera Iyer')
        // A LIKE wildcard is a plain character: "_" matches nothing here.
        ->set('search', '_')
        ->assertSee('No donation matches')
        ->assertDontSee('R. K. Gupta');
});

it('starts a donation on the session’s day and refuses a date outside the top-bar session', function () {
    $screen = Livewire::test(Donations::class)
        ->call('startAdding')
        ->assertSet('form.date', '2026-10-02')
        ->set('form.donor_name', 'Meera Shah')
        ->set('form.amount', '5100')
        ->set('form.date', '2027-04-01')
        ->call('save')
        ->assertHasErrors(['form.date'])
        ->assertSet('adding', true);

    expect($screen->errors()->first('form.date'))->toBe('This date is outside session 2026-27. Change the session in the top bar.')
        ->and(Donation::query()->count())->toBe(0);
});
