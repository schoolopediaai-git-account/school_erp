<?php

use Laravel\Dusk\Browser;

/*
| The Tally-layout account reports (M10-72 .. M10-76) at the three widths of
| ADR-018: each opens without a server error, the body never scrolls
| sideways, and the folding and the keys work. Read-only against the dev
| database.
*/

dataset('tally-widths', [360, 768, 1280]);

it('opens every Tally report without a sideways scroll', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        // Tall, so one screenshot holds the whole report.
        $browser->resize($width, 2600)->visit('http://localhost:8001/_dusk/login/1/web');

        // A group to open: the first one the picker offers.
        $browser->visit('http://localhost:8001/accounts/reports?report=group')->pause(800);
        $group = $browser->script("const o = document.querySelector('select[name=group] option[value]:not([value=\"\"])'); return o ? o.value : null;")[0];

        foreach (['balance', 'income', 'trial', 'group', 'group-vouchers', 'columnar', 'payables', 'receivables', 'cashflow', 'fundsflow', 'ratios'] as $report) {
            $query = 'report='.$report.'&from=2026-04-01&to=2026-09-30'.(in_array($report, ['group', 'group-vouchers', 'columnar'], true) && $group ? '&group='.$group : '');
            $browser->visit('http://localhost:8001/accounts/reports?'.$query)->pause(1000);

            $browser->assertDontSee('Server Error')->assertDontSee('not active on this web address');
            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            $browser->screenshot("tally-$report-$width");
            expect($overflow)->toBeLessThanOrEqual(0, "$report scrolls sideways by {$overflow}px at $width");
        }

        // Alt+F1 opens every group of the balance sheet.
        $browser->visit('http://localhost:8001/accounts/reports?report=balance&to=2026-09-30')->pause(1000);
        $hidden = fn () => $browser->script("return [...document.querySelectorAll('tr[x-show]')].filter(r => r.offsetParent === null).length;")[0];
        $browser->script("window.dispatchEvent(new KeyboardEvent('keydown', { key: 'F1', altKey: true, bubbles: true }));");
        $browser->pause(400);
        expect($hidden())->toBe(0);
        $browser->screenshot("tally-balance-detailed-$width");
    });
})->with('tally-widths');
