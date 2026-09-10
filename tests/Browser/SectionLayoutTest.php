<?php

use App\Models\Section;
use Laravel\Dusk\Browser;

/*
| The section master's layout, driven at the three acceptance widths.
| A screenshot proves it renders; these prove it works.
*/

it('captures the section master at each width', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1280, 1000));

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1440] as $band => $width) {
            $browser->resize($width, 1600)
                ->visit('/settings/sections')
                ->waitForText('Sections')
                ->pause(400)
                ->screenshot("sec-{$band}");

            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1, "sections @ {$width}: body scrolls sideways by {$overflow}px");
        }
    });
});

it('keeps the form closed until it is asked for', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(360, 900))
            ->visit('/settings/sections')
            ->waitForText('Sections')
            ->pause(300)
            // A form that sits open forever pushes the list off a phone screen.
            ->assertDontSee('A, B, Blue, Rose')
            ->pressLabel('New section')
            // Wait for the round trip rather than guessing at it - a fixed
            // pause passes alone and races under a full suite.
            ->waitForText('A, B, Blue, Rose')
            ->screenshot('sec-mobile-add-open');
    });
});

it('caps the class chips and expands them on request', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1200))
            ->visit('/settings/sections')
            ->waitForText('Sections')
            ->pause(300);

        // Section A runs 15 classes; only six chips plus a counter are shown.
        // Count what is actually on screen - the extra chips exist in the DOM
        // behind x-show, so querying all spans would count them too.
        $visible = "return Array.from(document.querySelectorAll('tbody tr:first-child td:nth-child(2) span'))"
            .'.filter(el => el.offsetParent !== null).length;';

        $before = $browser->script($visible)[0];

        expect($before)->toBeLessThan(10);

        $browser->click('tbody tr:first-child td:nth-child(2) button')
            ->pause(400)
            ->screenshot('sec-chips-expanded');

        $after = $browser->script($visible)[0];

        expect($after)->toBeGreaterThan($before);
    });
});

it('adds a section from the phone layout', function () {
    // Browser tests run against the development database and nothing rolls
    // back, so this one clears its own trace at both ends.
    Section::where('name', 'E')->forceDelete();

    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(360, 900))
            ->visit('/settings/sections')
            ->waitForText('Sections')
            ->pause(300)
            ->pressLabel('New section')
            ->waitForText('A, B, Blue, Rose')
            // The input id contains a dot ("form.name"), so a CSS #id selector
            // would need escaping - match on the name attribute instead.
            ->type('input[name="form.name"]', 'E')
            // The header opens the panel; the panel saves. Two different
            // labels, so neither the user nor the test can confuse them.
            ->pressLabel('Save section')
            ->waitForText('Section saved.')
            ->pause(500)
            ->assertSee('Not assigned to any class');
    });

    expect(Section::where('name', 'E')->exists())->toBeTrue();

    Section::where('name', 'E')->forceDelete();
});

it('opens the panel prefilled when editing', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1200))
            ->visit('/settings/sections')
            ->waitForText('Sections')
            ->pause(300)
            ->click('tbody tr:first-child td:last-child button')
            ->waitForText(mb_strtoupper(__('Edit section')));

        $value = $browser->script("return document.getElementById('form.name').value;")[0];

        expect($value)->toBe('A');
    });
});
