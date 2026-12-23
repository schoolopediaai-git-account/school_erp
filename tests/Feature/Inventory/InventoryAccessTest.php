<?php

use App\Livewire\Inventory\AskForItems;
use App\Livewire\Inventory\Entries;
use App\Livewire\Inventory\OpeningImport;
use App\Livewire\Inventory\Requests;
use App\Livewire\Inventory\Setup;
use App\Livewire\Inventory\StockIn;
use App\Livewire\Inventory\StockList;
use App\Livewire\Inventory\StockOut;
use App\Support\Access\Abilities;
use App\Support\License\LicenseModules;
use App\Support\Navigation\Menu;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpInventory;

/*
| Who reaches the inventory pages (M19-15, M19-17): admin everything, the
| store keeper the stock, stock in / out and setup (not its Settings tab, nor
| opening stock), the accountant
| the stock and reports, a teacher nothing. The licence's `inventory` module
| owns every inventory.* ability.
*/

uses(SetsUpInventory::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00:00'));
    $this->setUpInventory();
});

const INVENTORY_PAGES = [
    'inventory.stock' => 'inventory.view',
    'inventory.stock-in' => 'inventory.entry',
    'inventory.stock-out' => 'inventory.entry',
    'inventory.entries' => 'inventory.view',
    'inventory.sale' => 'inventory.entry',
    'inventory.returns' => 'inventory.entry',
    'inventory.write-offs' => 'inventory.entry',
    'inventory.counts' => 'inventory.entry',
    'inventory.handover' => 'inventory.entry',
    'inventory.shortfall' => 'inventory.view',
    'inventory.approvals' => 'inventory.approve',
    'inventory.orders' => 'inventory.entry',
    'inventory.requests' => 'inventory.entry',
    'inventory.ask' => 'inventory.request',
    'inventory.reports' => 'inventory.view',
    'inventory.setup' => 'inventory.entry',
    'inventory.opening' => 'inventory.settings',
];

it('opens every inventory page for the admin', function () {
    $this->actingAs($this->inventoryUser('admin'));

    foreach (array_keys(INVENTORY_PAGES) as $route) {
        $this->get(route($route))->assertOk();
    }
});

it('gives the store keeper the stock, stock in and out and setup, but not opening stock', function () {
    $keeper = $this->inventoryUser('store_keeper');
    $this->actingAs($keeper);

    expect(Abilities::for($keeper))->toContain('inventory.view', 'inventory.entry')
        ->not->toContain('inventory.settings', 'inventory.reports', 'inventory.approve', 'accounts.view');

    foreach (['inventory.stock', 'inventory.stock-in', 'inventory.stock-out', 'inventory.entries', 'inventory.setup'] as $route) {
        $this->get(route($route))->assertOk();
    }
    $this->get(route('inventory.opening'))->assertForbidden();
});

it('gives the accountant the stock and the reports, not entry', function () {
    $accountant = $this->inventoryUser('accountant');

    expect(Abilities::for($accountant))->toContain('inventory.view', 'inventory.reports')
        ->not->toContain('inventory.entry', 'inventory.settings');
});

it('keeps a teacher out of every store page and screen, but lets them ask for items', function () {
    $teacher = $this->inventoryUser('teacher');
    $this->actingAs($teacher);

    expect(Abilities::for($teacher))->toContain('inventory.request')
        ->not->toContain('inventory.view', 'inventory.entry');

    foreach (array_keys(INVENTORY_PAGES) as $route) {
        $route === 'inventory.ask'
            ? $this->get(route($route))->assertOk()
            : $this->get(route($route))->assertForbidden();
    }

    foreach ([StockList::class, StockIn::class, StockOut::class, Entries::class, Setup::class, OpeningImport::class, Requests::class] as $screen) {
        Livewire::test($screen)->assertForbidden();
    }

    Livewire::test(AskForItems::class)->assertOk();
});

it('gives asking for items to teachers, class teachers, lab assistants, heads, admin and principal - not the store keeper or accountant', function () {
    foreach (['teacher', 'class_teacher', 'lab_assistant', 'head_of_department', 'admin', 'principal'] as $role) {
        expect(Abilities::for($this->inventoryUser($role)))->toContain('inventory.request');
    }

    foreach (['store_keeper', 'accountant', 'parent'] as $role) {
        expect(Abilities::for($this->inventoryUser($role)))->not->toContain('inventory.request');
    }

    expect(LicenseModules::isOff('inventory.request', ['inventory']))->toBeTrue();
});

it('puts the pages in the menu under Store, each on its own ability', function () {
    $entries = collect(Menu::sections()[__('Store')]);

    expect($entries->pluck('ability', 'route')->all())->toBe(INVENTORY_PAGES)
        ->and(Abilities::all())->toContain('inventory.view', 'inventory.entry', 'inventory.approve', 'inventory.reports', 'inventory.settings');
});

it('is owned by the inventory licence module', function () {
    foreach (['inventory.view', 'inventory.entry', 'inventory.approve', 'inventory.reports', 'inventory.settings', 'inventory.settings:edit'] as $ability) {
        expect(LicenseModules::isOff($ability, ['inventory']))->toBeTrue()
            ->and(LicenseModules::isOff($ability, ['library', 'fees']))->toBeFalse();
    }

    expect(LicenseModules::strip(['inventory.view', 'students.view'], ['inventory']))->toBe(['students.view']);
});
