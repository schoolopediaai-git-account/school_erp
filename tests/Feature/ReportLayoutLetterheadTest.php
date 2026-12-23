<?php

use App\Livewire\Exams\ExamReports;
use App\Livewire\Exams\ReportLayouts;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\ReportLayout;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\ReportLayoutPrinter;
use App\Services\ReportLayoutService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| The school's letterhead (Settings -> School details, "Print header") on a
| report card printed from a report layout (owner, 2026-11-21: "Haan, khali
| jagah mein"): in the space the layout keeps blank at the top of page 1 -
| 35 mm on the built-in Classes IX - XII sample - unless the tick is off, the
| layout keeps no space, or no letterhead is uploaded.
*/

afterEach(function () {
    File::deleteDirectory($this->diskRoot);
    Letterhead::forget();
});

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-30 10:00'));
    $this->diskRoot = storage_path('framework/testing/disks/layout-letterhead-'.uniqid());
    Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->diskRoot]));
    Letterhead::forget();

    $this->school = School::create(['name' => 'Letterhead Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    $structure = app(AcademicStructureService::class);
    $this->eleven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'XI', 'name' => 'Class XI', 'sequence' => 140]);
    $this->science = Section::create(['school_id' => $this->school->id, 'name' => 'Science']);
    $structure->assignSection($this->eleven, $this->science);
    $english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY', 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $structure->assignSubject($this->eleven, $english);

    $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Yoshita', 'last_name' => 'Khatri']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => AcademicSession::query()->value('id'), 'student_id' => $this->student->id,
        'school_class_id' => $this->eleven->id, 'section_id' => $this->science->id, 'roll_no' => 4, 'status' => 'ACTIVE',
    ]);

    $exams = app(ExamService::class);
    $this->exam = $exams->saveExam([
        'name' => 'Half Yearly Examination', 'kind' => 'TERM', 'term' => 1,
        'starts_on' => '2026-09-10', 'ends_on' => '2026-09-15', 'classes' => [$this->eleven->id],
    ]);
    app(MarkDistributionService::class)->save($this->exam, [$this->eleven->id], [
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');
    $exams->savePaper($this->exam, $this->eleven, $english, ['marks' => []]);

    $this->layouts = app(ReportLayoutService::class);

    // The built-in Classes IX - XII sample: the top 35 mm left for the letterhead.
    $this->senior = $this->layouts->installSample('senior', [$this->eleven->id], $this->admin);

    // A wide letterhead, 6 : 1.
    $this->upload = function (): void {
        $img = imagecreatetruecolor(1800, 300);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagepng($img);
        Storage::disk('local')->put('school/letterhead.png', (string) ob_get_clean());
        $this->school->forceFill(['print_header_disk' => 'local', 'print_header_path' => 'school/letterhead.png'])->save();
        app(SchoolContext::class)->forget();
        Letterhead::forget();
    };

    $this->url = fn (array $extra = []) => route('exams.reports.card', [
        'exams' => [$this->exam->id], 'class' => $this->eleven->id, 'section' => $this->science->id, 'student' => $this->student->id,
    ] + $extra + ['pdf' => 1]);

    // The letterhead of each page of the first card, as the view gets it.
    $this->letterheads = fn (string $url) => collect($this->get($url.'&html=1')->assertOk()->viewData('cards')[0]['pages'])->pluck('letterhead')->all();
});

it('gives a layout from the IX - XII sample 35 mm of space for the letterhead, ticked', function () {
    expect($this->senior->letterheadRoomMm())->toBe(35.0)
        ->and($this->senior->print_letterhead)->toBeTrue()
        ->and($this->senior->sample_key)->toBe('senior');

    // A layout of the school's own keeps no space unless it is given some.
    $own = $this->layouts->create(['name' => 'Our card', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => []], $this->admin);
    expect($own->letterheadRoomMm())->toBe(0.0);
});

it('prints the uploaded letterhead in the space at the top when ticked - fitted, centred, shape kept', function () {
    ($this->upload)();

    [$first] = ($this->letterheads)(($this->url)(['letterhead' => 1]));

    expect($first)->not->toBeNull()
        ->and($first['src'])->toStartWith('data:image/png;base64,');

    // Inside the 35 mm space and the 10 mm side margins of A4.
    expect($first['top'])->toBeGreaterThanOrEqual(0)
        ->and($first['top'] + $first['height'])->toBeLessThanOrEqual(35.0)
        ->and($first['left'])->toBeGreaterThanOrEqual(10.0)
        ->and($first['left'] + $first['width'])->toBeLessThanOrEqual(200.0)
        // 6 : 1 kept, and centred across the page.
        ->and(round($first['width'] / $first['height'], 1))->toBe(6.0)
        ->and(round($first['left'] + $first['width'] / 2, 1))->toBe(105.0);

    $html = $this->get(($this->url)(['letterhead' => 1, 'html' => 1]))->assertOk()->getContent();
    expect($html)->toContain('data-letterhead')
        ->toMatch('/<img class="photo" data-letterhead src="data:image\/png;base64,[^"]+" alt="" style="left: [\d.]+mm; top: [\d.]+mm;/');

    // And the PDF itself is made.
    $this->get(($this->url)(['letterhead' => 1]))->assertOk()->assertHeader('Content-Type', 'application/pdf');

    // Not given: the layout's own tick (on).
    expect(($this->letterheads)(($this->url)())[0])->not->toBeNull();
});

it('prints no letterhead when the tick is off, the school has none, or the layout keeps no space', function () {
    // No letterhead uploaded: the space stays empty.
    expect(($this->letterheads)(($this->url)(['letterhead' => 1]))[0])->toBeNull();
    expect($this->get(($this->url)(['letterhead' => 1, 'html' => 1]))->getContent())->not->toContain('data-letterhead');

    ($this->upload)();

    // Tick off (pre-printed letterhead paper).
    expect(($this->letterheads)(($this->url)(['letterhead' => 0]))[0])->toBeNull();
    expect($this->get(($this->url)(['letterhead' => 0, 'html' => 1]))->getContent())->not->toContain('data-letterhead');

    // The layout's own default off.
    $this->layouts->update($this->senior, ['print_letterhead' => false], $this->admin);
    expect(($this->letterheads)(($this->url)())[0])->toBeNull();

    // No space at the top: nothing, tick or not.
    $this->layouts->update($this->senior->fresh(), ['letterhead_mm' => 0, 'print_letterhead' => true], $this->admin);
    expect(($this->letterheads)(($this->url)(['letterhead' => 1]))[0])->toBeNull();

    // A bad value for the tick is refused in plain words.
    $this->get(($this->url)(['letterhead' => 'yes']))->assertStatus(422)->assertSee('letterhead is 0 or 1');
});

it('prints the letterhead on page 1 only, and on previews too', function () {
    ($this->upload)();

    $layout = $this->layouts->create(['name' => 'Two pages', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => [], 'letterhead_mm' => '40'], $this->admin);
    $layout = $this->layouts->addPage($layout, UploadedFile::fake()->image('p1.png', 1240, 1754), $this->admin);
    $layout = $this->layouts->addPage($layout, UploadedFile::fake()->image('p2.png', 1240, 1754), $this->admin);

    $cards = app(ReportLayoutPrinter::class)->cards($layout, ['exams' => [], 'students' => []], [['display_name' => 'X']], ['letterhead' => true]);
    expect($cards[0]['pages'][0]['letterhead'])->not->toBeNull()
        ->and($cards[0]['pages'][1]['letterhead'])->toBeNull();

    // A 40 mm space holds a taller image than 35 mm.
    expect($cards[0]['pages'][0]['letterhead']['height'])->toBeGreaterThan(25.0);

    $preview = $this->get(route('exams.report.layouts.preview', $layout->id).'?html=1')->assertOk()->getContent();
    expect($preview)->toContain('data-letterhead');
    expect($this->get(route('exams.report.layouts.preview', $layout->id).'?html=1&letterhead=0')->getContent())->not->toContain('data-letterhead');

    // The built-in sample's preview, before it is installed.
    expect($this->get(route('exams.report.layouts.sample-preview', 'senior').'?html=1')->assertOk()->getContent())->toContain('data-letterhead');
    // Every sample is ready to print as it is (owner, 2026-12-04): the pre-primary card keeps room at its
    // top too, and the folded I - VIII card has the letterhead in a box on its front cover.
    expect($this->get(route('exams.report.layouts.sample-preview', 'pre-primary').'?html=1')->assertOk()->getContent())->toContain('data-letterhead');
    expect($this->get(route('exams.report.layouts.sample-preview', 'primary-middle').'?html=1')->assertOk()->getContent())
        ->toMatch('/<img class="photo" data-key="card.letterhead" src="data:image\/png;base64,/');
});

it('prints the school name and address where the letterhead goes when none is uploaded', function () {
    $this->school->forceFill(['address' => '12 Station Road', 'phone' => '0744 222333'])->save();
    app(SchoolContext::class)->forget();

    // The room at the top of the IX - XII card.
    $html = $this->get(($this->url)(['letterhead' => 1, 'html' => 1]))->assertOk()->getContent();
    expect($html)->toContain('data-heading')->toContain($this->school->name)->toContain('12 Station Road')
        ->not->toContain('data-letterhead');

    // The letterhead box on the I - VIII front cover.
    $preview = $this->get(route('exams.report.layouts.sample-preview', 'primary-middle').'?html=1')->assertOk()->getContent();
    expect($preview)->toContain('data-heading')->toContain($this->school->name)->not->toContain('data-key="card.letterhead"');

    // Tick off (pre-printed letterhead paper): nothing at the top.
    expect($this->get(($this->url)(['letterhead' => 0, 'html' => 1]))->getContent())->not->toContain('data-heading');
});

it('sets the space and the tick on the layout’s details, and refuses a space that is too big', function () {
    Livewire::test(ReportLayouts::class)
        ->call('editDetails', $this->senior->id)
        ->assertSet('form.letterhead_mm', '35')
        ->assertSet('form.print_letterhead', true)
        ->assertSee('Space for the letterhead at the top (mm)')
        ->assertSee('No letterhead uploaded yet')
        ->set('form.letterhead_mm', '120')
        ->call('saveDetails')
        ->assertHasErrors('form.letterhead_mm')
        ->set('form.letterhead_mm', 'abc')
        ->call('saveDetails')
        ->assertHasErrors('form.letterhead_mm')
        ->set('form.letterhead_mm', '30.5')
        ->set('form.print_letterhead', false)
        ->call('saveDetails')
        ->assertHasNoErrors();

    $fresh = ReportLayout::find($this->senior->id);
    expect($fresh->letterheadRoomMm())->toBe(30.5)
        ->and($fresh->print_letterhead)->toBeFalse();
});

it('shows the letterhead tick on Exam reports only for a layout with space, and sends it with the print', function () {
    $screen = fn () => Livewire::withQueryParams(['exams' => [$this->exam->id], 'class' => $this->eleven->id, 'section' => $this->science->id])
        ->test(ExamReports::class, ['page' => 'cards']);

    // No letterhead uploaded: said plainly, no tick.
    $screen()->assertSee('none is uploaded yet')->assertDontSee('Print the school letterhead at the top');

    ($this->upload)();

    $screen()->assertSee('Print the school letterhead at the top')
        ->assertSet('letterhead', true)
        ->set('letterhead', false)
        ->assertSeeHtml('letterhead=0');

    // A layout with no space: no tick at all.
    $this->layouts->update($this->senior, ['letterhead_mm' => 0], $this->admin);
    $screen()->assertDontSee('Print the school letterhead at the top')->assertDontSee('none is uploaded yet');
});
