<?php

use Laravel\Dusk\Browser;

/*
| Fees -> LWTC students at the three widths (ADR-018): the list, the Receive
| drawer, the Receipts drawer and the Change due modal. Read-only: it opens
| panels and presses Cancel, and saves nothing. Needs at least one LWTC
| student in the dev database. LWTC_ROW=<lwtc_students.id> picks the row.
*/

it('shows the LWTC list and its panels at 360, 768 and 1280 without a sideways scroll', function () {
    $row = (int) (getenv('LWTC_ROW') ?: 1);

    // The page's own component, not the chat widget's or the bell's.
    $call = fn (string $method) => "(() => { let el = document.querySelector('[dusk=\"lwtc-tab-open\"]'); while (el && ! el.hasAttribute('wire:id')) { el = el.parentElement; } Livewire.find(el.getAttribute('wire:id')).call({$method}); })()";

    $this->browse(function (Browser $browser) use ($row, $call) {
        $browser->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([1280 => 900, 768 => 1024, 360 => 780] as $width => $height) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001/fees/lwtc')
                ->waitFor('[dusk="lwtc-table"], [dusk="lwtc-empty"]', 10)
                ->pause(700);

            $scroll = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
            expect($scroll)->toBeLessThanOrEqual(0);
            $browser->screenshot("lwtc-list-{$width}");

            $browser->script($call("'openReceive', {$row}"));
            $browser->waitFor('[dusk="lwtc-receive"]', 10)->pause(700)->screenshot("lwtc-receive-{$width}");
            $browser->script($call("'closeReceive'"));
            $browser->pause(500);

            $browser->script($call("'openHistory', {$row}"));
            $browser->waitFor('[dusk="lwtc-history"]', 10)->pause(700)->screenshot("lwtc-history-{$width}");
            $browser->script($call("'closeHistory'"));
            $browser->pause(500);

            $browser->script($call("'editDue', {$row}"));
            $browser->waitFor('[dusk="lwtc-due-form"]', 10)->pause(500)->screenshot("lwtc-due-{$width}");
            $browser->script($call("'closeDue'"));
            $browser->pause(400);
        }
    });
});
