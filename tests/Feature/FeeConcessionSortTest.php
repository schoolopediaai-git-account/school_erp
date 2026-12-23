<?php

use App\Livewire\Fees\Concessions;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeConcessionGrant;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeConcessionService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Concessions: the register's headings sort it. With none chosen, the grant
| made last comes first, as always.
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
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]));
    $this->travelTo('2026-04-20');

    $concessions = app(FeeConcessionService::class);

    $grant = function (string $first, string $code, float $amount, bool $approval, string $from) use ($concessions, $five): FeeConcessionGrant {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Sharma', 'category_code' => 'GEN']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE',
        ]);
        $rule = $concessions->save([
            'code' => $code, 'name' => ucfirst(strtolower($code)), 'amount' => $amount,
            'reason_code' => 'SIBLING', 'requires_approval' => $approval, 'head_ids' => [],
        ]);

        return $concessions->grant($student, $rule, $from);
    };

    // Made in an order none of the sorts share. As text, "12000" would come
    // before "1500".
    $grant('Chetan', 'MERIT', 9000, true, '2026-04-01');      // waiting
    $grant('Aarav', 'SIBLING2', 12000, false, '2026-06-01');  // in force
    $concessions->revoke($grant('Bina', 'STAFF', 1500, false, '2026-05-01'), 'Left the staff');
});

it('puts the grant made last first by default', function () {
    Livewire::test(Concessions::class)
        ->assertSet('sort', '')
        ->assertSeeInOrder(['Bina Sharma', 'Aarav Sharma', 'Chetan Sharma']);
});

it('turns the direction round on a second click', function () {
    Livewire::test(Concessions::class)
        ->call('sortOn', 'student')
        ->assertSeeInOrder(['Aarav Sharma', 'Bina Sharma', 'Chetan Sharma'])
        ->call('sortOn', 'student')
        ->assertSet('dir', 'desc')
        ->assertSeeInOrder(['Chetan Sharma', 'Bina Sharma', 'Aarav Sharma']);
});

it('sorts the amount as money, the start date, and the status', function () {
    Livewire::test(Concessions::class)
        ->call('sortOn', 'amount')
        ->assertSeeInOrder(['Bina Sharma', 'Chetan Sharma', 'Aarav Sharma'])
        ->call('sortOn', 'amount')
        ->assertSeeInOrder(['Aarav Sharma', 'Chetan Sharma', 'Bina Sharma'])
        ->call('sortOn', 'from')
        ->assertSeeInOrder(['Chetan Sharma', 'Bina Sharma', 'Aarav Sharma'])
        // Waiting, in force, revoked.
        ->call('sortOn', 'status')
        ->assertSeeInOrder(['Chetan Sharma', 'Aarav Sharma', 'Bina Sharma']);
});

it('ignores a column it does not sort by', function () {
    Livewire::test(Concessions::class)
        ->call('sortOn', 'approved_by')
        ->assertSet('sort', '')
        ->assertSeeInOrder(['Bina Sharma', 'Aarav Sharma', 'Chetan Sharma']);
});
