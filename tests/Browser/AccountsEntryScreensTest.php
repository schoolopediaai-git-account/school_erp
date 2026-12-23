<?php

use Laravel\Dusk\Browser;

/*
| Accounts dashboard, its Payment button into Voucher entry, and the Day Book
| (M10-05, M10-35, M10-64) at the three
| widths of ADR-018: the body never scrolls sideways. Nothing is saved - the
| dev database's books are append-only.
*/

dataset('entry-widths', [360, 768, 1280]);

it('renders the accounts dashboard, Voucher entry from its Payment button and the Day Book', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

        $browser->visit('http://localhost:8001/accounts')->pause(1200);
        expect($overflow())->toBeLessThanOrEqual(0);
        $browser->screenshot("accounts-dashboard-$width");

        // The Payment button opens Voucher entry on a Payment (M10-64).
        $browser->click('[dusk="add-expense"]')->waitForLocation('/accounts/voucher', 10)->pause(800);
        expect($overflow())->toBeLessThanOrEqual(0);
        $browser->screenshot("accounts-voucher-payment-$width");

        $browser->visit('http://localhost:8001/accounts/day-book?from=2026-04-01&to=2026-10-31')->pause(1200);
        expect($overflow())->toBeLessThanOrEqual(0);
        $browser->screenshot("accounts-daybook-$width");
    });
})->with('entry-widths');
