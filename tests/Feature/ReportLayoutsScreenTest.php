<?php

use App\Livewire\Exams\ReportLayouts;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Lookup;
use App\Models\ReportLayout;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\ExamService;
use App\Services\ReportLayoutService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Examination → Exam reports → Report layouts, the screen. The rules are
| ReportLayoutService's and have their own tests; these are what the screen
| adds: who may open it, the details form (and a class moving between
| layouts), pages handed over from the browser, the designer's save and its
| refusals, installing a sample, and the test print's address.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $class = fn (string $code, int $seq) => SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => 'Class '.$code, 'sequence' => $seq]);
    $this->one = $class('I', 40);
    $this->five = $class('V', 80);
    $this->six = $class('VI', 90);
    $this->nine = $class('IX', 120);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    Lookup::create(['school_id' => $this->school->id, 'type' => 'subject_kind', 'code' => 'LIFE_SKILLS', 'name' => 'Life skills']);
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $this->reader = function (array $abilities) {
        $role = Role::create(['code' => 'reader_'.count($abilities), 'name' => 'Reader', 'scope' => 'staff']);
        foreach ($abilities as $ability) {
            DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now()]);
        }
        $role->forceFill(['abilities_configured_at' => now()])->save();
        app(RoleAbilities::class)->forget();

        return User::factory()->create(['role_id' => $role->id]);
    };

    $this->svc = app(ReportLayoutService::class);
    $this->png = fn () => UploadedFile::fake()->image('page.png', 1240, 1754);

    $this->make = function (string $name, array $classes = [], int $pages = 1) {
        $layout = $this->svc->create(['name' => $name, 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => $classes], $this->admin);

        for ($i = 0; $i < $pages; $i++) {
            $layout = $this->svc->addPage($layout, ($this->png)(), $this->admin);
        }

        return $layout;
    };

    $this->screen = fn (array $query = [], ?User $user = null) => Livewire::actingAs($user ?? $this->admin)->withQueryParams($query)->test(ReportLayouts::class);
});

// ------------------------------------------------------------ who may

it('opens for Edit on exam reports only - the page and the component both refuse the rest', function () {
    $this->actingAs($this->admin)->get(route('exams.report.layouts'))
        ->assertOk()
        ->assertSee('Report layouts')
        ->assertSee('No layout yet, so no report card can print.');

    $reader = ($this->reader)(['exams.reports']);
    $this->actingAs($reader)->get(route('exams.report.layouts'))->assertForbidden();
    ($this->screen)([], $reader)->assertForbidden();
});

// ------------------------------------------------------------ the list and the form

it('makes a layout and opens it in the designer', function () {
    $screen = ($this->screen)()
        ->call('newLayout')
        ->assertSet('formOpen', true)
        ->set('form.name', 'Classes I to V')
        ->set('form.paper', 'A4')
        ->set('form.orientation', 'portrait')
        ->set('form.class_ids', [(string) $this->one->id, (string) $this->five->id])
        ->set('form.print_background', true)
        ->call('saveDetails')
        ->assertHasNoErrors()
        ->assertSet('formOpen', false)
        ->assertDispatched('toast', variant: 'success');

    $layout = ReportLayout::with('classes')->sole();
    expect($layout->name)->toBe('Classes I to V')
        ->and($layout->print_background)->toBeTrue()
        ->and($layout->classes->pluck('id')->sort()->values()->all())->toBe([$this->one->id, $this->five->id]);

    // Straight into the designer - its pages come next.
    $screen->assertSet('layoutId', $layout->id)
        ->assertSee('No pages yet. Upload the card as it is printed')
        ->assertSee('Test print');
    expect($screen->viewData('designer')['paper'])->toBe(['w' => 210.0, 'h' => 297.0]);
});

it('says what is wrong with the details under the box', function () {
    ($this->screen)()->call('newLayout')->set('form.name', '  ')->call('saveDetails')
        ->assertHasErrors('form.name');

    expect(ReportLayout::count())->toBe(0);
});

it('moves a class ticked on another layout, and says so', function () {
    $junior = ($this->make)('Junior', [$this->one->id, $this->five->id]);

    $screen = ($this->screen)()->call('newLayout');
    $screen->assertSee('In “Junior”');

    $screen->set('form.name', 'Middle')->set('form.class_ids', [(string) $this->five->id])
        ->assertSee('Moves here from “Junior”')
        ->call('saveDetails')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'info');

    expect($junior->fresh('classes')->classes->pluck('id')->all())->toBe([$this->one->id])
        ->and($this->svc->layoutFor($this->five)->name)->toBe('Middle');

    // Details of an existing layout come back into the form, and save in place.
    ($this->screen)()->call('editDetails', $junior->id)
        ->assertSet('form.name', 'Junior')
        ->assertSet('form.class_ids', [(string) $this->one->id])
        ->set('form.orientation', 'landscape')
        ->call('saveDetails')
        ->assertHasNoErrors()
        ->assertSet('layoutId', null);

    expect($junior->fresh()->orientation)->toBe('landscape')
        ->and(ReportLayout::count())->toBe(2);
});

it('sets the classes by a From and To range, the ticks in step both ways', function () {
    ($this->make)('Primary card', [$this->six->id]);

    $screen = ($this->screen)()->call('newLayout')
        ->assertSee('From class')->assertSee('To class');

    // From alone: that class. Then To: every class between, in the school's order.
    $screen->set('form.from', (string) $this->one->id)
        ->assertSet('form.class_ids', [(string) $this->one->id])
        ->assertSet('form.to', (string) $this->one->id)
        ->set('form.to', (string) $this->six->id)
        ->assertSet('form.class_ids', [(string) $this->one->id, (string) $this->five->id, (string) $this->six->id]);

    // To is never offered before From.
    $screen->set('form.from', (string) $this->five->id);
    expect(array_keys($screen->viewData('toOptions')))->toBe([$this->five->id, $this->six->id, $this->nine->id]);
    $screen->assertSet('form.class_ids', [(string) $this->five->id, (string) $this->six->id]);

    // From picked after To: To follows it.
    $screen->set('form.from', (string) $this->nine->id)
        ->assertSet('form.to', (string) $this->nine->id)
        ->assertSet('form.class_ids', [(string) $this->nine->id]);

    // Ticking one by one: a run is a range again; a gap is not.
    $screen->set('form.class_ids', [(string) $this->five->id, (string) $this->six->id])
        ->assertSet('form.from', (string) $this->five->id)
        ->assertSet('form.to', (string) $this->six->id)
        // VI is Primary card's: said plainly before saving.
        ->assertSee('Class VI moves from “Primary card”.')
        ->set('form.class_ids', [(string) $this->one->id, (string) $this->six->id])
        ->assertSet('form.from', null)
        ->assertSet('form.to', null)
        ->assertSee('not one run');

    $screen->set('form.name', 'Junior')
        ->set('form.from', (string) $this->one->id)->set('form.to', (string) $this->five->id)
        ->call('saveDetails')
        ->assertHasNoErrors();

    // The list says the range; classes that are not a run stay chips.
    // VI and IX, with VII between them: not a run.
    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 100]);
    ($this->make)('Odd ones', [$this->six->id, $this->nine->id]);

    $list = ($this->screen)();
    $list->assertSee('Class I – Class V')->assertDontSee('Class VI – Class IX');
    expect(substr_count($list->html(), 'data-range'))->toBe(1);
    expect(ReportLayouts::rangeOf([$this->one->id, $this->six->id], [$this->one->id, $this->five->id, $this->six->id, $this->nine->id]))->toBeNull()
        ->and(ReportLayouts::rangeOf([$this->six->id, $this->five->id], [$this->one->id, $this->five->id, $this->six->id, $this->nine->id]))->toBe([$this->five->id, $this->six->id]);

    // Editing a layout opens with its range.
    ($this->screen)()->call('editDetails', ReportLayout::where('name', 'Junior')->value('id'))
        ->assertSet('form.from', (string) $this->one->id)
        ->assertSet('form.to', (string) $this->five->id);
});

it('removes a layout once confirmed, naming the classes left without one', function () {
    $junior = ($this->make)('Junior', [$this->one->id]);

    ($this->screen)()->set('confirmingDelete', $junior->id)
        ->assertSee('Remove “Junior”?')
        ->assertSee('Class I will have no report card to print')
        ->call('delete')
        ->assertDispatched('toast', variant: 'success');

    expect(ReportLayout::count())->toBe(0);
});

// ------------------------------------------------------------ pages

it('adds the pages the browser uploads, and replaces one', function () {
    $layout = ($this->make)('Junior', [], 0);

    $screen = ($this->screen)(['layout' => $layout->id])
        ->set('pageUploads', [($this->png)(), ($this->png)()])
        ->call('addPages')
        ->assertHasNoErrors()
        ->assertDispatched('layout-reloaded');

    $layout->refresh();
    expect($layout->pages)->toHaveCount(2);
    expect($screen->viewData('designer')['pages'])->toHaveCount(2)
        ->and($screen->viewData('designer')['pages'][1]['url'])->toContain('/exams/report/layouts/'.$layout->id.'/page/1');

    $before = $layout->pages[0]['path'];
    $screen->set('pageUploads', [UploadedFile::fake()->image('new.jpg', 1240, 1754)])->call('addPages', 0)->assertHasNoErrors();
    expect($layout->fresh()->pages)->toHaveCount(2)
        ->and($layout->fresh()->pages[0]['path'])->not->toBe($before);

    // The page picture is served to the designer.
    $this->actingAs($this->admin)->get(route('exams.report.layouts.page', ['layout' => $layout->id, 'page' => 0]))
        ->assertOk()->assertHeader('Content-Type', 'image/png');

    // Not a picture: refused, and said.
    $screen->set('pageUploads', [UploadedFile::fake()->create('card.txt', 3, 'text/plain')])->call('addPages')
        ->assertHasErrors('pageUploads')
        ->assertReturned(fn ($message) => str_contains((string) $message, 'PNG or JPG'));
    expect($layout->fresh()->pages)->toHaveCount(2);

    // Reorder and remove; the fields go with their pages.
    $this->svc->saveFields($layout->fresh(), [
        ['key' => 'student.name', 'page' => 1, 'x' => 20, 'y' => 30, 'w' => 80, 'h' => 7, 'size' => 11, 'align' => 'left', 'bold' => false, 'exam' => null, 'options' => []],
    ], $this->admin);
    $screen->call('movePage', 1, 0)->assertDispatched('layout-reloaded');
    expect($layout->fresh()->fields[0]['page'])->toBe(0);

    $screen->call('removePage', 0);
    expect($layout->fresh()->pages)->toHaveCount(1)->and($layout->fresh()->fields)->toBe([]);
});

// ------------------------------------------------------------ fields

it('saves the designer’s whole field list, and hands back a refusal to show', function () {
    $layout = ($this->make)('Senior', [$this->nine->id], 2);

    // What the designer sends: every box, with its options by type.
    $fields = [
        ['id' => 'fname01', 'key' => 'student.name', 'page' => 0, 'x' => 42, 'y' => 61.5, 'w' => 80, 'h' => 7, 'size' => 11, 'align' => 'left', 'bold' => true, 'exam' => null, 'options' => []],
        ['id' => 'fdob001', 'key' => 'student.dob', 'page' => 0, 'x' => 140, 'y' => 61.5, 'w' => 35, 'h' => 7, 'size' => 10, 'align' => 'left', 'bold' => false, 'exam' => null, 'options' => ['format' => 'd/m/Y']],
        ['id' => 'fmarks1', 'key' => 'exam.marks', 'page' => 1, 'x' => 10, 'y' => 40, 'w' => 190, 'h' => 80, 'size' => 9, 'align' => 'center', 'bold' => false, 'exam' => 1, 'options' => ['columns' => ['subject', 'parts', 'total', 'grade'], 'row_height' => 7, 'header' => true]],
        ['id' => 'fmarks2', 'key' => 'exam.marks', 'page' => 1, 'x' => 10, 'y' => 130, 'w' => 190, 'h' => 80, 'size' => 9, 'align' => 'center', 'bold' => false, 'exam' => 2, 'options' => ['columns' => ['subject', 'total'], 'row_height' => 7, 'header' => false]],
        ['id' => 'flife01', 'key' => 'exam.category', 'page' => 1, 'x' => 10, 'y' => 220, 'w' => 90, 'h' => 30, 'size' => 9, 'align' => 'left', 'bold' => false, 'exam' => 1, 'options' => ['columns' => ['subject', 'grade'], 'row_height' => 6, 'header' => true, 'kind' => 'LIFE_SKILLS']],
        ['id' => 'ftext01', 'key' => 'card.text', 'page' => 1, 'x' => 120, 'y' => 270, 'w' => 60, 'h' => 7, 'size' => 10, 'align' => 'right', 'bold' => false, 'exam' => null, 'options' => ['text' => 'Principal']],
    ];

    $screen = ($this->screen)(['layout' => $layout->id])
        ->call('saveFields', $fields)
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success')
        ->assertReturned(fn ($r) => count($r['fields'] ?? []) === 6);

    $saved = $layout->fresh()->fields;
    expect(collect($saved)->pluck('id')->all())->toBe(['fname01', 'fdob001', 'fmarks1', 'fmarks2', 'flife01', 'ftext01'])
        ->and($saved[1]['options'])->toBe(['format' => 'd/m/Y'])
        ->and($saved[3]['exam'])->toBe(2)
        ->and($saved[4]['options']['kind'])->toBe('LIFE_SKILLS');

    // The designer reopens with them.
    expect(($this->screen)(['layout' => $layout->id])->viewData('designer')['fields'])->toHaveCount(6);

    // Off the paper: refused, the reason handed back for the designer to show, nothing changed.
    $bad = $fields;
    $bad[0]['x'] = 190;
    $screen->call('saveFields', $bad)
        ->assertHasErrors('fields')
        ->assertReturned(fn ($r) => str_contains($r['error'] ?? '', 'Student name: it runs off the paper.'));

    // A marks table with no exam slot.
    $bad = $fields;
    $bad[2]['exam'] = null;
    $screen->call('saveFields', $bad)->assertReturned(fn ($r) => str_contains($r['error'] ?? '', 'pick which exam it shows'));

    expect($layout->fresh()->fields[0]['x'])->toEqual(42);
});

it('offers the palette from the catalogue, with categories from the school’s list', function () {
    $palette = ReportLayouts::palette();

    expect($palette['fields'])->toHaveKey('exam.marks')
        ->and($palette['fields']['student.dob']['date'])->toBeTrue()
        ->and($palette['fields']['student.name']['date'])->toBeFalse()
        ->and($palette['fields']['exam.category']['category'])->toBeTrue()
        ->and($palette['categories'])->toHaveKey('LIFE_SKILLS', 'Life skills')
        ->and(array_keys($palette['groups']))->toBe(['student', 'card', 'exam', 'result']);
});

// ------------------------------------------------------------ samples

it('installs a sample for the classes ticked', function () {
    $dir = storage_path('framework/testing/layout-screen-samples');
    @mkdir($dir.'/report-layouts', 0777, true);
    $img = imagecreatetruecolor(210, 297);
    imagepng($img, $dir.'/report-layouts/front.png');
    file_put_contents($dir.'/report-layouts.php', '<?php return '.var_export([
        'tiny' => ['name' => 'Tiny card', 'classes' => ['I', 'V'], 'paper' => 'A4', 'orientation' => 'portrait', 'pages' => ['front.png'], 'fields' => [
            ['key' => 'student.name', 'page' => 0, 'x' => 20, 'y' => 30, 'w' => 80, 'h' => 7, 'size' => 11, 'align' => 'left', 'bold' => true, 'exam' => null, 'options' => []],
        ]],
    ], true).';');
    app()->instance(ReportLayoutService::class, app(ReportLayoutService::class)->samplesFrom($dir.'/report-layouts.php'));

    try {
        $screen = ($this->screen)()
            ->assertSee('Start from a sample')
            ->assertSee('Tiny card')
            ->call('startSample', 'tiny')
            ->assertSet('formSample', 'tiny')
            ->assertSet('form.class_ids', [(string) $this->one->id, (string) $this->five->id])
            ->set('form.class_ids', [(string) $this->one->id])
            ->call('saveDetails')
            ->assertHasNoErrors();

        $layout = ReportLayout::with('classes')->sole();
        expect($layout->sample_key)->toBe('tiny')
            ->and($layout->classes->pluck('id')->all())->toBe([$this->one->id])
            ->and($layout->fields)->toHaveCount(1);
        $screen->assertSet('layoutId', $layout->id);
    } finally {
        @unlink($dir.'/report-layouts/front.png');
        @unlink($dir.'/report-layouts.php');
        @rmdir($dir.'/report-layouts');
        @rmdir($dir);
    }
});

// ------------------------------------------------------------ test print

it('builds a test print for a student of the layout’s class, with the guides and the picture', function () {
    $layout = ($this->make)('Junior', [$this->five->id]);
    $this->five->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aarav', 'last_name' => 'Test']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
        'school_class_id' => $this->five->id, 'section_id' => $this->a->id, 'roll_no' => 1, 'status' => 'ACTIVE',
    ]);
    $exams = app(ExamService::class);
    $hy = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->five->id]]);
    $annual = $exams->saveExam(['name' => 'Annual', 'kind' => 'TERM', 'term' => 2, 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-20', 'classes' => [$this->five->id]]);

    // Its only class and section are picked for the office.
    $screen = ($this->screen)(['layout' => $layout->id])
        ->assertSet('testClassId', $this->five->id)
        ->assertSet('testSectionId', $this->a->id);
    expect($screen->viewData('test')['link'])->toBeNull()
        ->and($screen->viewData('test')['students'])->toBe([$student->id => '1 · Aarav Test']);

    $screen->set('testStudentId', $student->id)
        ->call('setTestExam', 0, $annual->id)
        ->call('setTestExam', 1, $hy->id)
        ->assertSet('testExamIds', [$annual->id, $hy->id]);

    $parts = parse_url($screen->viewData('test')['link']);
    parse_str($parts['query'], $query);
    expect($parts['path'])->toEndWith('/exams/reports/cards')
        ->and($query)->toBe([
            'exams' => [(string) $annual->id, (string) $hy->id], 'class' => (string) $this->five->id, 'section' => (string) $this->a->id,
            'student' => (string) $student->id, 'students' => 'all', 'background' => '1', 'letterhead' => '1', 'guides' => '1',
        ]);

    // The address is one the card printer takes.
    $this->actingAs($this->admin)->get($screen->viewData('test')['link'].'&pdf=1')
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');

    // Clearing Exam 1 moves Exam 2 up.
    $screen->call('setTestExam', 0, '')->assertSet('testExamIds', [$hy->id]);
});
