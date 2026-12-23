<?php

use App\Livewire\ParentList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

/*
| Parents: Parent ID, Father and Mother sort the list. Newest Parent ID first
| by default, as it always was.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $family = fn (string $child, string $father, ?string $mother, string $mobile) => app(StudentService::class)->admit([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $class->id, 'section_id' => $section->id,
        'first_name' => $child, 'last_name' => 'Kumar', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => $father, 'father_mobile' => $mobile, 'mother_name' => $mother,
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => $father, 'emergency_relationship' => 'FATHER', 'emergency_mobile' => $mobile,
        'status' => 'ACTIVE',
    ], $this->admin->id);

    $family('Tushar', 'Subodh Das', 'Ranu Das', '9804349062');   // SPH-PAR-00001
    $family('Ravi', 'Amit Sen', null, '9830000000');              // SPH-PAR-00002, no mother on record
    $family('Mitra', 'Mohan Roy', 'Bina Roy', '9830000001');      // SPH-PAR-00003
});

it('puts the newest Parent ID first by default', function () {
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->assertSet('sort', 'code')->assertSet('dir', 'desc')
        ->assertSeeInOrder(['SPH-PAR-00003', 'SPH-PAR-00002', 'SPH-PAR-00001']);
});

it('turns the direction round on a second click', function () {
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('sortOn', 'code')
        ->assertSet('dir', 'asc')
        ->assertSeeInOrder(['SPH-PAR-00001', 'SPH-PAR-00002', 'SPH-PAR-00003']);
});

it('sorts by father, and by mother with a blank last either way', function () {
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('sortOn', 'father')
        ->assertSet('dir', 'asc')
        ->assertSeeInOrder(['Amit Sen', 'Mohan Roy', 'Subodh Das'])
        ->call('sortOn', 'mother')
        ->assertSeeInOrder(['SPH-PAR-00003', 'SPH-PAR-00001', 'SPH-PAR-00002'])
        ->call('sortOn', 'mother')
        ->assertSeeInOrder(['SPH-PAR-00001', 'SPH-PAR-00003', 'SPH-PAR-00002']);
});

it('ignores a column it does not sort by', function () {
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('sortOn', 'children')
        ->assertSet('sort', 'code')
        ->assertSet('dir', 'desc');
});
