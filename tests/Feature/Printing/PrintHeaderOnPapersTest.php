<?php

use App\Models\AcademicSession;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\Lookup;
use App\Models\Student;
use App\Services\Accounts\AccountCompanyService;
use App\Support\Context\AccountsContext;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SetsUpAccounts;

/*
| The print header a school uploads on Settings → School details is the top
| of every PDF it downloads - the fee receipt, reports, Accounts and store
| papers - in place of the header made from its name and address. A company
| with its own letterhead (multi-company plan §5.2) still prints its own.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    Storage::fake('local');
    $img = imagecreatetruecolor(2000, 300);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 120, 60));
    ob_start();
    imagepng($img);
    Storage::disk('local')->put('school/print-header.png', (string) ob_get_clean());
    $this->school->forceFill(['print_header_disk' => 'local', 'print_header_path' => 'school/print-header.png'])->save();
    Letterhead::forget();

    $rbse = (int) Lookup::query()->where('school_id', 0)->where('type', 'board')->where('code', 'STATE')->value('id');
    $this->companyB = $this->makeCompany([
        'name' => 'Sophia RBSE School', 'short_name' => 'RB', 'own_letterhead' => true,
        'address' => '12 Station Road, Ajmer', 'phone' => '9876543210', 'registration_no' => 'RJ/123',
    ]);
    app(AccountCompanyService::class)->assignBoards($this->companyB, [$rbse]);
    app(AccountsContext::class)->forget();

    $this->rbseKid = Student::factory()->create(['school_id' => $this->school->id, 'board_id' => $rbse, 'category_code' => 'GEN', 'first_name' => 'Meera']);
    $this->otherKid = Student::factory()->create(['school_id' => $this->school->id, 'board_id' => null, 'category_code' => 'GEN', 'first_name' => 'Kabir']);

    $this->receiptFor = function (Student $student, string $no, int $lines = 4): FeeReceipt {
        $receipt = FeeReceipt::query()->create([
            'school_id' => $this->school->id,
            'academic_session_id' => AcademicSession::query()->value('id'),
            'student_id' => $student->id,
            'receipt_no' => $no,
            'receipt_date' => '2026-10-02',
            'mode_id' => Lookup::query()->where('type', 'payment_mode')->where('code', 'CASH')->value('id'),
            'total_amount' => (string) (1500 * $lines),
            'status' => 'ISSUED',
        ]);
        foreach (range(1, $lines) as $seq) {
            FeeReceiptLine::query()->create([
                'fee_receipt_id' => $receipt->id, 'head_name' => 'Tuition fee', 'instalment_seq' => $seq,
                'due_date' => '2026-04-10', 'principal_amount' => '1500.00', 'fine_amount' => '0.00',
            ]);
        }

        return $receipt->fresh(['lines', 'student', 'mode', 'bank', 'depositAccount']);
    };

    $this->receiptData = function (FeeReceipt $receipt): array {
        $heading = Letterhead::forFeeReceipt($this->school, (int) $receipt->id, (int) $receipt->student_id);

        return [
            'receipt' => $receipt, 'school' => $this->school, 'concession' => null,
            'letterhead' => $heading['lines'], 'letterheadName' => $heading['name'],
            'letterheadLogo' => $heading['logo'], 'letterheadImage' => $heading['image'],
        ];
    };
});

it('prints the school’s print header on both copies of a fee receipt, still one A4 sheet, nothing under 15px', function () {
    $receipt = ($this->receiptFor)($this->otherKid, '2026-27/00001');
    $data = ($this->receiptData)($receipt);

    expect($data['letterheadImage'])->toStartWith('data:image/png;base64,');

    $html = view('pdf.fee-receipt', $data)->render();
    preg_match_all('/font-size:\s*([\d.]+)px/', $html, $sizes);

    expect(substr_count($html, 'class="print-header-image"'))->toBe(2)
        ->and($html)->toContain('src="data:image/png;base64,')
        ->and($html)->not->toContain('<div class="name">')
        ->and(min(array_map('floatval', $sizes[1])))->toBeGreaterThanOrEqual(15.0);

    // Two copies with four fee lines and the header still fit on one page.
    $pdf = Pdf::loadView('pdf.fee-receipt', $data)->setPaper('a4');
    $pdf->output();
    expect($pdf->getDomPDF()->getCanvas()->get_page_count())->toBe(1);

    // So do they with a concession and an advance held as well, and with the
    // school's name and address in place of the image.
    $receipt->advance_amount = 1000;
    $more = ['concession' => ['total' => 500, 'parts' => ['Sibling concession 500.00']]] + $data;
    foreach ([$more, ['letterheadImage' => null] + $more] as $full) {
        $pdf = Pdf::loadView('pdf.fee-receipt', $full)->setPaper('a4');
        $pdf->output();
        expect($pdf->getDomPDF()->getCanvas()->get_page_count())->toBe(1);
    }

    // The real route sends the image too.
    $response = $this->get(route('fees.receipt', $receipt))->assertOk()->assertHeader('content-type', 'application/pdf');
    expect((string) $response->getContent())->toContain('/Subtype /Image');
});

it('prints the company’s own letterhead, not the school’s image, when the company has one', function () {
    $receipt = ($this->receiptFor)($this->rbseKid, '2026-27/00002', 1);
    $data = ($this->receiptData)($receipt);

    expect($data['letterheadImage'])->toBeNull();

    $html = view('pdf.fee-receipt', $data)->render();
    expect($html)->toContain('<div class="name">Sophia RBSE School</div>')
        ->and($html)->not->toContain('data:image/png;base64,');

    // The open company's voucher: its own heading; the school's company: the image.
    $voucher = $this->inCompany($this->companyB, fn () => $this->posting->expense($this->ledger('water')->id, '500', $this->ledger('cash')->id, '2026-09-10'));
    $own = $this->inCompany($this->companyB, fn () => view('pdf.accounts.voucher', [
        'voucher' => $voucher->load(['lines.ledger']), 'school' => $this->school, 'letterhead' => [],
    ])->render());
    expect($own)->toContain('Sophia RBSE School')->toContain('Reg. no. RJ/123')->not->toContain('data:image/png;base64,');
});

it('prints the image on an Accounts voucher of the school’s own company', function () {
    $voucher = $this->posting->expense($this->ledger('electricity')->id, '1234.50', $this->ledger('cash')->id, '2026-10-02', 'September bill');
    app(AccountsContext::class)->forget();

    $html = view('pdf.accounts.voucher', ['voucher' => $voucher->load('lines.ledger'), 'school' => $this->school, 'letterhead' => []])->render();

    expect($html)->toContain('class="print-header-image"')->toContain('src="data:image/png;base64,')
        ->not->toContain('<div class="name">Test School</div>')
        ->toContain('Payment Voucher');
});

it('prints the image on a report (visitor register) and the made header without one', function () {
    $data = fn () => [
        'school' => $this->school, 'letterhead' => Letterhead::lines($this->school),
        'letterheadImage' => Letterhead::for($this->school)['image'],
        'day' => CarbonImmutable::parse('2026-10-02'), 'rows' => collect(), 'purpose' => fn ($v) => '', 'people' => 0,
    ];

    $html = view('pdf.visitor-register', $data())->render();
    expect($html)->toContain('src="data:image/png;base64,')->not->toContain('<div class="name">Test School</div>');

    $this->school->forceFill(['print_header_path' => null])->save();
    Letterhead::forget();

    $html = view('pdf.visitor-register', $data())->render();
    expect($html)->toContain('<div class="name">Test School</div>')->not->toContain('data:image/png;base64,');
});

it('keeps a wide header full width and a tall one under its height, never stretched', function () {
    $wide = Letterhead::for($this->school)['image'];
    expect(Letterhead::ratio($wide))->toEqualWithDelta(0.15, 0.001);

    // A report or admit card: always 60% of the page's width, whatever the image.
    expect(view('pdf.partials.header-image', ['image' => $wide, 'width' => 190, 'max' => 26])->render())->toContain('width: 60%; height: auto;')
        ->not->toContain('height: 26mm;');

    // A receipt or slip (fit): 190mm × 0.15 = 28.5mm is over its 26mm, so it is held at 26mm tall.
    expect(view('pdf.partials.header-image', ['image' => $wide, 'width' => 190, 'max' => 26, 'fit' => true])->render())->toContain('height: 26mm;')
        ->and(view('pdf.partials.header-image', ['image' => $wide, 'width' => 190, 'max' => 30, 'fit' => true])->render())->toContain('width: 100%;')
        ->and(Letterhead::ratio('not an image'))->toBeNull();
});
