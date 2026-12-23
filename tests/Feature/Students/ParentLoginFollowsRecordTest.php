<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\GuardianLoginService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| A parent's login follows their record (owner, 2026-12-08): a name or an
| email changed on Edit student, Quick edit, Parents or Bulk edit changes
| the login too, and a removed parent's login goes with them.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $six->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->students = app(StudentService::class);
    $this->student = $this->students->admit([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $six->id, 'section_id' => $a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh@example.com',
        'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $this->admin->id);

    $this->father = $this->student->fresh()->father;
    app(GuardianLoginService::class)->makeDefaultLogin($this->father);
    $this->login = $this->father->fresh()->user;
});

function saveFather(array $changes): void
{
    $student = test()->student->fresh();
    $data = array_merge(test()->students->formData($student), $changes);
    unset($data['sibling_ids']);

    test()->students->update($student, $data, test()->admin->id, withEnrollment: false);
}

it('gives the login the new name and email when the record changes', function () {
    expect($this->login)->not->toBeNull();

    saveFather(['father_name' => 'Subodh Kumar Das', 'father_email' => 'subodh.das@example.com']);

    $login = $this->login->fresh();
    expect($login->name)->toBe('Subodh Kumar Das')
        ->and($login->email)->toBe('subodh.das@example.com');
});

it('keeps the login email when the email on the record is emptied', function () {
    saveFather(['father_email' => '']);

    expect($this->login->fresh()->email)->toBe('subodh@example.com');
});

it('refuses an email another login already holds, and changes nothing', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    expect(fn () => saveFather(['father_email' => 'taken@example.com']))
        ->toThrow(DomainRefusal::class);

    expect($this->father->fresh()->email)->toBe('subodh@example.com')
        ->and($this->login->fresh()->email)->toBe('subodh@example.com');
});

it('leaves the login alone when only the mobile changes', function () {
    $before = $this->login->fresh()->only(['name', 'email', 'updated_at']);

    saveFather(['father_mobile' => '9800000001']);

    expect($this->login->fresh()->only(['name', 'email', 'updated_at']))->toEqual($before);
});

it('takes the login away with a removed parent', function () {
    saveFather(['father_name' => '', 'father_mobile' => '', 'father_email' => '',
        'emergency_name' => 'Uncle Das', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9811111111']);

    expect(Guardian::query()->whereKey($this->father->id)->exists())->toBeFalse()
        ->and(User::query()->whereKey($this->login->id)->exists())->toBeFalse();
});
