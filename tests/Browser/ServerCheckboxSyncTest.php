<?php

use Laravel\Dusk\Browser;

/*
 * A server-drawn "All" box (@checked + wire:click) follows the row boxes
 * even after it has been clicked: a clicked box ignores a changed `checked`
 * attribute, so resources/js/checkbox-sync.js sets the tick on every
 * Livewire re-render. Give fees first. Nothing is saved.
 */
it('keeps the All box in step with the rows after it has been clicked', function () {
    $this->browse(function (Browser $browser) {
        $browser->visit('http://localhost:8001/_dusk/login/1/web')
            ->resizeViewport(1280, 900)
            ->visit('http://localhost:8001/fees/setup/give')
            ->waitFor('select[name=pickClass]', 20)
            ->pause(300);

        $rows = "Array.from(document.querySelectorAll('input[dusk^=tick-]:not([dusk=tick-all])')).filter(i => ! i.disabled)";
        $all = "document.querySelector('[dusk=tick-all]').checked";

        // Each class in turn until one has boxes to tick.
        $classes = $browser->script("return Array.from(document.querySelector('select[name=pickClass]').options).map(o => o.value).filter(v => v !== '')")[0];
        foreach ($classes as $id) {
            $browser->script("const s = document.querySelector('select[name=pickClass]'); s.value = '{$id}'; s.dispatchEvent(new Event('change', {bubbles: true}))");
            $browser->pause(1500);
            if ($browser->script("return !! document.querySelector('[dusk=tick-all]') && {$rows}.length > 1")[0]) {
                break;
            }
        }
        $browser->assertPresent('@tick-all');

        // All on: every free row and the All box are ticked.
        $browser->click('@tick-all')
            ->waitUntil("{$rows}.every(i => i.checked)", 20)
            ->waitUntil($all, 10);

        // All off: the free rows come off and so does the All box.
        $browser->click('@tick-all')
            ->waitUntil("{$rows}.every(i => ! i.checked)", 20);
        $browser->waitUntil("! {$all}", 10);

        // Ticking each row by hand ticks the All box too.
        $count = (int) $browser->script("return {$rows}.length")[0];
        for ($i = 1; $i <= $count; $i++) {
            $browser->script("{$rows}.filter(i => ! i.checked)[0].click()");
            $browser->waitUntil("{$rows}.filter(i => i.checked).length === {$i}", 10)->pause(400);
        }
        $browser->waitUntil($all, 10);

        // Unticking one row unticks it.
        $browser->script("{$rows}.filter(i => i.checked).pop().click()");
        $browser->waitUntil("! {$all}", 10);

        expect(true)->toBeTrue();
    });
});

/*
 * The same on the Students list: the page box follows the row boxes after
 * it has been clicked (resources/js/checkbox-sync.js). Nothing is saved.
 */
it('keeps the Students list page box in step with the rows', function () {
    $this->browse(function (Browser $browser) {
        $page = "document.querySelector('input[data-guide=tick]')";
        $rows = "Array.from(document.querySelectorAll('tbody input[type=checkbox][value]'))";

        $browser->visit('http://localhost:8001/_dusk/login/1/web')
            ->resizeViewport(1280, 900)
            ->visit('http://localhost:8001/students')
            ->waitUntil("!! {$page} && {$rows}.length > 1", 20)
            ->pause(300);

        // Page box on: every row on; one row off: the page box goes off.
        $browser->script("{$page}.click()");
        $browser->waitUntil("{$rows}.every(i => i.checked)", 20)->waitUntil("{$page}.checked", 10);
        $browser->script("{$rows}[0].click()");
        $browser->waitUntil("! {$page}.checked", 10);

        // That row back on: the page box comes back on.
        $browser->script("{$rows}[0].click()");
        $browser->waitUntil("{$page}.checked", 10);

        // Page box off clears the page.
        $browser->script("{$page}.click()");
        $browser->waitUntil("{$rows}.every(i => ! i.checked)", 20)->waitUntil("! {$page}.checked", 10);

        expect(true)->toBeTrue();
    });
});
