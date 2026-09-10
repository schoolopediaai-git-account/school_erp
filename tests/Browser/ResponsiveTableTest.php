<?php

use Laravel\Dusk\Browser;

/*
| Record tables at three widths (ADR-018): cards on a phone, a scrolling table
| with the identity pinned on a tablet, the whole table on a desktop.
*/

it('turns the register into one card per student on a phone', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(360, 900))
            ->visit('/students')
            ->waitForText('Students')
            ->pause(600)
            ->screenshot('table-phone-cards');

        // The column headings are gone from view - each cell carries its own.
        $headVisible = $browser->script(
            "return document.querySelector('table[data-stack] thead').getBoundingClientRect().height > 5;"
        )[0];

        expect($headVisible)->toBeFalse();

        // Every labelled cell actually renders its label, so no value is left
        // sitting on the card with nothing saying what it is.
        $labelled = $browser->script(
            "const tds = Array.from(document.querySelectorAll('table[data-stack] tbody td[data-label]'));"
            .'return tds.every(td => getComputedStyle(td, "::before").content.length > 2);'
        )[0];

        expect($labelled)->toBeTrue();

        // A card is a block, not a table row squeezed into 360px.
        $stacked = $browser->script(
            "return getComputedStyle(document.querySelector('table[data-stack] tbody tr')).display;"
        )[0];

        expect($stacked)->toBe('flex');

        // And the page itself never scrolls sideways.
        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1);
    });
});

it('keeps the name on screen while a tablet scrolls the register sideways', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(768, 1000))
            ->visit('/students')
            ->waitForText('Students')
            ->pause(600);

        // Still a table at this width - the row across is still the record.
        $display = $browser->script(
            "return getComputedStyle(document.querySelector('table[data-stack] tbody tr')).display;"
        )[0];

        expect($display)->toBe('table-row');

        // Scroll the container right, and the identity columns stay put.
        $before = $browser->script(
            "const c = document.querySelector('table[data-pin]').closest('div');"
            ."const n = document.querySelector('table[data-pin] tbody td[data-cell=\"identity\"]');"
            .'return n.getBoundingClientRect().left;'
        )[0];

        $browser->script(
            "document.querySelector('table[data-pin]').closest('div').scrollLeft = 400;"
        );
        $browser->pause(400)->screenshot('table-tablet-pinned');

        $after = $browser->script(
            "const n = document.querySelector('table[data-pin] tbody td[data-cell=\"identity\"]');"
            .'return n.getBoundingClientRect().left;'
        )[0];

        expect(abs($after - $before))->toBeLessThan(4);

        // The container scrolled, so there was something to scroll to.
        $scrolled = $browser->script(
            "return document.querySelector('table[data-pin]').closest('div').scrollLeft;"
        )[0];

        expect($scrolled)->toBeGreaterThan(0);
    });
});

it('shows the whole table on a desktop', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1000))
            ->visit('/students')
            ->waitForText('Students')
            ->pause(500)
            ->assertSeeLabel('Adm. no')
            ->assertSeeLabel('Father / guardian')
            ->assertSeeLabel('Actions');

        // Nothing is pinned once everything fits.
        $position = $browser->script(
            "return getComputedStyle(document.querySelector('table[data-pin] tbody td')).position;"
        )[0];

        expect($position)->toBe('static');
    });
});

it('stacks the academic session list on a phone too', function () {
    // The fault was never one screen: every record table had the same one.
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(360, 900))
            ->visit('/settings/sessions')
            ->waitForText('Academic sessions')
            ->pause(600)
            ->screenshot('table-phone-sessions');

        // The labels are drawn by CSS from data-label, so they are in the
        // rendered page but not in innerText - assertSee cannot see them.
        $labels = $browser->script(
            "return Array.from(document.querySelectorAll('table[data-stack] tbody td[data-label]'))"
            .'.map(td => getComputedStyle(td, "::before").content).join(" ");'
        )[0];

        expect($labels)->toContain('Runs')->toContain('Enrolments');

        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1);
    });
});

it('names the school on a phone, where the sidebar is shut', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(360, 900))
            ->visit('/dashboard')
            ->waitForText('Dashboard')
            ->pause(500)
            ->screenshot('phone-topbar')
            // The drawer is closed, so the bar is the only place the school
            // can say whose school this is.
            ->assertSee('Schoolopedia Public School');

        $mark = $browser->script(
            "const el = document.querySelector('header a img, header a span span');"
            .'return el ? el.getBoundingClientRect().height > 0 : false;'
        )[0];

        expect($mark)->toBeTrue();

        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1);
    });
});
