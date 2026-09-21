<?php

use App\Models\SchoolClass;
use Laravel\Dusk\Browser;

/*
| Optional subjects on a phone and a desktop: the class list, the choice
| buttons per student, and the set-up panel. Read-only - it picks nothing.
*/

function optionalsLogin(Browser $browser): Browser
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

it('records optional subjects at both widths', function () {
    $class = SchoolClass::where('code', 'VIII')->value('id');

    $this->browse(function (Browser $browser) use ($class) {
        optionalsLogin($browser)->resize(390, 844);

        $browser->visit('/academics/optional-subjects?class='.$class)->waitForText('Who chose what', 10)->pause(600);
        $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
        expect($overflow)->toBeLessThanOrEqual(0);

        $browser->resize(390, 2200)->pause(400)->screenshot('optionals-phone')->resize(390, 844);

        // The set-up panel opens on a phone too.
        $browser->script("[...document.querySelectorAll('button')].find(b => b.innerText.includes('SET UP THE OPTIONS'))?.click();");
        $browser->waitForText('Chosen by the student', 10);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);

        $browser->resize(1440, 2000)->visit('/academics/optional-subjects?class='.$class)
            ->waitForText('Who chose what', 10)->pause(800)->screenshot('optionals-desktop');

        // Every student row offers both sides of the choice.
        $buttons = $browser->script("return document.querySelectorAll('tbody button[aria-pressed]').length;")[0];
        expect($buttons)->toBeGreaterThan(10);
    });
});
