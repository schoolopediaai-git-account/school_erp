<?php

use Laravel\Dusk\Browser;

/*
| The class master at the three acceptance widths, and the thing that was
| actually broken on a phone: assigning sections to a class.
*/

it('captures the class master at each width', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1280, 1000));

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1440] as $band => $width) {
            $browser->resize($width, 1800)
                ->visit('/settings/classes?selected=1')
                ->waitForText('Classes')
                ->pause(500)
                ->screenshot("cls-{$band}");

            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1, "classes @ {$width}: body scrolls sideways by {$overflow}px");
        }
    });
});

it('keeps every class action reachable on a phone', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(360, 900))
            ->visit('/settings/classes')
            ->waitForText('Classes')
            ->pause(500);

        // The table put Delete off the right edge; the card puts all three
        // actions on their own row. Every one must be inside the viewport.
        $offscreen = $browser->script(
            "return Array.from(document.querySelectorAll('button')).filter(b => b.offsetParent !== null)"
            .'.filter(b => b.getBoundingClientRect().right > window.innerWidth + 1).length;'
        )[0];

        expect($offscreen)->toBe(0);
    });
});

it('assigns a section from inside the class card on a phone', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(360, 900))
            ->visit('/settings/classes')
            ->waitForText('Classes')
            ->pause(500);

        // mount() selects the first class, so exactly one card is open. The
        // tick list lives inside that card rather than in a panel below
        // fifteen rows, and only ever one is on screen.
        $openLists = "return Array.from(document.querySelectorAll('input[type=checkbox]'))"
            .'.filter(el => el.offsetParent !== null).length;';

        expect($browser->script($openLists)[0])->toBeGreaterThan(0);

        // Opening another class moves the list there instead of stacking.
        $browser->script(
            "Array.from(document.querySelectorAll('button')).find(b => b.innerText.trim() === 'SECTIONS').click();"
        );

        $browser->waitForText('SECTIONS THIS CLASS RUNS')
            ->pause(400)
            ->screenshot('cls-mobile-sections-open');

        $openCards = $browser->script(
            "return Array.from(document.querySelectorAll('p')).filter(p => p.innerText.trim() === 'SECTIONS THIS CLASS RUNS').length;"
        )[0];

        expect($openCards)->toBe(1);

        $browser->script(
            "Array.from(document.querySelectorAll('label')).find(l => l.innerText.trim().startsWith('Section C')).querySelector('input').click();"
        );

        $browser->waitForText('added to')
            ->assertSee('Section C added to Lower KG');

        // Put it back so the seed data is unchanged for other tests.
        $browser->pause(700)->script(
            "Array.from(document.querySelectorAll('label')).find(l => l.innerText.trim().startsWith('Section C')).querySelector('input').click();"
        );

        $browser->waitForText('removed from');
    });
});

it('opens the class form on demand', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(360, 900))
            ->visit('/settings/classes')
            ->waitForText('Classes')
            // Wait for the control that proves the page has settled before
            // asserting something is absent - otherwise the assertion can win
            // the race and pass or fail on timing rather than on behaviour.
            ->waitFor('button[wire\:click="startAddingClass"]')
            // A form left open pushed a fifteen-row list off the screen.
            ->assertDontSee('Printed on marksheets')
            ->pressLabel('New class')
            ->waitForText('Printed on marksheets')
            ->screenshot('cls-mobile-form-open');
    });
});
