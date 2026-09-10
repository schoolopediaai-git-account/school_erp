<?php

use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\AcademicStructureService;
use Laravel\Dusk\Browser;

/*
| Subjects at 360 / 768 / 1280 (ADR-018). Runs against the development
| database, so it puts back anything it changes.
*/

it('shows the subject master at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach ([[360, 900, 'phone'], [768, 1000, 'tablet'], [1280, 1000, 'desktop']] as [$w, $h, $name]) {
            loggedIn($browser->resizeViewport($w, $h))
                ->visit('/settings/subjects')
                ->waitForText('What the school teaches')
                ->waitFor('tbody tr')
                ->pause(500)
                ->screenshot("subjects-{$name}");

            $overflow = $browser->script(
                'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
            )[0];

            expect($overflow)->toBeLessThanOrEqual(1);
        }
    });
});

it('says which subjects are theory, practical or graded', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1100))
            ->visit('/settings/subjects')
            ->waitForText('Science')
            ->pause(400);

        $row = fn (string $name) => "return Array.from(document.querySelectorAll('tbody tr'))"
            .".find(r => r.innerText.includes('{$name}')).innerText;";

        // Science is examined both ways; PE only in the lab; Art is graded.
        expect($browser->script($row('Science'))[0])->toContain('THEORY')->toContain('PRACTICAL')
            ->and($browser->script($row('Physical Education'))[0])->toContain('PRACTICAL')
            ->and($browser->script($row('Art Education'))[0])->toContain('GRADED');

        // And the marks are readable without opening anything.
        expect($browser->script($row('Science'))[0])->toContain('80 + 20');
    });
});

it('refuses a pass mark nobody could reach', function () {
    $this->browse(function (Browser $browser) {
        loggedIn($browser->resizeViewport(1280, 1200))
            ->visit('/settings/subjects')
            ->waitForText('Science')
            ->pressLabel('Add subject')
            ->waitForLabel('Marks and passing')
            ->type('form.name', 'Test subject')
            ->type('form.code', 'TESTX')
            ->type('form.theory_max', '50')
            ->type('form.theory_pass', '80')
            ->pressLabel('Add subject')
            ->waitForText('Theory pass marks cannot be more than the theory maximum')
            ->screenshot('subjects-validation');
    });

    expect(Subject::where('code', 'TESTX')->exists())->toBeFalse();
});

it('gives one class its own marks for a subject', function () {
    $science = Subject::where('code', 'SCI')->firstOrFail();
    $class = SchoolClass::query()->ordered()->firstOrFail();

    $this->browse(function (Browser $browser) use ($science, $class) {
        loggedIn($browser->resizeViewport(1280, 1200))
            ->visit("/settings/subjects?subject={$science->id}")
            ->waitForText('Classes that run Science')
            ->pause(600);

        // Scroll the panel into frame, so the screenshot is of the thing the
        // test is about.
        $browser->script("document.querySelector('section h3').scrollIntoView({block: 'start'});");
        $browser->pause(400)->screenshot('subjects-classes');

        // The class already carries its own numbers from the seeder, so the
        // row says so rather than repeating the subject's.
        $row = $browser->script(
            "return Array.from(document.querySelectorAll('li'))"
            .".find(l => l.innerText.includes('{$class->name}')).innerText;"
        )[0];

        // "Own marks" is sentence case here, not a t-overline label.
        expect($row)->toContain('100')->toContain('Own marks');
    });
});

it('lets a class fall back to the subject default', function () {
    $science = Subject::where('code', 'SCI')->firstOrFail();
    $class = SchoolClass::query()->ordered()->firstOrFail();

    $before = $class->subjects()->where('subjects.id', $science->id)->first()?->pivot->theory_max;

    $this->browse(function (Browser $browser) use ($science, $class) {
        loggedIn($browser->resizeViewport(1280, 1200))
            ->visit("/settings/subjects?subject={$science->id}")
            ->waitForText('Classes that run Science')
            ->pause(600);

        $browser->script(
            "const li = Array.from(document.querySelectorAll('li'))"
            .".find(l => l.innerText.includes('{$class->name}'));"
            .'li.scrollIntoView({block: "center"});'
            .'Array.from(li.querySelectorAll("button")).find(b => b.innerText.trim().toUpperCase() === "USE DEFAULT").click();'
        );

        $browser->waitForText('back on the subject')->pause(500);
    });

    // Back on the subject's own 80 + 20.
    expect($class->fresh()->subjects()->where('subjects.id', $science->id)->first()->pivot->theory_max)->toBeNull();

    // Put the seeded override back.
    app(AcademicStructureService::class)->setClassSubjectScheme(
        $class,
        $science,
        ['theory_max' => $before, 'theory_pass' => 33, 'practical_max' => 0, 'practical_pass' => 0],
    );
});
