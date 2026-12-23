<?php

use App\Livewire\Fees\FeeDues;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Fee dues: Student, Class, Oldest due and Balance sort the list. Class order
| by default, as always; the balance as money, not as text.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    foreach ([[$five, 'JUNIOR', 40000], [$six, 'MIDDLE', 48000]] as [$class, $code, $yearly]) {
        $structure = $fees->saveStructure(['code' => $code, 'name' => $code, 'fee_plan_id' => $plan->id]);
        $version = $fees->draftVersion($structure, '2026-04-01');
        $fees->setLines($version, [['head_code' => 'TUI', 'amount' => $yearly]]);
        $fees->setScopes($version, [['school_class_id' => $class->id]]);
        $fees->publish($version);
    }

    $bill = function (SchoolClass $class, string $first): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Sharma', 'category_code' => 'GEN',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
        ]);
        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

        return $student;
    };

    // Balances 40,000, 48,000 and 9,000: as text, "9000" would sort last.
    $bill($five, 'Zoya');
    $bill($six, 'Aarav');
    app(FeeCollectionService::class)->collect($bill($five, 'Bhavya'), 31000, ['on' => '2026-04-20']);
});

it('sorts in class order by default', function () {
    Livewire::test(FeeDues::class)
        ->assertSet('sort', 'class')
        ->assertSeeInOrder(['Bhavya Sharma', 'Zoya Sharma', 'Aarav Sharma']);
});

it('turns the direction round on a second click', function () {
    Livewire::test(FeeDues::class)
        ->call('sortOn', 'class')
        ->assertSet('dir', 'desc')
        // Class VI first; within Class V the name still reads A to Z.
        ->assertSeeInOrder(['Aarav Sharma', 'Bhavya Sharma', 'Zoya Sharma']);
});

it('sorts the balance as money', function () {
    Livewire::test(FeeDues::class)
        ->call('sortOn', 'balance')
        ->assertSeeInOrder(['Bhavya Sharma', 'Zoya Sharma', 'Aarav Sharma'])
        ->call('sortOn', 'balance')
        ->assertSeeInOrder(['Aarav Sharma', 'Zoya Sharma', 'Bhavya Sharma'])
        ->call('sortOn', 'name')
        ->assertSeeInOrder(['Aarav Sharma', 'Bhavya Sharma', 'Zoya Sharma']);
});

it('ignores a column it does not sort by', function () {
    Livewire::test(FeeDues::class)
        ->call('sortOn', 'lines')
        ->assertSet('sort', 'class')
        ->assertSet('dir', 'asc');
});
