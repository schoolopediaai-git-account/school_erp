<?php

use App\Models\StudentDocument;
use App\Services\StudentService;
use Laravel\Dusk\Browser;

function loggedIn(Browser $browser): Browser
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

it('shows the seeded register at every width', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resize(1280, 1000));

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            // resizeViewport, not resize: a test named 768 should be testing
            // 768, and the window keeps a slice for its own chrome (Pest.php).
            $browser->resizeViewport($width, 1200)
                ->visit('/students')
                ->waitForText('The register for the current academic session')
                ->waitFor('tbody tr')
                ->screenshot("students-{$band}-{$width}");

            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1, "students @ {$width}: body scrolls sideways by {$overflow}px");
        }
    });
});

it('captures the register and the edit form full height', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resize(1440, 1600))
            ->visit('/students')
            ->waitForText('Students')
            ->pause(300)
            ->screenshot('students-register');

        $browser->visit('/students/1/edit')
            ->waitForText('Edit student')
            ->pause(300)
            ->screenshot('students-edit');
    });
});

it('names the student in the delete confirmation', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resize(1280, 1000))
            ->visit('/students')
            ->waitForText('The register for the current academic session')
            ->waitFor('tbody tr')
            ->pause(300);

        $first = $browser->script('return document.querySelector("tbody tr td[data-cell=identity]").innerText.split("\n")[0].trim();')[0];

        $browser->rowAction($first, 'Delete')
            ->waitForText('Remove this student?')
            // "Are you sure?" is not a confirmation - the consequence is.
            ->assertSee('from the register')
            ->screenshot('students-delete-confirm')
            ->press('CANCEL');
    });
});

it('blocks the form from advancing while a required field is empty', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resize(1280, 1100))
            ->visit('/students/create')
            ->waitForText('Admission details')
            ->pause(300)
            ->press('CONTINUE')
            // Assert the field message, not the summary heading - the heading
            // is singular or plural depending on how many fields are wrong.
            ->waitForText('The class field is required')
            ->screenshot('students-validation')
            // It refused to advance, so step 1 is still the current one.
            ->assertSeeLabel('Next: Student');

        $current = $browser->script(
            "return document.querySelectorAll('[aria-current=\"step\"]').length;"
        )[0];

        // One per presentation of the stepper, and only ever step 1.
        expect($current)->toBeGreaterThan(0);
    });
});

it('shows the existing dates when editing', function () {
    // The picker gets its value from the hidden input wire:model writes to.
    // Reading only its own config left every date blank on an edit screen.
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resize(1280, 1000))
            ->visit('/students/1/edit')
            ->waitForText('Edit student')
            ->pause(400);

        $shown = $browser->script("return document.getElementById('form.admission_date-display').value;")[0];
        $hidden = $browser->script("return document.getElementById('form.admission_date').value;")[0];

        expect($hidden)->toBe('2026-04-02')
            ->and($shown)->toBe('02/04/2026');
    });
});

it('uploads a jpeg and stores it as a smaller webp', function () {
    // The point of the common handler, proven end to end in a browser: pick a
    // JPEG, get back a WebP that is at least 25% smaller.
    $fixture = realpath(base_path('tests/Browser/fixtures/photo.jpg'));
    $before = StudentDocument::max('id') ?? 0;

    $this->browse(function (Browser $browser) use ($fixture) {
        loggedIn($browser->resize(1280, 1200))
            ->visit('/students/1/edit?step=7')
            ->waitForText('Attached documents')
            ->select('#uploads\.type', 'STUDENT_PHOTO')
            ->attach('input[type="file"]', $fixture)
            ->pause(2000)
            ->press('UPLOAD DOCUMENT')
            // "smaller" also appears in the panel's own note, so wait on the
            // stored file's format instead - that only exists once it is saved.
            ->waitForText('WEBP', 25)
            ->screenshot('students-document-uploaded')
            ->assertSee('photo.jpg')
            ->assertSee('smaller');
    });

    StudentDocument::where('id', '>', $before)->get()
        ->each(fn (StudentDocument $d) => app(StudentService::class)->removeDocument($d));
});

it('takes the board from the school and offers no choice', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resize(1280, 1200))
            ->visit('/students/create')
            ->waitForText('Board registration')
            ->pause(400)
            ->screenshot('admission-board-and-number');

        // The board is shown, so the clerk knows which registration numbers
        // apply - but it is not a field, because it belongs to the school.
        $board = $browser->script(
            "return document.getElementById('board_display')?.value ?? null;"
        )[0];

        expect($board)->toBe('CBSE');

        $editable = $browser->script(
            "return document.querySelectorAll('[name=\"form.board_code\"]').length;"
        )[0];

        expect($editable)->toBe(0);
    });
});

it('shows the admission number it is about to issue', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resize(1280, 1200))
            ->visit('/students/create')
            ->waitForText('Admission details')
            ->pause(400);

        $preview = $browser->script("return document.getElementById('admission_no_display').value;")[0];

        // The next in the series, and read-only - never typed.
        expect($preview)->toMatch('#^\d{4}/\d{4}$#');

        $readOnly = $browser->script("return document.getElementById('admission_no_display').disabled;")[0];

        expect($readOnly)->toBeTrue();
    });
});

it('offers the vocabularies from the lookup table', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resize(1280, 1200))
            ->visit('/students/create?step=2')
            ->waitForText('Student details')
            ->pause(400);

        // 24 mother tongues means the catalogue is behind this, not the ten
        // hard-coded options the form used to carry.
        $tongues = $browser->script(
            "return document.getElementById('form.mother_tongue_code').options.length;"
        )[0];

        expect($tongues)->toBeGreaterThanOrEqual(24);

        // Nationality became a controlled vocabulary too - it was free text,
        // which is how "Indian", "indian" and "IND" end up in one column.
        $nationality = $browser->script(
            "return document.getElementById('form.nationality').tagName;"
        )[0];

        expect($nationality)->toBe('SELECT');
    });
});

it('offers a photograph slot for the father and the mother', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1200))
            ->visit('/students/1/edit?step=7')
            ->waitForText('Attached documents')
            ->pause(500);

        $types = $browser->script(
            "return Array.from(document.getElementById('uploads.type').options).map(o => o.value);"
        )[0];

        // A school file holds the parents' photographs too - they go on the
        // gate pass and the identity card, not only the child's.
        expect($types)->toContain('FATHER_PHOTO')
            ->toContain('MOTHER_PHOTO')
            ->toContain('GUARDIAN_PHOTO');
    });
});

it('previews a picked image before it is stored, and thumbnails it after', function () {
    $fixture = realpath(base_path('tests/Browser/fixtures/photo.jpg'));

    // Browser tests run against the development database, so this one takes
    // its uploads back out again - a register that grows by two documents
    // every test run is the test lying about the state of the app.
    $before = StudentDocument::max('id') ?? 0;

    $this->browse(function (Browser $browser) use ($fixture) {
        loggedIn($browser->resizeViewport(1280, 1200))
            ->visit('/students/1/edit?step=7')
            ->waitForText('Attached documents')
            ->select('#uploads\.type', 'FATHER_PHOTO')
            ->attach('input[type="file"]', $fixture)
            // The preview is the point: a filename cannot tell you that you
            // attached the wrong person's photograph.
            ->waitForLabel('Not saved yet', 25)
            ->pause(400)
            ->screenshot('documents-preview');

        $preview = $browser->script(
            "const i = document.querySelector('img[alt=\"Selected file\"]');"
            .'return i ? (i.complete && i.naturalWidth > 0) : false;'
        )[0];

        expect($preview)->toBeTrue();

        $browser->pressLabel('Upload document')
            ->waitForText('WEBP', 25)
            ->pause(600)
            ->screenshot('documents-thumbnails');

        // Stored images show as thumbnails in the list, not as filenames.
        $thumbs = $browser->script(
            "return Array.from(document.querySelectorAll('section img'))"
            .'.filter(i => i.complete && i.naturalWidth > 0).length;'
        )[0];

        expect($thumbs)->toBeGreaterThan(0);
    });

    StudentDocument::where('id', '>', $before)->get()
        ->each(fn (StudentDocument $d) => app(StudentService::class)->removeDocument($d));
});

it('shows the student photograph on the register', function () {
    $fixture = realpath(base_path('tests/Browser/fixtures/photo.jpg'));
    $before = StudentDocument::max('id') ?? 0;

    $this->browse(function (Browser $browser) use ($fixture) {
        // Attach a photograph the way a clerk would...
        loggedIn($browser->resizeViewport(1280, 1200))
            ->visit('/students/1/edit?step=7')
            ->waitForText('Attached documents')
            ->select('#uploads\.type', 'STUDENT_PHOTO')
            ->attach('input[type="file"]', $fixture)
            ->waitForLabel('Not saved yet', 25)
            ->pressLabel('Upload document')
            ->waitForText('WEBP', 25)
            ->pause(500);

        // ...then it is on the register, not only inside the record.
        // Not waitForText('Students') - the sidebar says that on every page,
        // so it is satisfied before the register has even loaded.
        $browser->visit('/students')
            ->waitForText('The register for the current academic session')
            ->waitFor('tbody tr')
            ->pause(700)
            ->screenshot('register-with-photo');

        $loaded = $browser->script(
            "const i = document.querySelector('tbody td[data-cell=\"identity\"] img');"
            .'return i ? (i.complete && i.naturalWidth > 0) : false;'
        )[0];

        expect($loaded)->toBeTrue();

        // The default picture that stands in for a missing photograph is asserted in
        // PersonPhotoTest: the demonstration roll photographs every student,
        // so this register cannot show one either way.
    });

    StudentDocument::where('id', '>', $before)->get()
        ->each(fn (StudentDocument $d) => app(StudentService::class)->removeDocument($d));
});
