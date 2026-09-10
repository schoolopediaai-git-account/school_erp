<?php

use Laravel\Dusk\Browser;

/*
| The admission stepper at three widths (ADR-018). Seven steps with names do
| not fit on a phone, and a row that scrolls sideways hides the ones nobody
| knows to drag for - so the small screen numbers them and names the one you
| are on.
*/

it('fits every step on a phone without scrolling sideways', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(360, 900))
            ->visit('/students/create?step=3')
            ->waitForText('Father')
            ->pause(500)
            ->screenshot('steps-phone');

        // All seven are on screen, inside the page, at a real tap size.
        $fit = $browser->script(
            "const b = Array.from(document.querySelectorAll('nav[aria-label] ol button'))"
            .'.filter(e => e.offsetParent !== null);'
            .'return [b.length, Math.min(...b.map(e => e.getBoundingClientRect().height)),'
            .'Math.max(...b.map(e => e.getBoundingClientRect().right)) <= window.innerWidth];'
        )[0];

        expect($fit[0])->toBe(7)
            ->and($fit[1])->toBeGreaterThanOrEqual(40)
            ->and($fit[2])->toBeTrue();

        // The numbers cannot say what step 3 is, so the line under them does.
        $browser->assertSeeLabel('Step 3 of 7')
            ->assertSee('Parents')
            ->assertSee('Father and mother');

        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1);
    });
});

it('marks a step that failed validation, from any width', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(360, 900))
            ->visit('/students/create')
            ->waitForText('Admission details')
            ->pause(400)
            ->pressLabel('Continue')
            ->waitForText('The class field is required')
            ->pause(300)
            ->screenshot('steps-phone-error');

        // The failing step reads "!", not its number - the whole point of the
        // control is knowing where the problem is without hunting for it.
        $marked = $browser->script(
            "const b = Array.from(document.querySelectorAll('nav[aria-label] ol button'))"
            .'.filter(e => e.offsetParent !== null);'
            .'return b[0].innerText.trim();'
        )[0];

        expect($marked)->toBe('!');
    });
});

it('shows the named list beside the form on a desktop', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1000))
            ->visit('/students/create?step=3')
            ->waitForText('Father')
            ->pause(400)
            ->screenshot('steps-desktop')
            // Every step is named here, not just the current one.
            ->assertSee('Previous school')
            ->assertSee('Health & other')
            ->assertSee('Transfer certificate');

        // The compact row is for small screens only: with every step named,
        // a "Step 3 of 7" line would be saying it twice.
        $browser->assertDontSee(mb_strtoupper('Step 3 of 7'));
    });
});
