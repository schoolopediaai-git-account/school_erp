<?php

use App\Models\Staff;
use App\Models\StaffDocument;
use App\Services\StaffService;
use Laravel\Dusk\Browser;

/*
| The staff module in a real browser, at 360 / 768 / 1280 (ADR-018).
|
| These run against the development database, so anything a test creates it
| takes back out again.
*/

it('shows the directory at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach ([[360, 900, 'phone'], [768, 1000, 'tablet'], [1280, 1000, 'desktop']] as [$w, $h, $name]) {
            loggedIn($browser->resizeViewport($w, $h))
                ->visit('/staff')
                ->waitForText('Everyone on the roll')
                ->waitFor('tbody tr')
                ->pause(500)
                ->screenshot("staff-list-{$name}");

            // The body never scrolls sideways, at any width.
            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1);
        }
    });
});

it('stacks the directory into cards on a phone and pins the name on a tablet', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(360, 900))
            ->visit('/staff')
            ->waitForText('Everyone on the roll')
            ->waitFor('tbody tr')
            ->pause(500);

        $display = $browser->script(
            "return getComputedStyle(document.querySelector('table[data-stack] tbody tr')).display;"
        )[0];

        expect($display)->toBe('flex');

        // Every labelled cell renders its label, so no value sits on the card
        // with nothing saying what it is.
        $labelled = $browser->script(
            "const tds = Array.from(document.querySelectorAll('table[data-stack] tbody td[data-label]'));"
            .'return tds.every(td => getComputedStyle(td, "::before").content.length > 2);'
        )[0];

        expect($labelled)->toBeTrue();

        $browser->resizeViewport(768, 1000)
            ->visit('/staff')
            ->waitForText('Everyone on the roll')
            ->waitFor('tbody tr')
            ->pause(600);

        $before = $browser->script(
            "return document.querySelector('table[data-pin] tbody td[data-cell=\"identity\"]').getBoundingClientRect().left;"
        )[0];

        $browser->script("document.querySelector('table[data-pin]').closest('div').scrollLeft = 400;");
        $browser->pause(400)->screenshot('staff-list-tablet-pinned');

        $after = $browser->script(
            "return document.querySelector('table[data-pin] tbody td[data-cell=\"identity\"]').getBoundingClientRect().left;"
        )[0];

        expect(abs($after - $before))->toBeLessThan(4);
    });
});

it('walks the whole appointment form on a phone', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(360, 900))
            ->visit('/staff/create')
            ->waitForText('Appointment')
            ->pause(500)
            ->screenshot('staff-form-phone');

        // Six steps, all on screen, at a real tap size.
        $fit = $browser->script(
            "const b = Array.from(document.querySelectorAll('nav[aria-label] ol button'))"
            .'.filter(e => e.offsetParent !== null);'
            .'return [b.length, Math.max(...b.map(e => e.getBoundingClientRect().right)) <= window.innerWidth];'
        )[0];

        expect($fit[0])->toBe(6)
            ->and($fit[1])->toBeTrue();

        $browser->assertSeeLabel('Step 1 of 6')
            ->assertSee('Post, department and role');

        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1);
    });
});

it('refuses to move on while a required field is empty', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1100))
            ->visit('/staff/create?step=2')
            ->waitForText('Personal details')
            ->pause(400)
            ->pressLabel('Continue')
            ->waitForText('The first name field is required')
            ->screenshot('staff-validation')
            ->assertSeeLabel('Next: Contact');
    });
});

it('asks for a UDISE number once the disability box is ticked', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1100))
            ->visit('/staff/create?step=2')
            ->waitForText('Statutory flags')
            ->pause(400)
            // A flag with no identifier is a claim nobody can check.
            ->assertDontSee(mb_strtoupper('UDISE number'));

        // The sticky footer sits over the bottom of the form, so scroll the
        // box into the middle before clicking it.
        $browser->script("document.getElementById('form.is_cwsn').scrollIntoView({block: 'center'});");

        $browser->pause(300)
            ->check('#form\.is_cwsn')
            // Field labels are uppercased by .t-overline.
            ->waitForLabel('UDISE number');
    });
});

it('shows the employee code it is about to issue', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1000))
            ->visit('/staff/create')
            ->waitForText('Appointment')
            ->pause(400);

        $code = $browser->script("return document.getElementById('employee_code_display').value;")[0];

        expect($code)->toMatch('#^([A-Z0-9]+-)?MEM-\d{5}$#');

        $readOnly = $browser->script("return document.getElementById('employee_code_display').disabled;")[0];

        expect($readOnly)->toBeTrue();
    });
});

it('asks when a police verification expires, and not for a degree', function () {
    $person = Staff::query()->orderBy('id')->first();

    $this->browse(function (Browser $browser) use ($person) {
        loggedIn($browser->resizeViewport(1280, 1200))
            ->visit("/staff/{$person->id}/edit?step=7")
            ->waitForText('Personal file')
            ->pause(500)
            // A degree does not go stale.
            ->select('#uploads\.type', 'qualification_graduation')
            ->pause(600)
            ->assertDontSee('Valid until')
            // Police verification does, and a reminder cannot exist without
            // the date.
            ->select('#uploads\.type', 'police_verification')
            ->waitForLabel('Valid until')
            ->screenshot('staff-documents');
    });
});

it('uploads a photograph and puts the face on the directory', function () {
    $fixture = realpath(base_path('tests/Browser/fixtures/photo.jpg'));
    $person = Staff::query()->orderBy('id')->first();
    $before = StaffDocument::max('id') ?? 0;

    $this->browse(function (Browser $browser) use ($fixture, $person) {
        loggedIn($browser->resizeViewport(1280, 1200))
            ->visit("/staff/{$person->id}/edit?step=7")
            ->waitForText('Personal file')
            ->select('#uploads\.type', 'staff_photo')
            ->attach('input[type="file"]', $fixture)
            ->waitForLabel('Not saved yet', 25)
            ->pressLabel('Upload document')
            ->waitForText('WEBP', 25)
            ->pause(600);

        $browser->visit('/staff')
            ->waitForText('Everyone on the roll')
            ->waitFor('tbody tr')
            ->pause(700)
            ->screenshot('staff-list-with-photo');

        // Standing rule 6: wherever a person is named, they have a face.
        $loaded = $browser->script(
            "const i = document.querySelector('tbody td[data-cell=\"identity\"] img');"
            .'return i ? (i.complete && i.naturalWidth > 0) : false;'
        )[0];

        expect($loaded)->toBeTrue();
    });

    StaffDocument::where('id', '>', $before)->get()
        ->each(fn (StaffDocument $d) => app(StaffService::class)->removeDocument($d));
});

it('shows the roles master at every width and protects the built-in ones', function () {
    $this->browse(function (Browser $browser) {
        foreach ([[360, 900, 'phone'], [768, 1000, 'tablet'], [1280, 1000, 'desktop']] as [$w, $h, $name]) {
            loggedIn($browser->resizeViewport($w, $h))
                ->visit('/settings/roles')
                ->waitForText('Who someone is in the school')
                ->waitFor('tbody tr')
                ->pause(500)
                ->screenshot("roles-{$name}");

            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1);
        }

        $browser->assertSee('Super admin')
            ->assertSee('Parent / guardian')
            ->assertSeeLabel('Built in');

        // A built-in role offers no Delete: the code branches on it.
        $deletable = $browser->script(
            "return Array.from(document.querySelectorAll('tbody tr'))[0]"
            .'.innerText.toLowerCase().includes("delete");'
        )[0];

        expect($deletable)->toBeFalse();
    });
});
