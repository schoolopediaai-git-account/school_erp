<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\ReportCardDesigns;
use App\Models\AcademicSession;
use App\Models\ReportCardTemplate;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\ReportCardTemplateService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use App\Support\Printing\ReportCardLayout;
use App\Support\Printing\ReportCardSample;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Report card designs (M12-06, F-06).
|
| A design is the blocks a card prints, in order, each with its settings, and
| the page around them. The cards here are the made-up sample card, so what
| is tested is the design and the printing, not the result engine.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'principal_name' => 'Dr. Meera Rao']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    Letterhead::forget();

    $this->designs = app(ReportCardTemplateService::class);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

/** The sample card printed in a design, as the HTML the PDF is drawn from. */
function cardHtml(array $design): string
{
    $card = ReportCardSample::card(School::first(), '2026-27');

    return view('pdf.report-card', [
        'cards' => [$card],
        'design' => $design,
        'letterhead' => Letterhead::for($card['school']),
    ])->render();
}

/** Where each of these first appears in the HTML, so an order can be checked. */
function positions(string $html, array $needles): array
{
    return array_map(fn ($n) => mb_strpos($html, $n), $needles);
}

// --------------------------------------------------------------- the layout

it('keeps a design to the blocks and settings the renderer knows', function () {
    $design = ReportCardLayout::normalise([
        ['type' => 'summary', 'on' => true, 'items' => ['percent', 'bogus', 'percent']],
        ['type' => 'nonsense', 'on' => true],
        ['type' => 'summary', 'on' => false],
        ['type' => 'signatures', 'on' => true, 'slots' => [
            ['label' => 'Class teacher', 'image' => '../../.env'],
            ['label' => 'Exam controller'], ['label' => 'Principal'], ['label' => 'Manager'], ['label' => 'Fifth'],
        ]],
    ], ['accent' => 'red; background: url(x)', 'font' => 'huge', 'paper' => 'a4', 'orientation' => 'landscape']);

    $types = collect($design['layout'])->pluck('type')->all();

    // Every block once, the ones it named first and in its order, the rest off.
    expect($types)->toHaveCount(count(ReportCardLayout::BLOCKS))
        ->and(array_slice($types, 0, 2))->toBe(['summary', 'signatures'])
        ->and(collect($design['layout'])->firstWhere('type', 'marks')['on'])->toBeFalse();

    $summary = collect($design['layout'])->firstWhere('type', 'summary');
    expect($summary['items'])->toBe(['percent']);

    // Four people at most, and never a path that was typed in.
    $slots = collect($design['layout'])->firstWhere('type', 'signatures')['slots'];
    expect($slots)->toHaveCount(4)->and($slots[0]['image'])->toBeNull();

    expect($design['settings'])->toBe([
        'accent' => ReportCardLayout::DEFAULT_ACCENT, 'font' => 'normal', 'paper' => 'a4', 'orientation' => 'landscape', 'watermark' => '',
    ]);
});

it('prints the built-in design in the order the card always had', function () {
    $html = cardHtml($this->designs->design(null));

    // Heading, student, marks, co-scholastic, summary, remark, signatures, note.
    $order = positions($html, [
        'Term 1 Report Card', 'Aarav Sharma', 'Periodic Test 1', 'Art Education', 'Percentage', 'Class teacher’s remark', 'Dr. Meera Rao', 'valid with the school’s seal',
    ]);

    expect($order)->not->toContain(false)
        ->and($order)->toBe(collect($order)->sort()->values()->all());
});

it('prints what the design says, in its order, and leaves out what is off', function () {
    $layout = ReportCardLayout::default()['layout'];
    $by = fn (string $type) => array_search($type, array_column($layout, 'type'), true);

    $layout[$by('title')]['text'] = 'Progress Report';
    $layout[$by('student')]['fields'] = ['name', 'house'];
    $layout[$by('marks')]['columns'] = ['grade', 'result'];
    $layout[$by('coscholastic')]['on'] = false;
    $layout[$by('summary')]['items'] = ['percent', 'section_rank'];
    $layout[$by('signatures')]['slots'] = [
        ['label' => 'Class teacher', 'name' => '', 'principal' => false],
        ['label' => 'Exam controller', 'name' => 'S. Iyer', 'principal' => false],
        ['label' => 'Principal', 'name' => '', 'principal' => true],
    ];
    $layout[$by('note')]['text'] = 'Parents: sign and return by Monday.';

    // The summary goes above the marks.
    $summary = $layout[$by('summary')];
    array_splice($layout, $by('summary'), 1);
    array_splice($layout, $by('marks'), 0, [$summary]);

    $template = $this->designs->save([
        'name' => 'Middle school',
        'layout' => $layout,
        'settings' => ['accent' => '#1f4e8c', 'font' => 'large', 'paper' => 'a4', 'orientation' => 'landscape', 'watermark' => 'ORIGINAL'],
    ]);

    $design = $this->designs->design($template);
    $html = cardHtml($design);

    expect($html)->toContain('Progress Report')
        ->toContain('House')->toContain('Tagore')
        ->not->toContain('Admission no.')
        ->not->toContain('Art Education')       // co-scholastic is off
        ->not->toContain('Periodic Test 1')      // no exam columns
        ->toContain('Section rank')
        ->toContain('Exam controller — S. Iyer')
        ->toContain('Principal — Dr. Meera Rao')
        ->toContain('Parents: sign and return by Monday.')
        ->toContain('ORIGINAL')
        ->toContain('#1f4e8c');

    [$summaryAt, $marksAt] = positions($html, ['Section rank', 'English']);
    expect($summaryAt)->toBeLessThan($marksAt);

    // The page is the design's.
    $pdf = $this->designs->pdf([ReportCardSample::card($this->school, '2026-27')], $design);
    expect($pdf->getDomPDF()->getPaperOrientation())->toBe('landscape');
});

// ------------------------------------------------------------ the designs

it('names designs, makes the first the default, and moves the default on', function () {
    expect(fn () => $this->designs->save(['name' => '  ']))->toThrow(DomainRefusal::class);

    $first = $this->designs->save(['name' => 'Primary']);
    $second = $this->designs->save(['name' => 'Board classes']);

    expect($first->is_default)->toBeTrue()->and($second->is_default)->toBeFalse();
    expect(fn () => $this->designs->save(['name' => 'Primary']))->toThrow(DomainRefusal::class);

    $this->designs->makeDefault($second);
    expect($first->fresh()->is_default)->toBeFalse()->and($second->fresh()->is_default)->toBeTrue();

    // A result in the removed default prints in the next one.
    $setup = ResultSetup::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'name' => 'Annual', 'report_card_template_id' => $second->id]);
    $this->designs->delete($second);

    expect($setup->fresh()->report_card_template_id)->toBeNull()
        ->and($first->fresh()->is_default)->toBeTrue()
        ->and($this->designs->designFor($setup->fresh())['name'])->toBe('Primary');
});

it('finds a result’s design: its own, else the default, else the built-in card', function () {
    $setup = ResultSetup::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'name' => 'Annual']);

    expect($this->designs->designFor($setup)['name'])->toBeNull()
        ->and($this->designs->designFor($setup)['layout'])->toBe(ReportCardLayout::default()['layout']);

    $default = $this->designs->save(['name' => 'Standard']);
    $board = $this->designs->save(['name' => 'Board classes']);

    expect($this->designs->designFor($setup)['name'])->toBe('Standard');

    $setup->update(['report_card_template_id' => $board->id]);
    expect($this->designs->designFor($setup->fresh())['name'])->toBe('Board classes');
});

it('keeps scanned signatures private, per design, and only its own', function () {
    $design = $this->designs->save(['name' => 'Standard']);

    $design = $this->designs->storeSignature($design, 1, UploadedFile::fake()->image('sign.jpg', 1200, 500));
    $path = collect($design->layout)->firstWhere('type', 'signatures')['slots'][1]['image'];

    expect($path)->toStartWith("report-cards/signatures/{$design->id}/")->toEndWith('.png');
    Storage::disk('local')->assertExists($path);
    expect($this->designs->design($design)['signatures'][1])->toStartWith('data:image/png;base64,');

    // Not a picture.
    expect(fn () => $this->designs->storeSignature($design, 0, UploadedFile::fake()->create('sign.pdf', 10, 'application/pdf')))
        ->toThrow(DomainRefusal::class);

    // A copy has its own file; removing the original's leaves the copy's.
    $copy = $this->designs->duplicate($design);
    $copyPath = collect($copy->layout)->firstWhere('type', 'signatures')['slots'][1]['image'];
    expect($copyPath)->not->toBe($path);

    $this->designs->removeSignature($design, 1);
    Storage::disk('local')->assertMissing($path);
    Storage::disk('local')->assertExists($copyPath);

    // Another design's file cannot be claimed by typing its path in.
    $other = $this->designs->save(['name' => 'Other', 'layout' => collect(ReportCardLayout::default()['layout'])
        ->map(fn ($b) => $b['type'] === 'signatures' ? ['slots' => [['label' => 'X', 'image' => $copyPath]]] + $b : $b)->all()]);
    expect(collect($other->layout)->firstWhere('type', 'signatures')['slots'][0]['image'])->toBeNull();
});

// ------------------------------------------------------------ the designer

it('designs on screen, previews what is not saved, and saves it', function () {
    $this->actingAs($this->admin);

    $screen = Livewire::test(ReportCardDesigns::class);

    // The first visit starts the school off with the standard card.
    $template = ReportCardTemplate::query()->sole();
    expect($template->name)->toBe('Standard')->and($template->is_default)->toBeTrue();

    $layout = fn () => collect($screen->get('layout'));
    $at = fn (string $type) => $layout()->search(fn ($b) => $b['type'] === $type);

    $screen->call('move', $at('summary'), 0)
        ->call('toggle', $at('coscholastic'))
        ->call('pick', $at('student'), 'fields', 'house')
        ->set('layout.'.$at('title').'.text', 'Half-yearly progress')
        ->assertSet('dirty', true);

    expect($layout()->first()['type'])->toBe('summary')
        ->and($layout()->firstWhere('type', 'coscholastic')['on'])->toBeFalse()
        ->and($layout()->firstWhere('type', 'student')['fields'])->toContain('house');

    // The preview shows the unsaved design; the saved one is untouched.
    $this->get(route('exams.report-card-designs.preview', ['template' => $template->id, 'draft' => 1]))
        ->assertOk()->assertSee('Half-yearly progress');
    $this->get(route('exams.report-card-designs.preview', ['template' => $template->id]))
        ->assertOk()->assertDontSee('Half-yearly progress');

    $screen->call('save')->assertSet('dirty', false);

    $saved = ReportCardLayout::normalise($template->fresh()->layout, $template->fresh()->settings);
    expect($saved['layout'][0]['type'])->toBe('summary')
        ->and(collect($saved['layout'])->firstWhere('type', 'title')['text'])->toBe('Half-yearly progress');

    $this->get(route('exams.report-card-designs.preview', ['template' => $template->id, 'as' => 'pdf']))
        ->assertOk()->assertHeader('content-type', 'application/pdf');

    // A copy, a new one, and the default moved.
    $screen->call('duplicate');
    $screen->call('create');
    expect(ReportCardTemplate::query()->count())->toBe(3);
});

it('keeps the designer to those who make results', function () {
    $template = $this->designs->save(['name' => 'Standard']);
    $teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);

    $this->actingAs($teacher)->get(route('exams.report-card-designs'))->assertForbidden();
    $this->actingAs($teacher)->get(route('exams.report-card-designs.preview', $template))->assertForbidden();
    $this->actingAs($this->admin)->get(route('exams.report-card-designs'))->assertOk();
});
