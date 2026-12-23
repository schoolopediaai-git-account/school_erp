<?php

use App\Models\User;
use App\Support\Printing\PrintablePdf;
use App\Support\Printing\PrintLook;
use Barryvdh\DomPDF\Facade\Pdf;

/*
| Every report opens first as a printable page: paper, orientation and
| margins picked there, then Print or Download PDF (owner, 2026-12-04).
*/

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->report = fn () => Pdf::loadHTML('<!DOCTYPE html><html><head><title>Marks</title></head><body><p>Class VI marks</p></body></html>')
        ->setPaper('a4', 'landscape');
});

it('binds the printable wrapper to every Pdf::loadView', function () {
    expect(($this->report)())->toBeInstanceOf(PrintablePdf::class);
});

it('opens a report as a printable page, not a PDF', function () {
    $url = ($this->report)()->printLater('class-vi-marks.pdf');

    $html = $this->get($url)->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();

    expect($html)->toContain('Class VI marks')
        ->toContain('id="pv-bar"')
        ->toContain('class-vi-marks')
        // The report's own paper picked to start with.
        ->toContain('<option value="a4" data-w="210" data-h="297" selected')
        ->toContain('<option value="landscape" selected')
        ->toContain('size: 297mm 210mm;')
        ->toContain('window.print()')
        // Close goes back to the page it was opened from (owner, 2026-12-22).
        ->toContain('id="pv-close"')->toContain('>Close</button>')->toContain('history.back()')
        // The bar is not printed.
        ->toContain('@media print { .pv-bar { display: none !important; } .pv-screen-only { display: none !important; }');
});

it('takes the paper, orientation and margins from the address', function () {
    $url = ($this->report)()->printLater('marks.pdf');

    $html = $this->get($url.'?paper=a3&orientation=portrait&margin=wide')->assertOk()->getContent();

    expect($html)->toContain('size: 297mm 420mm; margin: 20mm;')
        ->toContain('<option value="a3" data-w="297" data-h="420" selected')
        ->toContain('<option value="portrait" selected');
});

it('builds the PDF on the paper picked', function () {
    $url = ($this->report)()->printLater('marks.pdf');

    $landscape = $this->get($url.'?pdf=1')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
    expect($landscape)->toStartWith('%PDF')->toMatch('/MediaBox \[0(\.0+)? 0(\.0+)? 841\.8[89]\d* 595\.2[78]\d*\]/');

    $a3 = $this->get($url.'?pdf=1&paper=a3&orientation=portrait&margin=narrow')->assertOk()->getContent();
    expect($a3)->toMatch('/MediaBox \[0(\.0+)? 0(\.0+)? 841\.8[89]\d* 1190\.5[45]\d*\]/');
});

it('keeps a report for the person who asked only', function () {
    $url = ($this->report)()->printLater('marks.pdf');

    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    $this->get(route('print-view', str_repeat('a', 40)))->assertNotFound();
});

it('ignores a paper or orientation it does not know', function () {
    $html = $this->get(($this->report)()->printLater('marks.pdf').'?paper=b9&orientation=sideways&margin=huge')->assertOk()->getContent();

    expect($html)->toContain('size: 297mm 210mm;')->not->toContain('margin: huge');
});

it('gives the page tables as Excel when the report has no file of its own', function () {
    $url = Pdf::loadHTML('<html><head></head><body><div>Session : 2026-27</div><table><tr><th>Name</th><th colspan="2">Term 1</th></tr><tr><td>Aarav</td><td>18</td><td>AB</td></tr></table></body></html>')
        ->setPaper('a4')->printLater('marks.pdf');

    $response = $this->get($url.'?excel=1')->assertOk();
    $file = tempnam(sys_get_temp_dir(), 'pv').'.xlsx';
    file_put_contents($file, $response->streamedContent());
    $rows = collect(App\Support\Imports\Sheet::rows($file))->map(fn ($r) => array_values(array_filter($r, fn ($c) => $c !== '' && $c !== null)))->filter()->values()->all();
    @unlink($file);

    expect($response->headers->get('content-disposition'))->toContain('marks.xlsx')
        ->and($rows)->toBe([['Session : 2026-27'], ['Name', 'Term 1'], ['Aarav', 18, 'AB']]);
});

it('puts pictures named by their server path into the page, and zooms on screen only', function () {
    $png = tempnam(sys_get_temp_dir(), 'pv').'.png';
    imagepng(imagecreatetruecolor(4, 4), $png);

    $html = $this->get(Pdf::loadHTML('<html><head></head><body><img src="'.$png.'"><img src="'.$png.'"><img src="/etc/not-there.png"></body></html>')
        ->setPaper('a4')->printLater('cards.pdf'))->assertOk()->getContent();
    @unlink($png);

    // Each picture once, as a data URI, set on every <img> that names it; the path never reaches the browser.
    expect(substr_count($html, 'data-pv-src="'))->toBe(2)
        ->and(substr_count($html, 'data:image/png;base64,'))->toBe(1)
        ->and($html)->not->toContain($png)
        ->toContain('src="/etc/not-there.png"')
        ->toContain('id="pv-zoom"')
        ->toContain("'@media screen { body { zoom: '")
        ->toContain(".pv-bar { zoom: '");
});

it('prints in the ERP two fonts, Noto Sans and Poppins, embedded as subsets', function () {
    $pdf = Pdf::loadHTML('<html><head><style>body { font-family: "Noto Sans", sans-serif; } h1 { font-family: Poppins; }</style></head>'
        .'<body><h1>Report card</h1><p>Fee paid ₹ 1,200 <b>in full</b></p></body></html>')->setPaper('a4')->output();

    preg_match_all('#/BaseFont /[A-Z]{6}\+([A-Za-z-]+)#', $pdf, $m);

    // Subsets (a six-letter tag before the name): only the letters used, so a page stays small.
    expect(array_values(array_unique($m[1])))->toEqualCanonicalizing(['Poppins-SemiBold', 'NotoSans-Regular', 'NotoSans-Bold'])
        ->and(strlen($pdf))->toBeLessThan(60_000);
});

it('offers each section bigger, smaller or bold, with table lines, taken from the address', function () {
    $url = ($this->report)()->printLater('class-vi-marks-2026-12-01.pdf');
    $look = json_encode(['Subjects' => ['size' => 1.5, 'bold' => true], 'Title' => ['size' => -2]]);

    $html = $this->get($url.'?look='.urlencode($look).'&lines=2')->assertOk()->getContent();

    expect($html)->toContain('id="pv-sections"')->toContain('id="pv-save"')
        ->not->toContain('id="pv-font"')->not->toContain('id="pv-sizes"')
        ->toContain('look = {"Subjects":{"size":1.5,"bold":true},"Title":{"size":-2,"bold":false}}')
        ->toContain('<option value="2" selected')
        // Saved under the report's name, without its dates.
        ->toContain('"kept:class-vi-marks"');

    // Nonsense and a line width not offered: the report as designed.
    expect($this->get($url.'?look=not-json&lines=9')->getContent())
        ->toContain('look = {}')->toContain('<option value="" selected');
});

it('keeps a look within bounds and drops sections left as designed', function () {
    expect(PrintLook::clean(['A' => ['size' => 99], 'B' => ['size' => 0.3], 'C' => ['size' => 0, 'bold' => false], str_repeat('x', 61) => ['size' => 1]]))
        ->toBe(['A' => ['size' => 20.0, 'bold' => false], 'B' => ['size' => 0.5, 'bold' => false]]);
});

it('finds a section by its name, else by the kind of text', function () {
    $dom = new DOMDocument;
    $dom->loadHTML('<body><div data-pv-section="Subjects"><table><tr><td><b id="a">x</b></td></tr></table></div><table><tr><th id="b">h</th><td id="c">t</td></tr></table><h2 id="d">H</h2><p id="e">p</p></body>');

    expect(PrintLook::sectionOf($dom->getElementById('a')))->toBe('Subjects')
        ->and(PrintLook::sectionOf($dom->getElementById('b')))->toBe(PrintLook::TABLE_HEADINGS)
        ->and(PrintLook::sectionOf($dom->getElementById('c')))->toBe(PrintLook::TABLE_TEXT)
        ->and(PrintLook::sectionOf($dom->getElementById('d')))->toBe(PrintLook::HEADINGS)
        ->and(PrintLook::sectionOf($dom->getElementById('e')))->toBe(PrintLook::OTHER);
});

it('writes each changed section its own size plus the change, and bold, for the PDF', function () {
    $html = '<html><head><style>.a { font-size: 10pt; } .b { font-size: 8pt; }</style></head><body>'
        .'<div data-pv-section="Subjects"><p class="a">one</p><p class="b">two</p></div><p class="a">other</p></body></html>';

    $out = PrintLook::apply($html, ['Subjects' => ['size' => 2.0, 'bold' => true]], app('dompdf.wrapper')->getDomPDF()->getOptions());

    expect($out)->toContain('class="a" style="font-size: 12pt !important;font-weight: bold !important;"')
        ->toContain('class="b" style="font-size: 10pt !important;font-weight: bold !important;"')
        // Outside the section: untouched.
        ->toContain('<p class="a">other</p>')
        ->and(PrintLook::apply($html, [], app('dompdf.wrapper')->getDomPDF()->getOptions()))->toBe($html);
});

it('builds the PDF with the sections and line width picked', function () {
    $url = ($this->report)()->printLater('marks.pdf');

    $this->get($url.'?pdf=1&look='.urlencode('{"Other text":{"size":2,"bold":true}}').'&lines=1.5')
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('saves a report\'s settings for the school, and everyone opening it starts from them', function () {
    $this->withoutMiddleware(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    // The first school is the one in context (SchoolContext).
    App\Models\School::query()->exists() || App\Models\School::create(['name' => 'Print Test School', 'board_code' => 'CBSE']);
    app(App\Support\Context\SchoolContext::class)->forget();

    $this->postJson(route('print-settings.store'), [
        'report_key' => 'kept:class-vi-marks', 'paper' => 'a3', 'orientation' => 'portrait', 'margin' => 'wide', 'lines' => '2',
        'look' => ['Other text' => ['size' => 1.5, 'bold' => true], 'Nothing' => ['size' => 0]],
    ])->assertOk()->assertJson(['saved' => true]);

    $saved = App\Models\PrintSetting::query()->where('report_key', 'kept:class-vi-marks')->sole();
    expect($saved->settings['look'])->toBe(['Other text' => ['size' => 1.5, 'bold' => true]])
        ->and($saved->saved_by)->toBe($this->user->id);

    $url = ($this->report)()->printLater('class-vi-marks-2026-12-02.pdf');
    expect($this->get($url)->assertOk()->getContent())
        ->toContain('size: 297mm 420mm; margin: 20mm;')
        ->toContain('look = {"Other text":{"size":1.5,"bold":true}}')
        ->toContain('<option value="2" selected')
        ->toContain('These are the settings saved for this report.');

    // What the address sends wins over the saved settings.
    expect($this->get($url.'?paper=a4&look=%7B%7D')->getContent())->toContain('size: 210mm 297mm;')->toContain('look = {}');

    // Nonsense is refused.
    $this->postJson(route('print-settings.store'), ['report_key' => 'x', 'paper' => 'b9'])->assertUnprocessable();
});
