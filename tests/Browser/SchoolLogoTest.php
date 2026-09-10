<?php

use App\Models\School;
use App\Services\AcademicStructureService;
use Laravel\Dusk\Browser;

/*
| The logo, end to end: preview before saving, then everywhere it belongs.
| These run against the development database, so the test clears the logo at
| both ends and leaves the school as it found it.
*/

function clearLogo(): void
{
    $school = School::query()->first();

    if ($school?->logo_path) {
        app(AcademicStructureService::class)->removeLogo($school);
    }
}

it('previews the chosen file before it is saved', function () {
    clearLogo();

    // A recognisable mark, not noise - a screenshot of random pixels is
    // indistinguishable from an empty box.
    $fixture = realpath(base_path('tests/Browser/fixtures/logo.png'));

    $this->browse(function (Browser $browser) use ($fixture) {
        asAdmin($browser->resize(1440, 1200))
            ->visit('/settings/school')
            ->waitForText('School details')
            ->pause(400)
            ->assertSeeLabel('No logo')
            ->attach('input[type="file"]', $fixture)
            // The preview says what it will become, and says it is not saved.
            ->waitForText('Not saved yet')
            ->assertSeeLabel('After save');

        $browser->script("document.querySelector('input[type=file]').scrollIntoView({block: 'center'});");
        $browser->pause(400)->screenshot('logo-preview');

        $previews = $browser->script(
            "return Array.from(document.querySelectorAll('img')).filter(i => i.offsetParent !== null).length;"
        )[0];

        expect($previews)->toBe(1);
    });

    // Nothing was written - a preview must not be a save.
    expect(School::query()->first()->logo_path)->toBeNull();
});

it('shows the saved logo in the sidebar and on the sign-in screen', function () {
    clearLogo();

    // A recognisable mark, not noise - a screenshot of random pixels is
    // indistinguishable from an empty box.
    $fixture = realpath(base_path('tests/Browser/fixtures/logo.png'));

    $this->browse(function (Browser $browser) use ($fixture) {
        asAdmin($browser->resize(1440, 1200))
            ->visit('/settings/school')
            ->waitForText('School details')
            ->pause(400)
            ->attach('input[type="file"]', $fixture)
            ->waitForText('Not saved yet')
            ->pressLabel('Save details')
            ->waitForText('School details and logo saved')
            ->pause(600)
            ->screenshot('logo-saved');

        // The sidebar mark is the logo now, not the fallback letter.
        $inSidebar = $browser->script(
            "return document.querySelector('aside img[alt]') !== null;"
        )[0];

        expect($inSidebar)->toBeTrue();
    });

    expect(School::query()->first()->logo_path)->toEndWith('.webp');

    // The sign-in screen is a guest page, so the logo has to be readable
    // without a session - that is why its route sits outside the auth group.
    $this->browse(function (Browser $browser) {
        $browser->driver->manage()->deleteAllCookies();

        $browser->resize(1440, 1000)
            ->visit('/login')
            ->waitForText('Sign in')
            ->pause(500)
            ->screenshot('logo-signin');

        $status = $browser->script(
            "const i = document.querySelector('aside img'); return i ? (i.complete && i.naturalWidth > 0) : false;"
        )[0];

        expect($status)->toBeTrue();
    });

    clearLogo();
});
