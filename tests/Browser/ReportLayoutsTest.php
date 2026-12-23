<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ReportLayout;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\ReportLayoutService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Laravel\Dusk\Browser;

/*
| Report layouts in a real browser: the list, the designer - a value dragged
| from the palette onto the page, moved, resized, a property changed, saved
| and still there after a reload - a PDF's pages turned into pictures and
| uploaded, and the page at 1280, 1600, 768 and 360.
|
| NOT on the development database. It saves, so it runs against a throwaway
| one served by its own `php -S`:
|
|   cd public && DB_DATABASE=school_erp_test_lay_screen_dusk APP_URL=http://localhost:8021 \
|       php -S 127.0.0.1:8021 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
|   DB_DATABASE=school_erp_test_lay_screen_dusk APP_URL=http://localhost:8021 vendor/bin/pest tests/Browser/ReportLayoutsTest.php
|
| The fixture builds itself on an empty database (its layouts are rebuilt on
| every run): Classes I and V with a layout of one page, IX with an empty one.
*/

/** @return array{user: int, layout: int, empty: int} */
function reportLayoutsFixture(): array
{
    if (! str_contains((string) config('database.connections.mysql.database'), 'dusk')) {
        throw new RuntimeException('Run this against the throwaway Dusk database, never the development one.');
    }

    if (! School::query()->exists()) {
        $school = School::create(['name' => 'Layouts Test School', 'board_code' => 'CBSE']);
        $session = AcademicSession::create(['school_id' => $school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);
        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();

        $one = SchoolClass::create(['school_id' => $school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 40]);
        $five = SchoolClass::create(['school_id' => $school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 80]);
        SchoolClass::create(['school_id' => $school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 120]);
        $a = Section::create(['school_id' => $school->id, 'name' => 'A']);

        foreach (['Aarav Sharma', 'Bela Verma', 'Chirag Gupta'] as $i => $name) {
            [$first, $last] = explode(' ', $name);
            $student = Student::factory()->create(['school_id' => $school->id, 'first_name' => $first, 'last_name' => $last]);
            Enrollment::create(['school_id' => $school->id, 'academic_session_id' => $session->id, 'student_id' => $student->id,
                'school_class_id' => $five->id, 'section_id' => $a->id, 'roll_no' => $i + 1, 'status' => 'ACTIVE']);
        }

        $exams = app(ExamService::class);
        $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$one->id, $five->id]]);
        $exams->saveExam(['name' => 'Annual', 'kind' => 'TERM', 'term' => 2, 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-20', 'classes' => [$one->id, $five->id]]);

        User::factory()->create(['email' => 'layouts-admin@school.test', 'role_id' => Role::where('code', 'admin')->value('id')]);
    }

    app(SchoolContext::class)->forget();
    $user = User::query()->where('email', 'layouts-admin@school.test')->firstOrFail();
    auth()->setUser($user);
    $svc = app(ReportLayoutService::class);

    // Fresh layouts each run: what the last run saved is not this run's start.
    foreach (ReportLayout::query()->get() as $old) {
        $svc->delete($old);
    }

    $classes = SchoolClass::query()->pluck('id', 'code');
    $layout = $svc->create(['name' => 'Classes I to V', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => [$classes['I'], $classes['V']], 'print_background' => true], $user);
    $layout = $svc->addPage($layout, reportLayoutsCardPage(), $user);
    $empty = $svc->create(['name' => 'Board classes', 'paper' => 'A4', 'orientation' => 'landscape', 'class_ids' => [$classes['IX']]], $user);

    return ['user' => $user->id, 'layout' => $layout->id, 'empty' => $empty->id];
}

/** A blank report card, drawn: a frame, a heading band and ruled boxes - something to place values on. */
function reportLayoutsCardPage(): UploadedFile
{
    $img = imagecreatetruecolor(1240, 1754);
    $white = imagecolorallocate($img, 255, 255, 255);
    $ink = imagecolorallocate($img, 60, 50, 40);
    $band = imagecolorallocate($img, 230, 220, 200);
    imagefill($img, 0, 0, $white);
    imagesetthickness($img, 3);
    imagerectangle($img, 60, 60, 1180, 1694, $ink);
    imagefilledrectangle($img, 62, 62, 1178, 240, $band);
    imagestring($img, 5, 480, 130, 'SAMPLE PUBLIC SCHOOL - REPORT CARD', $ink);
    foreach ([['Name', 320], ['Class', 400], ['Roll no', 480]] as [$label, $y]) {
        imagestring($img, 5, 110, $y, $label, $ink);
        imageline($img, 300, $y + 22, 1100, $y + 22, $ink);
    }
    imagerectangle($img, 110, 600, 1130, 1300, $ink);
    for ($y = 660; $y < 1300; $y += 60) {
        imageline($img, 110, $y, 1130, $y, $ink);
    }

    $path = tempnam(sys_get_temp_dir(), 'card').'.png';
    imagepng($img, $path);

    return new UploadedFile($path, 'card.png', 'image/png', null, true);
}

/** Alpine's designer state, read from the page. */
function designerFields(Browser $browser): array
{
    return $browser->script("return JSON.parse(JSON.stringify(Alpine.\$data(document.querySelector('[data-designer]')).fields));")[0];
}

/** HTML5 drag and drop from the palette - WebDriver cannot, so the events are made here. */
function dropFromPalette(Browser $browser, string $key, int $x, int $y): void
{
    $browser->script(<<<JS
        const item = document.querySelector('[data-palette] [data-field="{$key}"]');
        const page = document.querySelector('[data-page]');
        const rect = page.getBoundingClientRect();
        const dt = new DataTransfer();
        item.dispatchEvent(new DragEvent('dragstart', { bubbles: true, dataTransfer: dt }));
        const at = { bubbles: true, cancelable: true, dataTransfer: dt, clientX: rect.left + {$x}, clientY: rect.top + {$y} };
        page.dispatchEvent(new DragEvent('dragover', at));
        page.dispatchEvent(new DragEvent('drop', at));
    JS);
}

function noSidewaysScroll(Browser $browser): void
{
    expect($browser->script("return document.documentElement.scrollWidth <= window.innerWidth + 1 ? 'ok' : document.documentElement.scrollWidth + '/' + window.innerWidth + ' ' + [...document.querySelectorAll('body *')].filter(e => e.getBoundingClientRect().right > window.innerWidth + 1 && ! e.closest('.overflow-x-auto, .overflow-auto')).slice(0, 6).map(e => e.tagName + '.' + e.className.toString().slice(0, 80)).join(' | ');")[0])->toBe('ok');
}

it('places values by dragging, saves them, and they are there after a reload', function () {
    $f = reportLayoutsFixture();

    $this->browse(function (Browser $browser) use ($f) {
        $browser->loginAs($f['user'])->resizeViewport(1280, 900)
            ->visit('/exams/report/layouts')->waitForText('Classes I to V', 20)->pause(600)
            ->screenshot('report-layouts-list-1280');
        noSidewaysScroll($browser);

        $browser->visit('/exams/report/layouts?layout='.$f['layout'])
            ->waitFor('[data-page] img', 20)
            ->waitUntil("document.querySelector('[data-page] img').complete && document.querySelector('[data-page] img').naturalWidth > 0", 20)
            ->pause(300)
            ->screenshot('report-layouts-designer-empty-1280');

        // A value from the palette dropped on the page lands where it was dropped.
        $scale = $browser->script("return Alpine.\$data(document.querySelector('[data-designer]')).scale;")[0];
        dropFromPalette($browser, 'student.name', (int) round(50 * $scale), (int) round(80 * $scale));
        $browser->waitFor('[data-box="student.name"]', 5);
        $fields = designerFields($browser);
        expect($fields)->toHaveCount(1)
            ->and($fields[0]['key'])->toBe('student.name')
            ->and($fields[0]['x'])->toEqual(50)
            ->and($fields[0]['y'])->toEqual(80)
            ->and($fields[0]['w'])->toEqual(80);
        $browser->assertPresent('[data-properties]');

        // Moved by dragging: 20 mm right, 10 down (snapped to whole mm).
        $browser->dragOffset('[data-box="student.name"]', (int) round(20 * $scale), (int) round(10 * $scale));
        $fields = designerFields($browser);
        expect($fields[0]['x'])->toEqual(70)->and($fields[0]['y'])->toEqual(90);

        // Resized from its corner: 10 mm wider, 3 mm taller.
        $browser->dragOffset('[data-resize]', (int) round(10 * $scale), (int) round(3 * $scale));
        $fields = designerFields($browser);
        expect($fields[0]['w'])->toEqual(90)->and($fields[0]['h'])->toEqual(10);

        // Arrow keys nudge half a millimetre; Shift, five.
        $browser->keys('[data-page]', '{arrow_right}', '{arrow_right}');
        $browser->script("document.querySelector('[data-page]').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', shiftKey: true, bubbles: true }));");
        $fields = designerFields($browser);
        expect($fields[0]['x'])->toEqual(71)->and($fields[0]['y'])->toEqual(95);

        // A property: the text size, typed.
        $browser->clear('#lay-size')->type('#lay-size', '14')->click('#palette-heading');
        expect(designerFields($browser)[0]['size'])->toEqual(14);

        // A marks table for the second exam.
        dropFromPalette($browser, 'exam.marks', (int) round(15 * $scale), (int) round(160 * $scale));
        $browser->waitFor('[data-box="exam.marks"]', 5)
            ->script("[...document.querySelectorAll('[data-properties] button')].find(b => b.innerText.trim().toUpperCase() === 'EXAM 2').click();");
        // The first column three shares wide: the heading on the page follows.
        $browser->script("const w = document.querySelector('[data-properties] [data-width]'); w.value = '3'; w.dispatchEvent(new Event('change', { bubbles: true }));");
        $browser->pause(200)->screenshot('report-layouts-designer-placed-1280');

        $browser->click('[data-save]')
            ->waitUntil("Alpine.\$data(document.querySelector('[data-designer]')).dirty === false", 10)
            ->pause(300);

        $saved = ReportLayout::find($f['layout'])->fields;
        expect($saved)->toHaveCount(2)
            ->and($saved[0])->toMatchArray(['key' => 'student.name', 'x' => 71, 'y' => 95, 'w' => 90, 'h' => 10, 'size' => 14])
            ->and($saved[1])->toMatchArray(['key' => 'exam.marks', 'exam' => 2, 'x' => 15, 'y' => 160])
            ->and($saved[1]['options']['columns'])->toBe(['subject', 'parts', 'total', 'grade'])
            ->and($saved[1]['options']['widths'])->toEqual([3, 1, 1, 1]);

        // After a reload, where they were.
        $browser->refresh()->waitFor('[data-box="exam.marks"]', 20)->pause(300);
        $fields = designerFields($browser);
        expect(collect($fields)->pluck('key')->all())->toBe(['student.name', 'exam.marks'])
            ->and($fields[0]['x'])->toEqual(71)
            ->and($fields[1]['exam'])->toBe(2);
        $browser->click('[data-box="exam.marks"]')->pause(200)->screenshot('report-layouts-designer-table-1280');

        // A refused save shows its reason and keeps the boxes.
        $browser->script("const d = Alpine.\$data(document.querySelector('[data-designer]')); d.fields[0].options = {}; d.fields.push(d.normalise({ key: 'card.text', page: 0, x: 10, y: 10, w: 40, h: 7, options: { text: '' } })); d.touch();");
        $browser->click('[data-save]')->waitFor('[data-designer-error]:not([style*="none"])', 10)
            ->assertSeeIn('[data-designer-error]', 'Your own text: type its text')
            ->screenshot('report-layouts-designer-refused-1280');
        expect(ReportLayout::find($f['layout'])->fields)->toHaveCount(2);

        // Leaving with changes unsaved asks first - in the app's dialog, not
        // the browser's - and saying no stays.
        $browser->script("window.dispatchEvent(new CustomEvent('designer-leave'));");
        $browser->waitFor('[role=alertdialog]', 5)
            ->assertSeeIn('#app-confirm-title', 'Leave this layout without saving your changes?')
            ->click('[data-app-confirm-cancel]')
            ->waitUntilMissing('[role=alertdialog]', 5)
            ->pause(300)->assertPresent('[data-designer]');

        // A wire:navigate away asks the same dialog: Cancel stays, Leave goes.
        $browser->script("Livewire.navigate('/dashboard');");
        $browser->waitFor('[role=alertdialog]', 5)
            ->assertSeeIn('[role=alertdialog]', 'The boxes you moved go back')
            ->screenshot('report-layouts-leave-dialog-1280')
            ->click('[data-app-confirm-cancel]')
            ->waitUntilMissing('[role=alertdialog]', 5)
            ->pause(500)->assertPresent('[data-designer]');
        $browser->script("Livewire.navigate('/dashboard');");
        $browser->waitFor('[role=alertdialog]', 5)
            ->click('[data-app-confirm] .bg-error')
            ->waitUntilMissing('[data-designer]', 15)
            ->assertPathIs('/dashboard');
    });
});

it('turns a PDF into pages, and fits the designer at 1600', function () {
    $f = reportLayoutsFixture();

    $pdf = tempnam(sys_get_temp_dir(), 'card').'.pdf';
    file_put_contents($pdf, Pdf::loadHTML('<div style="border:2px solid #333;height:230mm;padding:10mm;font:20pt serif">Front of the card</div><div style="page-break-before:always;border:2px solid #333;height:230mm;padding:10mm;font:20pt serif">Inside: marks</div>')->setPaper('a4')->output());

    $this->browse(function (Browser $browser) use ($f, $pdf) {
        $browser->loginAs($f['user'])->resizeViewport(1600, 1000)
            ->visit('/exams/report/layouts?layout='.$f['empty'])
            ->waitForText('No pages yet. Upload the card as it is printed', 20)
            ->screenshot('report-layouts-designer-no-pages-1600');

        $browser->attach('[data-designer] input[type=file]', $pdf)
            ->waitUntil("Alpine.\$data(document.querySelector('[data-designer]')).pages.length === 2", 60)
            ->waitUntil("document.querySelector('[data-page] img').complete && document.querySelector('[data-page] img').naturalWidth > 0", 20)
            ->pause(500);

        $layout = ReportLayout::find($f['empty']);
        expect($layout->pages)->toHaveCount(2)
            // 150 dpi, A4 portrait.
            ->and($layout->pages[0]['width_px'])->toBeGreaterThan(1200)->toBeLessThan(1260);

        $browser->screenshot('report-layouts-designer-pdf-1600');
        noSidewaysScroll($browser);

        $browser->click('[role=tablist] [role=tab]:nth-child(2)')->pause(400)->screenshot('report-layouts-designer-pdf-page2-1600');
        $browser->visit('/exams/report/layouts?layout='.$f['layout'])->waitFor('[data-page] img', 20)->pause(600)
            ->screenshot('report-layouts-designer-1600');

        $browser->visit('/exams/report/layouts')->waitForText('Board classes', 20)->pause(600)
            ->screenshot('report-layouts-list-1600');
    });

    @unlink($pdf);
});

it('holds up at 768 and 360: the list, the details, and a note in place of the designer', function () {
    $f = reportLayoutsFixture();

    $this->browse(function (Browser $browser) use ($f) {
        foreach ([[768, 1000], [360, 800]] as [$w, $h]) {
            $browser->loginAs($f['user'])->resizeViewport($w, $h)
                ->visit('/exams/report/layouts')->waitForText('Classes I to V', 20)->pause(500)
                ->screenshot("report-layouts-list-{$w}");
            noSidewaysScroll($browser);

            $browser->visit('/exams/report/layouts?layout='.$f['layout'])
                ->waitForText('Layouts are designed on a larger screen', 20)
                ->assertMissing('[data-designer]')
                ->pause(400)
                ->screenshot("report-layouts-open-{$w}");
            noSidewaysScroll($browser);

            $browser->click('[data-details]')->waitForLabel('Classes that print this card', 10)->pause(500)
                ->screenshot("report-layouts-details-{$w}");
        }
    });
});

it('shows the report cards page with the class’s layout, and the warning for a class without one', function () {
    $f = reportLayoutsFixture();

    // Report cards list only exams with a marks distribution.
    $one = SchoolClass::query()->where('code', 'I')->firstOrFail();
    $five = SchoolClass::query()->where('code', 'V')->firstOrFail();
    $exams = Exam::query()->orderBy('starts_on')->get();
    foreach ($exams as $exam) {
        if (! ExamComponent::query()->where('exam_id', $exam->id)->exists()) {
            app(MarkDistributionService::class)->save($exam, [$one->id, $five->id], [['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '100']], null, '33');
        }
    }
    // Class I left without a layout.
    $user = User::find($f['user']);
    app(ReportLayoutService::class)->update(ReportLayout::findOrFail($f['layout']), ['class_ids' => [$five->id]], $user);
    $a = Section::query()->where('name', 'A')->value('id');

    $this->browse(function (Browser $browser) use ($f, $exams, $one, $five, $a) {
        foreach ([[1280, 900], [360, 800]] as [$w, $h]) {
            $browser->loginAs($f['user'])->resizeViewport($w, $h)
                ->visit('/exams/report/cards?'.http_build_query(['exams' => [$exams[1]->id, $exams[0]->id], 'class' => $five->id, 'section' => $a]))
                ->waitFor('[data-card-layout]', 20)
                ->assertSeeIn('[data-card-layout]', 'Class V prints from the layout “Classes I to V”.')
                ->waitForText('Aarav Sharma', 20)->pause(500)
                ->screenshot("report-cards-page-{$w}");
            $browser->script("document.querySelector('[data-card-layout]').scrollIntoView({ block: 'center' });");
            $browser->pause(300)->screenshot("report-cards-page-layout-note-{$w}");
            noSidewaysScroll($browser);

            expect($browser->attribute('[data-open-report]', 'href'))->toContain('exams%5B0%5D='.$exams[1]->id)->toContain('background=1');
        }

        $browser->resizeViewport(1280, 900)
            ->visit('/exams/report/cards?'.http_build_query(['exams' => [$exams[0]->id], 'class' => $one->id]))
            ->waitFor('[data-no-layout]', 20)
            ->assertSeeIn('[data-no-layout]', 'Class I has no report layout, so its cards cannot print.')
            ->assertSee('Still to pick: a report layout for the class.')
            ->pause(400)
            ->script("document.querySelector('[data-no-layout]').scrollIntoView({ block: 'center' });");
        $browser->pause(300)->screenshot('report-cards-page-no-layout-1280');
    });
});

it('picks a layout’s classes by From and To, and says which class would move', function () {
    $f = reportLayoutsFixture();
    $classes = SchoolClass::query()->pluck('id', 'code');

    $this->browse(function (Browser $browser) use ($f, $classes) {
        $browser->loginAs($f['user'])->resizeViewport(1280, 900)
            ->visit('/exams/report/layouts')->waitForText('Classes I to V', 20)
            // The list says a run of classes as a range.
            ->assertSeeIn('[data-range]', 'Class I – Class V')
            ->click('[data-new-layout]');
        $browser->waitForLabel('Classes that print this card', 10);

        $pick = fn (string $name, int $id) => $browser->script("const s = document.getElementById('{$name}'); s.value = '{$id}'; s.dispatchEvent(new Event('change', { bubbles: true }));");
        $pick('form.from', $classes['V']);
        $browser->waitUntil("document.querySelectorAll('[data-class-tick]:checked').length === 1", 10)->pause(300);

        // To, the way a person picks it: open the list, press the class.
        $browser->click('button[aria-labelledby="form-to-label"]')->pause(200)
            ->script("[...document.querySelectorAll('#form-to-listbox [role=option]')].find(o => o.innerText.trim().startsWith('Class IX')).click();");
        $browser->waitUntil("document.querySelectorAll('[data-class-tick]:checked').length === 2", 10)
            ->waitFor('[data-moving]', 10)
            ->assertSeeIn('[data-moving]', 'Class V moves from “Classes I to V”.')
            ->assertSeeIn('[data-moving]', 'Class IX moves from “Board classes”.')
            ->pause(400)
            ->screenshot('report-layouts-range-1280');

        $ticked = $browser->script("return [...document.querySelectorAll('[data-class-tick]:checked')].map(i => i.value);")[0];
        expect($ticked)->toBe([(string) $classes['V'], (string) $classes['IX']]);
    });
});
