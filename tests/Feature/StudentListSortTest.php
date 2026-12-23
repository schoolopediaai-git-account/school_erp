<?php

use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

/*
| Students: every heading but Contact and Actions sorts the register.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $six->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $seven->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $n = 0;
    $admit = function (string $first, string $last, $class, ?string $roll) use (&$n, $a) {
        $n++;
        $mobile = '98043490'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);

        return app(StudentService::class)->admit([
            'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
            'school_class_id' => $class->id, 'section_id' => $a->id, 'roll_no' => $roll,
            'first_name' => $first, 'last_name' => $last, 'dob' => '2016-06-11', 'gender' => 'M',
            'category_code' => 'GEN', 'nationality' => 'IN',
            'father_name' => $last.' Father', 'father_mobile' => $mobile,
            'mother_name' => $last.' Mother', 'mother_mobile' => '97'.substr($mobile, 2),
            'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
            'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
            'emergency_name' => $last.' Father', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => $mobile,
            'status' => 'ACTIVE',
        ], $this->admin->id);
    };

    // Admitted in an order none of the sorts share.
    $admit('Tanmay', 'Das', $six, '10');
    $admit('Bina', 'Zaveri', $seven, '1');
    $admit('Tanmay', 'Bose', $six, '2');
    $admit('Arya', 'Kohli', $six, null);
});

it('sorts by admission number, lowest first, by default', function () {
    // As numbers: 999 before 1000, whatever order they were admitted in.
    foreach (['Das' => 'SPH-1000', 'Zaveri' => 'SPH-999', 'Bose' => 'SPH-10001', 'Kohli' => 'SPH-0002'] as $last => $no) {
        Student::where('last_name', $last)->update(['admission_no' => $no]);
    }

    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->assertSet('sort', 'admission')->assertSet('dir', 'asc')
        ->assertSeeInOrder(['Arya Kohli', 'Bina Zaveri', 'Tanmay Das', 'Tanmay Bose'])
        ->call('sortOn', 'admission')
        ->assertSet('dir', 'desc')
        ->assertSeeInOrder(['Tanmay Bose', 'Tanmay Das', 'Bina Zaveri', 'Arya Kohli']);
});

it('sorts by name, first name then surname', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->call('sortOn', 'name')
        ->assertSet('sort', 'name')
        ->assertSeeInOrder(['Arya Kohli', 'Bina Zaveri', 'Tanmay Bose', 'Tanmay Das']);
});

it('turns the direction round on a second click', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->call('sortOn', 'name')
        ->call('sortOn', 'name')
        ->assertSet('dir', 'desc')
        ->assertSeeInOrder(['Tanmay Das', 'Tanmay Bose', 'Bina Zaveri', 'Arya Kohli']);
});

it('sorts roll numbers as numbers, blank last', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->call('sortOn', 'roll')
        ->assertSet('sort', 'roll')->assertSet('dir', 'asc')
        ->assertSeeInOrder(['Bina Zaveri', 'Tanmay Bose', 'Tanmay Das', 'Arya Kohli'])
        ->call('sortOn', 'roll')
        ->assertSeeInOrder(['Tanmay Das', 'Tanmay Bose', 'Bina Zaveri', 'Arya Kohli']);
});

it('sorts by class in class order, then roll', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->call('sortOn', 'class')
        ->assertSeeInOrder(['Tanmay Bose', 'Tanmay Das', 'Arya Kohli', 'Bina Zaveri']);
});

it('sorts by admission number and by father', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->assertSeeInOrder(['Tanmay Das', 'Bina Zaveri', 'Tanmay Bose', 'Arya Kohli'])
        ->call('sortOn', 'father')
        ->assertSeeInOrder(['Bose Father', 'Das Father', 'Kohli Father', 'Zaveri Father']);
});

it('ignores a column it does not sort by', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->call('sortOn', 'password')
        ->assertSet('sort', 'admission');
});
