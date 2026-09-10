<?php

use App\Models\Lookup;
use Laravel\Dusk\Browser;

/*
| Master lists at 360 / 768 / 1280 (ADR-018). Runs against the development
| database, so it takes back out anything it adds.
*/

it('shows the lists master at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach ([[360, 900, 'phone'], [768, 1000, 'tablet'], [1280, 1000, 'desktop']] as [$w, $h, $name]) {
            loggedIn($browser->resizeViewport($w, $h))
                ->visit('/settings/lists')
                ->waitForText('The controlled lists the forms offer')
                ->waitFor('tbody tr')
                ->pause(500)
                ->screenshot("lists-{$name}");

            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1);
        }

        $browser->assertSee('Principal')
            ->assertSeeLabel('Built in');
    });
});

it('switches list from the picker and keeps it in the address bar', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1000))
            ->visit('/settings/lists')
            ->waitForText('Principal')
            ->select('#type', 'department')
            ->waitForText('Mathematics')
            ->assertQueryStringHas('type', 'department')
            ->assertDontSee('PGT - Post graduate teacher')
            ->select('#type', 'employment_type')
            ->waitForText('Guest faculty')
            ->screenshot('lists-employment-types');
    });
});

it('adds a value and offers it on the staff form straight away', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1100))
            ->visit('/settings/lists?type=designation')
            ->waitForText('Principal')
            ->pressLabel('Add value')
            ->waitForLabel('Name')
            ->type('form.name', 'Robotics instructor')
            ->type('form.code', 'ROBOTICS')
            ->pressLabel('Add value')
            ->waitForText('Robotics instructor')
            ->screenshot('lists-added');

        // The point of the master: the form offers it without a deployment.
        $browser->visit('/staff/create')
            ->waitForText('Appointment')
            ->pause(600);

        $options = $browser->script(
            "return Array.from(document.getElementById('form.designation_code').options).map(o => o.value);"
        )[0];

        expect($options)->toContain('ROBOTICS');
    });

    Lookup::where('code', 'ROBOTICS')->delete();
});

it('deactivates a value rather than deleting it', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1000))
            ->visit('/settings/lists?type=designation')
            ->waitForText('Nursery teacher')
            ->pause(400);

        // Switch the built-in NTT row off, then check the staff form stops
        // offering it while the value itself survives.
        $browser->script(
            "const rows = Array.from(document.querySelectorAll('tbody tr'));"
            .'const row = rows.find(r => r.innerText.includes("NTT"));'
            .'row.scrollIntoView({block: "center"});'
            .'Array.from(row.querySelectorAll("button")).find(b => b.innerText.trim().toUpperCase() === "DEACTIVATE").click();'
        );

        $browser->waitForLabel('Inactive')->pause(600);

        $browser->visit('/staff/create')
            ->waitForText('Appointment')
            ->pause(600);

        $options = $browser->script(
            "return Array.from(document.getElementById('form.designation_code').options).map(o => o.value);"
        )[0];

        expect($options)->not->toContain('NTT');
    });

    // Put it back the way it was found.
    Lookup::whereNull('school_id')->where('code', 'NTT')->update(['is_active' => true]);
});
