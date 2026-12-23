<?php

use App\Livewire\Fees\CollectFees;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeBillingRule;
use App\Models\FeeGroupClass;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeGroupService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Collect fees: each student on the list says where their fees stand this
| session - instalments due (how much, how many), nothing due yet (and the
| next date), or fully paid (owner, 2026-11-16).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    FeeBillingRule::forget();

    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    $this->two = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'Class II', 'sequence' => 20]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);

    $quarterly = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($quarterly, $this->session, '2026-04-10');
    $tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'amount' => 27600, 'fee_plan_id' => $quarterly->id]);

    // Class I has a fee group on Fee setup; Class II has none.
    $this->group = $this->groups->saveGroup(['name' => 'Class I Fee']);
    $this->groups->setGroupHead($this->group, $tuition->id, 27600);
    FeeGroupClass::create(['fee_group_id' => $this->group->id, 'school_class_id' => $this->one->id]);

    $this->travelTo('2026-04-05 10:00:00');
});

function cfsStudent(SchoolClass $class, string $first): Student
{
    $student = Student::factory()->admittedOn('2024-04-01')->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
    ]);

    return $student;
}

it('tags each student: due with amount and count, nothing due with the next date, fully paid', function () {
    $asha = cfsStudent($this->one, 'Asha');
    $bala = cfsStudent($this->one, 'Bala');
    $chitra = cfsStudent($this->one, 'Chitra');
    $dev = cfsStudent($this->one, 'Dev');
    $this->groups->giveToStudents($this->session, $this->group, [$asha->id, $bala->id, $chitra->id], $this->one->id);

    // Paid in April, before anything fell due - so no late fee.
    $pay = app(FeeCollectionService::class);
    $pay->collect($bala, 27600);
    $pay->collect($chitra, 13800);

    // August: April and July have fallen due, October has not.
    $this->travelTo('2026-08-01 10:00:00');

    $page = Livewire::test(CollectFees::class)
        ->assertViewHas('feeStatus', function (array $status) use ($asha, $bala, $chitra, $dev) {
            return $status[$asha->id]['state'] === 'due'
                && $status[$asha->id]['amount'] === 13800.0
                && $status[$asha->id]['count'] === 2
                && $status[$bala->id]['state'] === 'paid'
                && $status[$chitra->id]['state'] === 'upcoming'
                && $status[$chitra->id]['next']->toDateString() === '2026-10-10'
                && ! isset($status[$dev->id]);
        });

    $page->assertSeeHtml('dusk="fee-status-'.$asha->id.'"')
        ->assertSee('Due ₹13,800.00 · 2 instalments')
        ->assertSee('Fully paid')
        ->assertSee('Nothing due · next on 10/10/2026')
        ->assertDontSeeHtml('dusk="fee-status-'.$dev->id.'"')
        ->assertSeeHtml('dusk="no-fees-badge"');
});

it('filters the list by fee status: full payment, some instalments due, full due', function () {
    $asha = cfsStudent($this->one, 'Asha');     // nothing paid
    $bala = cfsStudent($this->one, 'Bala');     // the whole year paid
    $chitra = cfsStudent($this->one, 'Chitra'); // half paid
    $dev = cfsStudent($this->one, 'Dev');       // no fees at all
    $this->groups->giveToStudents($this->session, $this->group, [$asha->id, $bala->id, $chitra->id], $this->one->id);

    $pay = app(FeeCollectionService::class);
    $pay->collect($bala, 27600);
    $pay->collect($chitra, 13800);

    $ids = fn ($page) => $page->viewData('matches')->pluck('id')->sort()->values()->all();

    $page = Livewire::test(CollectFees::class);
    expect($ids($page))->toBe(collect([$asha->id, $bala->id, $chitra->id, $dev->id])->sort()->values()->all());

    expect($ids($page->set('status', 'paid')))->toBe([$bala->id])
        ->and($ids($page->set('status', 'partly')))->toBe([$chitra->id])
        ->and($ids($page->set('status', 'unpaid')))->toBe([$asha->id]);

    // Anything else typed in the address: the filter is dropped.
    expect($ids($page->set('status', 'nonsense')))->toHaveCount(4)
        ->and($page->get('status'))->toBe('');

    // Clear empties it too.
    $page->set('status', 'paid')->call('clearFilters')->assertSet('status', '');
});
