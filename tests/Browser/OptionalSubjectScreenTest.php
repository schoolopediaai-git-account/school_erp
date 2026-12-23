<?php

use App\Models\SchoolClass;
use Laravel\Dusk\Browser;

/*
| Optional subjects on a phone and a desktop: pick a class and
| a section, then its students. Read-only - it assigns nothing.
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

it('shows the students of a section at both widths', function () {
    $class = SchoolClass::where('code', 'VIII')->firstOrFail();
    $section = $class->sections()->wherePivot('is_active', true)->value('sections.id');

    $this->browse(function (Browser $browser) use ($class, $section) {
        optionalsLogin($browser);

        foreach ([390, 1440] as $width) {
            $browser->resize($width, 900)
                ->visit('/academics/optional-subjects')->waitFor('[dusk=pick-first]', 10)
                ->visit('/academics/optional-subjects?class='.$class->id.'&section='.$section)
                ->waitForText('Students', 10)->pause(600);

            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
        }
    });
});
