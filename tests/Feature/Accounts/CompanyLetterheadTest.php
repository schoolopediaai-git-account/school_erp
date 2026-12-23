<?php

use App\Models\AcademicSession;
use App\Models\FeeReceipt;
use App\Models\Lookup;
use App\Models\Student;
use App\Services\Accounts\AccountCompanyService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\AccountsContext;
use App\Support\Printing\Letterhead;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| The letterhead per company (multi-company plan §5.2): a money paper
| prints the heading of the company whose books it belongs to - its own
| letterhead when it has one, the school's otherwise.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    app(RoleAbilities::class)->forget();

    $board = fn (string $code) => (int) Lookup::query()->where('school_id', 0)->where('type', 'board')->where('code', $code)->value('id');
    $this->rbse = $board('STATE');

    $this->companyB = $this->makeCompany([
        'name' => 'Sophia RBSE School', 'short_name' => 'RB', 'own_letterhead' => true,
        'address' => '12 Station Road, Ajmer', 'phone' => '9876543210', 'registration_no' => 'RJ/123',
        'pan' => 'ABCDE1234F', 'reg_80g' => '80G/77',
    ]);
    app(AccountCompanyService::class)->assignBoards($this->companyB, [$this->rbse]);
    app(AccountsContext::class)->forget();

    $this->rbseKid = Student::factory()->create(['school_id' => $this->school->id, 'board_id' => $this->rbse, 'category_code' => 'GEN', 'first_name' => 'Meera']);
    $this->otherKid = Student::factory()->create(['school_id' => $this->school->id, 'board_id' => null, 'category_code' => 'GEN', 'first_name' => 'Kabir']);

    $this->receiptFor = fn (Student $student, string $no) => FeeReceipt::query()->create([
        'school_id' => $this->school->id,
        'academic_session_id' => AcademicSession::query()->value('id'),
        'student_id' => $student->id,
        'receipt_no' => $no,
        'receipt_date' => '2026-10-02',
        'mode_id' => Lookup::query()->where('type', 'payment_mode')->where('code', 'CASH')->value('id'),
        'total_amount' => '1500.00',
        'status' => 'ISSUED',
    ]);
});

it('prints an RBSE student’s fee receipt on company B’s own letterhead, and others on the school’s', function () {
    $receipt = ($this->receiptFor)($this->rbseKid, '2026-27/00001');
    $heading = Letterhead::forFeeReceipt($this->school, $receipt->id, $this->rbseKid->id);

    expect($heading['name'])->toBe('Sophia RBSE School')
        ->and($heading['lines'])->toContain('12 Station Road, Ajmer')
        ->and(implode(' ', $heading['lines']))->toContain('9876543210')->toContain('Reg. no. RJ/123')
        // PAN and 80G belong on a donation receipt only.
        ->and(implode(' ', $heading['lines']))->not->toContain('ABCDE1234F');

    $html = view('pdf.fee-receipt', [
        'receipt' => $receipt->fresh(['lines', 'student', 'mode', 'bank', 'depositAccount']),
        'school' => $this->school,
        'letterhead' => $heading['lines'],
        'letterheadName' => $heading['name'],
        'letterheadLogo' => $heading['logo'],
        'concession' => null,
        'dues' => null,
    ])->render();
    expect($html)->toContain('Sophia RBSE School')->not->toContain('<div class="name">Test School</div>');

    // The real route still answers with the PDF.
    $this->get(route('fees.receipt', $receipt))->assertOk()->assertHeader('content-type', 'application/pdf');

    $other = ($this->receiptFor)($this->otherKid, '2026-27/00002');
    expect(Letterhead::forFeeReceipt($this->school, $other->id, $this->otherKid->id)['name'])->toBe('Test School');
});

it('falls back to the school’s letterhead when the company has none of its own', function () {
    $this->companyB->update(['own_letterhead' => false]);

    expect(Letterhead::forStudent($this->school, $this->rbseKid->id))
        ->toBe(['name' => 'Test School', 'lines' => Letterhead::lines($this->school), 'logo' => null, 'image' => null]);
});

it('prints PAN, 12A and 80G on the open company’s donation receipt heading', function () {
    $heading = $this->inCompany($this->companyB, fn () => Letterhead::forOpenCompany($this->school, true));

    expect($heading['name'])->toBe('Sophia RBSE School')
        ->and(implode(' ', $heading['lines']))->toContain('PAN ABCDE1234F')->toContain('80G 80G/77');

    expect(Letterhead::forOpenCompany($this->school)['name'])->toBe('Test School');
});

it('answers the voucher print of company B with a PDF for its user', function () {
    $this->admin->forceFill(['account_company_id' => $this->companyB->id])->save();
    $voucher = $this->inCompany($this->companyB, fn () => $this->posting->expense($this->ledger('water')->id, '500', $this->ledger('cash')->id, '2026-09-10'));
    app(AccountsContext::class)->forget();

    $this->get(route('accounts.voucher.print', $voucher))->assertOk()->assertHeader('content-type', 'application/pdf');

    // What the PDF is made from: the voucher view, on company B's heading.
    $html = $this->inCompany($this->companyB, fn () => view('pdf.accounts.voucher', [
        'voucher' => $voucher->load(['lines.ledger', 'creator:id,name', 'approver:id,name', 'party', 'reverses', 'reversal']),
        'school' => $this->school,
        'letterhead' => [],
    ])->render());
    expect($html)->toContain('Sophia RBSE School')->toContain('Reg. no. RJ/123');
});
