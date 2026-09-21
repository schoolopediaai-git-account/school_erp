<?php

use Laravel\Dusk\Browser;

/*
| Every select is a searchable combobox layered over a real <select>. These
| tests drive the visible control and then check the native element, because
| that is what Livewire actually reads.
*/

function signedInUser(Browser $browser): Browser
{
    $browser->visit('/dashboard');

    if (! str_contains($browser->driver->getCurrentURL(), '/login')) {
        return $browser;
    }

    return $browser->waitForText('Sign in')
        ->type('email', 'admin@school.test')
        ->type('password', 'password')
        ->click('form button[type="submit"]')
        ->waitForLocation('/dashboard');
}

it('filters a long list as you type and selects the match', function () {
    $this->browse(function (Browser $browser) {
        signedInUser($browser->resize(1280, 1100))
            ->visit('/students/create?step=4')
            ->waitForText('Permanent address')
            ->pause(300);

        // 36 states and union territories - exactly the list a native dropdown is bad at.
        $browser->script(
            "document.querySelector('#form-permanent_state_code-label').scrollIntoView({block: 'center'});"
        );

        $browser->pause(200)
            ->click('[aria-labelledby="form-permanent_state_code-label"]')
            ->waitFor('[aria-labelledby="form-permanent_state_code-label"] + div, [role="listbox"]')
            ->pause(200)
            ->type('[aria-label="Search options"]', 'utt')
            ->pause(300)
            ->screenshot('select-searching');

        $shown = $browser->script(
            "return Array.from(document.querySelectorAll('#form-permanent_state_code-listbox [role=option]')).map(o => o.innerText.trim());"
        )[0];

        expect($shown)->toBe(['Uttar Pradesh', 'Uttarakhand']);

        $browser->click('#form-permanent_state_code-listbox [role="option"]')->pause(400);

        // The native select is what Livewire binds to.
        $native = $browser->script("return document.getElementById('form.permanent_state_code').value;")[0];
        expect($native)->toBe('UP');
    });
});

it('says so when nothing matches', function () {
    $this->browse(function (Browser $browser) {
        signedInUser($browser->resize(1280, 1100))
            ->visit('/students/create?step=4')
            ->waitForText('Permanent address')
            ->pause(300);

        $browser->script("document.querySelector('#form-permanent_state_code-label').scrollIntoView({block: 'center'});");

        $browser->pause(200)
            ->click('[aria-labelledby="form-permanent_state_code-label"]')
            ->pause(200)
            ->type('[aria-label="Search options"]', 'zzz')
            ->pause(300)
            ->assertSee('Nothing matches');
    });
});

it('is keyboard operable end to end', function () {
    $this->browse(function (Browser $browser) {
        signedInUser($browser->resize(1280, 1100))
            ->visit('/students/create?step=4')
            ->waitForText('Permanent address')
            ->pause(300);

        $browser->script("document.querySelector('#form-permanent_state_code-label').scrollIntoView({block: 'center'});");

        // Typing a letter on the closed control opens it and starts the search,
        // the way a native select does.
        $browser->pause(200)
            ->click('[aria-labelledby="form-permanent_state_code-label"]')
            ->pause(200)
            ->keys('[aria-label="Search options"]', 'g', '{ARROW_DOWN}', '{ENTER}')
            ->pause(400);

        $native = $browser->script("return document.getElementById('form.permanent_state_code').value;")[0];

        // "g" offers Goa then Gujarat; one arrow down lands on Gujarat.
        expect($native)->toBe('GJ');
    });
});

it('hides the search box on a short list', function () {
    $this->browse(function (Browser $browser) {
        signedInUser($browser->resize(1280, 1100))
            ->visit('/students/create?step=1')
            ->waitForText('Admission details')
            ->pause(300)
            // Admission type has three options - a search box there is noise.
            ->click('[aria-labelledby="form-admission_type-label"]')
            ->pause(300)
            ->assertMissing('[aria-label="Search options"]')
            ->assertSee('Transfer from another school');
    });
});

it('shows the stored value when editing', function () {
    $this->browse(function (Browser $browser) {
        signedInUser($browser->resize(1280, 1000))
            ->visit('/students/1/edit')
            ->waitForText('Edit student')
            ->pause(500);

        $label = $browser->script(
            "return document.querySelector('[aria-labelledby=\"form-school_class_id-label\"] span').innerText.trim();"
        )[0];

        // The class master supplies names, so the control shows the name.
        expect($label)->toBe('Class VI');
    });
});

it('keeps the register filters working through the new control', function () {
    $this->browse(function (Browser $browser) {
        signedInUser($browser->resize(1280, 1100))
            ->visit('/students')
            ->waitForText('Students')
            ->pause(300)
            ->click('[aria-labelledby="status-label"]')
            ->pause(300)
            // Alpine's x-for leaves its <template> in the DOM as the first
            // child, so :nth-child is off by one - :nth-of-type counts the
            // <li> elements only.
            ->click('#status-listbox li:nth-of-type(2) [role="option"]')
            // Wait for the filtered result rather than guessing at the round
            // trip - a fixed pause passes alone and races under a full suite.
            ->waitUntilMissingText('Aarav')
            ->screenshot('select-filter-applied')
            ->assertSee('Advait');
    });
});
