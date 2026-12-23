<?php

use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\TallyReportService;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| One report service instance used for two companies (dashboard "All",
| consolidated report) must read each company's own chart, never the one it
| happened to read first.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    $this->other = $this->makeCompany(['name' => 'RBSE Wing', 'short_name' => 'RBSE']);
});

it('re-reads the ledger list when the company changes', function () {
    $reports = app(AccountReportService::class);

    $idsA = array_keys($reports->ledgers());
    $idsB = $this->inCompany($this->other, fn () => array_keys($reports->ledgers()));

    expect(array_intersect($idsA, $idsB))->toBe([])
        ->and($idsB)->not->toBeEmpty()
        // and back to A gives A's list again
        ->and(array_keys($reports->ledgers()))->toBe($idsA);
});

it('re-reads the Tally group tree when the company changes', function () {
    $tally = app(TallyReportService::class);

    $groupsA = array_keys($tally->groups());
    $groupsB = $this->inCompany($this->other, fn () => array_keys($tally->groups()));

    expect(array_intersect($groupsA, $groupsB))->toBe([])
        ->and($groupsB)->not->toBeEmpty();
});

it('totals the same income per company through one shared instance', function () {
    $this->posting->income($this->ledger('donation')->id, '3500', $this->ledger('cash')->id, '2026-09-10');
    $this->inCompany($this->other, fn () => $this->posting->income(
        $this->chart->ledgerId('donation'), '800', $this->chart->ledgerId('cash'), '2026-09-12'
    ));

    $reports = app(AccountReportService::class);
    $nameOf = fn (int $id) => $reports->ledgers()[$id]['name'] ?? null;

    $cashA = $this->ledger('cash')->id;
    $cashB = $this->inCompany($this->other, fn () => $this->chart->ledgerId('cash'));

    expect($nameOf($cashA))->not->toBeNull()
        ->and($this->inCompany($this->other, fn () => $nameOf($cashB)))->not->toBeNull()
        ->and($this->inCompany($this->other, fn () => $nameOf($cashA)))->toBeNull();
});
