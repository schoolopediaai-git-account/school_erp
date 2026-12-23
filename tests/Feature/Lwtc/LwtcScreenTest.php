<?php

use App\Livewire\Fees\LwtcStudents;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\LwtcReceipt;
use App\Models\LwtcStudent;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\LwtcListQuery;
use App\Services\LwtcService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Fees -> LWTC students (Left Without TC): the list, the due typed by hand,
| money received in parts, the receipts with Cancel, Make active again, and
| the printed receipt. The changes themselves are LwtcService's; this checks
| the screen calls it and guards each button with its own ability.
|
| Class VI with sections A and B. Ravi (VI A) and Meena (VI B) are LWTC; Zoya
| (VI A) is not. Today is 24 Oct 2026, 11:00 IST.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    // IST, the app's timezone (config/app.php).
    $this->travelTo(Carbon::parse('2026-10-24 11:00:00'));
    $this->setUpAccounts();

    $this->session = app(SchoolContext::class)->session();
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    foreach ([$this->a, $this->b] as $section) {
        $this->six->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    $this->student = function (string $name, Section $section, string $admission): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Kumar', 'admission_no' => $admission,
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->six->id,
            'section_id' => $section->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->ravi = ($this->student)('Ravi', $this->a, 'A-101');
    $this->meena = ($this->student)('Meena', $this->b, 'A-102');
    $this->zoya = ($this->student)('Zoya', $this->a, 'A-103');

    $this->service = app(LwtcService::class);
    $this->service->mark([$this->ravi->id, $this->meena->id], '2026-10-20', null, $this->admin->id);
    $this->rowFor = fn (Student $s) => LwtcStudent::query()->where('student_id', $s->id)->firstOrFail();

    /** A staff role holding exactly these abilities. */
    $this->userWith = function (array $abilities): User {
        $role = Role::query()->forceCreate([
            'code' => 'lwtc_test_'.substr(md5(implode(',', $abilities).microtime()), 0, 8), 'name' => 'LWTC test',
            'scope' => 'staff', 'is_system' => false, 'abilities_configured_at' => now(),
        ]);
        foreach ($abilities as $ability) {
            DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now()]);
        }
        app(RoleAbilities::class)->forget();

        return User::factory()->create(['role_id' => $role->id]);
    };
});

// ------------------------------------------------------------------- list

it('lists only LWTC students, with due, received and balance', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);
    $this->service->receive($ravi->fresh(), ['amount' => '2000', 'received_at' => '2026-10-22 10:15', 'mode_code' => 'CASH'], $this->admin->id);

    $this->get(route('fees.lwtc'))->assertOk();

    Livewire::test(LwtcStudents::class)
        ->assertSee('Ravi Kumar')
        ->assertSee('Meena Kumar')
        ->assertDontSee('Zoya Kumar')
        ->assertSeeInOrder(['5,000.00', '2,000.00', '3,000.00'])
        ->assertSee('Part paid')
        ->assertSee('22/10/2026')
        ->assertViewHas('totals', fn (array $t) => $t['students'] === 2 && $t['due'] === 5000.0 && $t['received'] === 2000.0 && $t['balance'] === 3000.0);
});

it('shows the father’s name and mobile, else the mother’s, on screen and in Excel', function () {
    $family = fn (Student $s) => tap(app(StudentService::class)->newFamily($this->school->id), fn ($f) => $s->update(['family_id' => $f->id]));
    $ravis = $family($this->ravi);
    $meenas = $family($this->meena);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $ravis->id, 'relationship' => 'FATHER', 'name' => 'Jai Kumar', 'mobile' => '9785101424']);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $ravis->id, 'relationship' => 'MOTHER', 'name' => 'Sita Kumar', 'mobile' => '9785101425']);
    // No father on record: the mother.
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $meenas->id, 'relationship' => 'MOTHER', 'name' => 'Gita Kumar', 'mobile' => '9785101426']);

    Livewire::test(LwtcStudents::class)
        ->assertSeeText('Father: Jai Kumar')
        ->assertSee('9785101424')
        ->assertDontSee('Sita Kumar')
        ->assertSeeText('Mother: Gita Kumar')
        ->assertSee('9785101426');

    $lines = collect(iterator_to_array(app(LwtcListQuery::class)->lines(['state' => LwtcListQuery::OPEN]), false));
    expect($lines->pluck(3)->filter()->values()->all())->toEqualCanonicalizing(['Father: Jai Kumar · 9785101424', 'Mother: Gita Kumar · 9785101426'])
        ->and(app(LwtcListQuery::class)->headings(['state' => LwtcListQuery::OPEN]))->toContain('Parent');
});

it('leaves cancelled receipts out of received', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);
    $receipt = $this->service->receive($ravi->fresh(), ['amount' => '2000', 'received_at' => '2026-10-22 10:15', 'mode_code' => 'CASH'], $this->admin->id);
    $this->service->cancel($receipt, 'Typed twice', $this->admin->id);

    Livewire::test(LwtcStudents::class)
        ->assertViewHas('totals', fn (array $t) => $t['received'] === 0.0 && $t['balance'] === 5000.0);
});

it('searches by name and admission number, and filters by class and section', function () {
    Livewire::test(LwtcStudents::class)
        ->set('search', 'meen')
        ->assertSee('Meena Kumar')->assertDontSee('Ravi Kumar')
        ->set('search', 'A-101')
        ->assertSee('Ravi Kumar')->assertDontSee('Meena Kumar')
        ->set('search', '')
        ->set('class', $this->six->id)
        ->set('section', $this->b->id)
        ->assertSee('Meena Kumar')->assertDontSee('Ravi Kumar')
        // A new class empties the section.
        ->set('class', $this->seven->id)
        ->assertSet('section', null)
        ->assertSee('No students here');
});

it('sorts by a heading, and the other way on a second press', function () {
    $this->service->setDue(($this->rowFor)($this->meena), '9000', $this->admin->id);
    $this->service->setDue(($this->rowFor)($this->ravi), '1000', $this->admin->id);

    Livewire::test(LwtcStudents::class)
        ->call('sortOn', 'due')
        ->assertSet('dir', 'asc')
        ->assertSeeInOrder(['Ravi Kumar', 'Meena Kumar'])
        ->call('sortOn', 'due')
        ->assertSet('dir', 'desc')
        ->assertSeeInOrder(['Meena Kumar', 'Ravi Kumar'])
        ->call('sortOn', 'name')
        ->assertSeeInOrder(['Meena Kumar', 'Ravi Kumar']);
});

// -------------------------------------------------------------------- due

it('changes the due, and refuses a wrong one on the field', function () {
    $ravi = ($this->rowFor)($this->ravi);

    Livewire::test(LwtcStudents::class)
        ->call('editDue', $ravi->id)
        ->assertSet('dueFor', $ravi->id)
        ->set('dueAmount', '4500')
        ->call('saveDue')
        ->assertHasNoErrors()
        ->assertSet('dueFor', null)
        ->assertDispatched('toast');

    expect((float) $ravi->fresh()->due_amount)->toBe(4500.0);

    Livewire::test(LwtcStudents::class)
        ->call('editDue', $ravi->id)
        ->set('dueAmount', '-5')
        ->call('saveDue')
        ->assertHasErrors('dueAmount')
        ->set('dueAmount', 'abc')
        ->call('saveDue')
        ->assertHasErrors('dueAmount');

    expect((float) $ravi->fresh()->due_amount)->toBe(4500.0);
});

// ---------------------------------------------------------------- receive

it('receives a part payment with the date and time typed', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);

    $test = Livewire::test(LwtcStudents::class)
        ->call('openReceive', $ravi->id)
        // Now, on the school's clock.
        ->assertSet('receivedOn', '2026-10-24')
        ->assertSet('receivedTime', '11:00')
        ->assertSet('modeCode', 'CASH')
        ->assertSee('Receive money from Ravi Kumar')
        ->set('amount', '1500')
        ->set('receivedOn', '2026-10-23')
        ->set('receivedTime', '09:45')
        ->set('note', 'Paid by uncle')
        ->call('saveReceive')
        ->assertHasNoErrors()
        ->assertSet('receiveFor', null)
        ->assertDispatched('toast');

    $receipt = LwtcReceipt::query()->sole();
    expect((float) $receipt->amount)->toBe(1500.0)
        ->and($receipt->received_at->format('Y-m-d H:i'))->toBe('2026-10-23 09:45')
        ->and($receipt->mode_code)->toBe('CASH')
        ->and($receipt->note)->toBe('Paid by uncle')
        ->and($receipt->received_by)->toBe($this->admin->id)
        ->and($ravi->fresh()->balance())->toBe('3500.00');

    $test->assertViewHas('totals', fn (array $t) => $t['received'] === 1500.0);
});

it('refuses more than the balance, and an empty amount, on the field', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '1000', $this->admin->id);

    Livewire::test(LwtcStudents::class)
        ->call('openReceive', $ravi->id)
        ->set('amount', '')
        ->call('saveReceive')
        ->assertHasErrors('amount')
        ->set('amount', '1200')
        ->call('saveReceive')
        ->assertHasErrors('amount')
        ->set('receivedTime', '25:00')
        ->set('amount', '500')
        ->call('saveReceive')
        ->assertHasErrors('receivedTime');

    expect(LwtcReceipt::query()->count())->toBe(0);
});

it('does not let a person without fees.lwtc.collect receive money', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '1000', $this->admin->id);
    $this->actingAs(($this->userWith)(['students.lwtc']));

    Livewire::test(LwtcStudents::class)
        ->assertDontSee('Receive money')
        ->call('openReceive', $ravi->id)
        ->assertSet('receiveFor', null)
        ->assertDispatched('toast')
        // Even with the form forced open from the browser.
        ->set('receiveFor', $ravi->id)
        ->set('amount', '500')
        ->call('saveReceive');

    expect(LwtcReceipt::query()->count())->toBe(0);
});

// ------------------------------------------------------- history / cancel

it('lists every receipt in the history, cancelled ones with who, when and why', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);
    $first = $this->service->receive($ravi->fresh(), ['amount' => '1000', 'received_at' => '2026-10-21 10:00', 'mode_code' => 'CASH'], $this->admin->id);
    $second = $this->service->receive($ravi->fresh(), ['amount' => '700', 'received_at' => '2026-10-22 16:30', 'mode_code' => 'CASH'], $this->admin->id);
    $this->service->cancel($first, 'Wrong student', $this->admin->id);

    Livewire::test(LwtcStudents::class)
        ->call('openHistory', $ravi->id)
        ->assertSet('historyFor', $ravi->id)
        ->assertSee($first->receipt_no)
        ->assertSee($second->receipt_no)
        ->assertSee('22/10/2026 04:30 PM')
        ->assertSee('Wrong student')
        ->assertSee(route('fees.lwtc.receipt', $second));
});

it('cancels a receipt with a reason, and only with fees.receipt.cancel', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);
    $receipt = $this->service->receive($ravi->fresh(), ['amount' => '1000', 'received_at' => '2026-10-21 10:00', 'mode_code' => 'CASH'], $this->admin->id);

    // Without the ability: no button, and the action is refused.
    $this->actingAs(($this->userWith)(['students.lwtc', 'fees.lwtc.collect']));
    Livewire::test(LwtcStudents::class)
        ->call('openHistory', $ravi->id)
        ->assertDontSee('Cancel receipt')
        ->call('askCancel', $receipt->id)
        ->assertSet('cancelReceipt', null)
        ->set('cancelReceipt', $receipt->id)
        ->set('cancelReason', 'Wrong')
        ->call('confirmCancel');
    expect($receipt->fresh()->isCancelled())->toBeFalse();

    // With it: the reason is needed, then it is cancelled.
    $this->actingAs($this->admin);
    Livewire::test(LwtcStudents::class)
        ->call('openHistory', $ravi->id)
        ->assertSee('Cancel receipt')
        ->call('askCancel', $receipt->id)
        ->assertSet('cancelReceipt', $receipt->id)
        ->assertSee('This will cancel a receipt of ₹1,000.00')
        ->call('confirmCancel')
        ->assertHasErrors('cancelReason')
        ->set('cancelReason', 'Typed twice')
        ->call('confirmCancel')
        ->assertHasNoErrors()
        ->assertSet('cancelReceipt', null)
        ->assertDispatched('toast');

    $receipt->refresh();
    expect($receipt->isCancelled())->toBeTrue()
        ->and($receipt->cancel_reason)->toBe('Typed twice')
        ->and($receipt->cancelled_by)->toBe($this->admin->id);
});

// ------------------------------------------------------- make active again

it('makes a student active again, and shows them on the Made active again tab', function () {
    $ravi = ($this->rowFor)($this->ravi);

    Livewire::test(LwtcStudents::class)
        ->call('askReactivate', $ravi->id)
        ->assertSet('reactivateFor', $ravi->id)
        ->assertSee('Make Ravi Kumar active again?')
        ->call('confirmReactivate')
        ->assertSet('reactivateFor', null)
        ->assertDispatched('toast')
        ->assertDontSee('Ravi Kumar')
        ->set('state', 'reactivated')
        ->assertSee('Ravi Kumar')
        ->assertSee('Active again since 24/10/2026');

    expect($ravi->fresh()->isOpen())->toBeFalse();
});

// ------------------------------------------------------------------ access

it('turns away a role without students.lwtc, on the page and the component', function () {
    $this->actingAs(($this->userWith)(['students.view', 'fees.collect']));

    $this->get(route('fees.lwtc'))->assertForbidden();
    Livewire::test(LwtcStudents::class)->assertForbidden();
});

// ----------------------------------------------------------------- receipt

it('prints the class of the receipt’s own session, whatever the top bar shows', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);
    $receipt = $this->service->receive($ravi->fresh(), ['amount' => '500', 'received_at' => '2026-10-22 10:15', 'mode_code' => 'CASH'], $this->admin->id);

    // Next year Ravi is in VII; the top bar is on next year.
    $next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28',
        'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31', 'is_current' => false,
    ]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $next->id,
        'student_id' => $this->ravi->id, 'school_class_id' => $this->seven->id, 'status' => 'ACTIVE',
    ]);
    $this->admin->forceFill(['academic_session_id' => $next->id])->save();
    app(SchoolContext::class)->forget();

    $printed = null;
    View::composer('pdf.lwtc-receipt', function ($view) use (&$printed) {
        $printed = $view->getData()['classLabel'] ?? null;
    });

    $this->get(route('fees.lwtc.receipt', $receipt))->assertOk();

    expect($receipt->academic_session_id)->toBe($this->session->id)
        ->and($printed)->toBe('Class VI · A');
});

it('prints the school’s own receipt and 404s another school’s', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);
    $receipt = $this->service->receive($ravi->fresh(), ['amount' => '1250.50', 'received_at' => '2026-10-22 10:15', 'mode_code' => 'CASH'], $this->admin->id);

    $this->get(route('fees.lwtc.receipt', $receipt))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    // A collector without students.lwtc may print too; somebody with neither may not.
    $this->actingAs(($this->userWith)(['fees.lwtc.collect']));
    $this->get(route('fees.lwtc.receipt', $receipt))->assertOk();
    $this->actingAs(($this->userWith)(['fees.collect']));
    $this->get(route('fees.lwtc.receipt', $receipt))->assertForbidden();

    // Another school's receipt is not found from this one.
    $this->actingAs($this->admin);
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $stranger = Student::factory()->create(['school_id' => $other->id, 'first_name' => 'Stranger']);
    $otherRow = DB::table('lwtc_students')->insertGetId([
        'school_id' => $other->id, 'student_id' => $stranger->id, 'marked_on' => '2026-10-01',
        'due_amount' => 100, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $otherReceipt = DB::table('lwtc_receipts')->insertGetId([
        'school_id' => $other->id, 'lwtc_student_id' => $otherRow, 'student_id' => $stranger->id,
        'receipt_no' => 'LWTC/OTHER/0001', 'received_at' => '2026-10-02 10:00:00', 'amount' => 100,
        'mode_code' => 'CASH', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->get('/fees/lwtc/receipts/'.$otherReceipt)->assertNotFound();
});

it('renders the receipt with the amount in words and CANCELLED when cancelled', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);
    $receipt = $this->service->receive($ravi->fresh(), ['amount' => '1250', 'received_at' => '2026-10-22 10:15', 'mode_code' => 'CASH'], $this->admin->id);
    $this->service->cancel($receipt, 'Typed twice', $this->admin->id);
    $receipt->refresh()->load(['student', 'lwtcStudent', 'receivedBy', 'cancelledBy']);

    $html = view('pdf.lwtc-receipt', [
        'receipt' => $receipt, 'student' => $receipt->student, 'classLabel' => 'Class VI · A', 'father' => null,
        'modeLabel' => 'Cash', 'school' => $this->school, 'letterhead' => [],
    ])->render();

    expect($html)->toContain($receipt->receipt_no)
        ->toContain('Ravi Kumar')
        ->toContain('22 Oct 2026, 10:15 AM')
        ->toContain('1,250.00')
        ->toContain('Rupees One Thousand Two Hundred Fifty only')
        ->toContain('CANCELLED')
        ->toContain('Typed twice');
});

// ------------------------------------------------------------------ export

it('exports the list the filters select, all pages, with the totals line', function () {
    $ravi = ($this->rowFor)($this->ravi);
    $this->service->setDue($ravi, '5000', $this->admin->id);
    $this->service->receive($ravi->fresh(), ['amount' => '2000', 'received_at' => '2026-10-22 10:15', 'mode_code' => 'CASH'], $this->admin->id);
    $this->service->setDue(($this->rowFor)($this->meena), '3000', $this->admin->id);

    Livewire::test(LwtcStudents::class)
        ->assertSee('Export to Excel')
        ->call('export')
        ->assertFileDownloaded('lwtc-students-2026-10-24.xlsx');

    $list = app(LwtcListQuery::class);
    $file = tempnam(sys_get_temp_dir(), 'lwtc').'.xlsx';
    $list->writeWorkbook($file, ['state' => LwtcListQuery::OPEN, 'search' => '', 'class' => null, 'section' => null, 'sort' => 'name', 'dir' => 'asc']);
    $all = iterator_to_array(Sheet::rows($file), false);
    $list->writeWorkbook($file, ['state' => LwtcListQuery::OPEN, 'search' => '', 'class' => $this->six->id, 'section' => $this->a->id, 'sort' => 'marked', 'dir' => 'desc']);
    $sectionA = iterator_to_array(Sheet::rows($file), false);
    $list->writeWorkbook($file, ['state' => LwtcListQuery::REACTIVATED, 'search' => '', 'class' => null, 'section' => null, 'sort' => 'marked', 'dir' => 'desc']);
    $reactivated = iterator_to_array(Sheet::rows($file), false);
    @unlink($file);

    expect($all[0])->toBe($list->headings(['state' => LwtcListQuery::OPEN]))
        // Heading, Meena and Ravi (A to Z, as sorted), the totals: never Zoya.
        ->and($all)->toHaveCount(4)
        ->and($all[1][0])->toBe('Meena Kumar')
        ->and($all[2][0])->toBe('Ravi Kumar')
        ->and($all[2][1])->toBe('A-101')
        ->and($all[2][2])->toBe('Class VI - A')
        ->and($all[2][4])->toBe('20/10/2026')
        // Money as numbers, not "5,000.00".
        ->and((float) $all[2][5])->toBe(5000.0)
        ->and((float) $all[2][6])->toBe(2000.0)
        ->and((float) $all[2][7])->toBe(3000.0)
        ->and($all[2][8])->toBe('Part paid')
        ->and($all[2][9])->toBe('22/10/2026 10:15 AM')
        ->and($all[3][0])->toBe('Total')
        ->and((float) $all[3][5])->toBe(8000.0)
        ->and((float) $all[3][6])->toBe(2000.0)
        ->and((float) $all[3][7])->toBe(6000.0)
        ->and($sectionA)->toHaveCount(3)
        ->and($sectionA[1][0])->toBe('Ravi Kumar')
        ->and((float) $sectionA[2][7])->toBe(3000.0)
        // Nobody made active again: the heading and a zero totals line.
        ->and($reactivated)->toHaveCount(2)
        ->and($reactivated[0])->toContain('Active again since');
});

it('refuses the export to a person without students.lwtc', function () {
    $page = Livewire::test(LwtcStudents::class);

    $this->actingAs(($this->userWith)(['students.view', 'fees.collect']));

    $page->call('export')->assertNoFileDownloaded();
});
