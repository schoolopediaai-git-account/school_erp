<?php

use Laravel\Dusk\Browser;

/*
| Every accounts page at the three widths of ADR-018 (M10-10): it opens with
| no server error and the body never scrolls sideways. Read-only - nothing is
| saved, because the dev database's books are append-only.
*/

dataset('accounts-widths', [360, 768, 1280]);

it('opens every accounts page without a sideways scroll', function (int $width) {
    $pages = [
        'dashboard' => '/accounts',
        'daybook' => '/accounts/day-book',
        'entry' => '/accounts/entry',
        'reports' => '/accounts/reports',
        'analysis' => '/accounts/analysis',
        'vendors' => '/accounts/vendors',
        'opening-bills' => '/accounts/opening-bills',
        'bank' => '/accounts/bank',
        'donations' => '/accounts/donations',
        'recurring' => '/accounts/recurring',
        'budgets' => '/accounts/budgets',
        'assets' => '/accounts/fixed-assets',
        'ledgers' => '/accounts/ledgers',
        'opening-balances' => '/accounts/opening-balances',
        'year-end' => '/accounts/year-end',
        'settings' => '/accounts/settings',
    ];

    $this->browse(function (Browser $browser) use ($width, $pages) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ($pages as $name => $path) {
            $browser->visit('http://localhost:8001'.$path)->pause(1000);

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            $browser->screenshot("accounts-all-$name-$width");

            $browser->assertDontSee('Server Error')->assertDontSee('not active on this web address');
            expect($overflow)->toBeLessThanOrEqual(0, "$path scrolls sideways by {$overflow}px at $width");
        }
    });
})->with('accounts-widths');
