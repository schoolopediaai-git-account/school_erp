<?php

use Laravel\Dusk\Browser;

/*
| Every inventory page at the three widths of ADR-018 (M19-06): it opens with
| no server error and the body never scrolls sideways, and the entry drawers
| open the same way. Nothing is saved - stock movements are append-only.
*/

dataset('inventory-widths', [360, 768, 1280]);

it('opens every inventory page without a sideways scroll', function (int $width) {
    $pages = [
        'stock' => ['/inventory', null],
        'stock-in' => ['/inventory/stock-in', 'stock-in-start'],
        'stock-out' => ['/inventory/stock-out', 'stock-out-start'],
        'entries' => ['/inventory/entries', null],
        'setup' => ['/inventory/setup', 'add-item'],
        'opening' => ['/inventory/opening-stock', null],
        'sale' => ['/inventory/sale', null],
        'returns' => ['/inventory/returns', null],
        'write-offs' => ['/inventory/write-offs', null],
        'counts' => ['/inventory/stock-counts', null],
        'approvals' => ['/inventory/approvals', null],
        'handover' => ['/inventory/still-to-give', null],
        'shortfall' => ['/inventory/what-to-order', null],
        'reports-stock' => ['/inventory/reports?report=stock', null],
        'reports-low' => ['/inventory/reports?report=low', null],
        'reports-item' => ['/inventory/reports?report=item', null],
        'reports-bought' => ['/inventory/reports?report=bought', null],
        'reports-given' => ['/inventory/reports?report=given', null],
        'reports-sold' => ['/inventory/reports?report=sold', null],
        'reports-used' => ['/inventory/reports?report=used', null],
        'reports-damaged' => ['/inventory/reports?report=damaged', null],
        'reports-idle' => ['/inventory/reports?report=idle', null],
        'reports-loans' => ['/inventory/reports?report=loans', null],
        'orders' => ['/inventory/orders', null],
        'requests' => ['/inventory/asked-for', null],
        'ask' => ['/inventory/ask', null],
    ];

    $this->browse(function (Browser $browser) use ($width, $pages) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ($pages as $name => [$path, $drawer]) {
            $browser->visit('http://localhost:8001'.$path)->pause(1000);

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            $browser->screenshot("inventory-all-$name-$width");

            $browser->assertDontSee('Server Error')->assertDontSee('not active on this web address');
            expect($overflow)->toBeLessThanOrEqual(0, "$path scrolls sideways by {$overflow}px at $width");

            if ($drawer) {
                // Setup on a fresh school shows "Add your first item" instead of the header button.
                $browser->script("document.querySelector('[dusk=\"$drawer\"], [wire\\\\:click=\"addItem\"]').click()");
                $browser->pause(3000);
                $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
                $browser->screenshot("inventory-all-$name-drawer-$width");
                expect($overflow)->toBeLessThanOrEqual(0, "$path drawer scrolls sideways by {$overflow}px at $width");
            }
        }
    });
})->with('inventory-widths');
