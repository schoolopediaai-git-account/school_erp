<?php

use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\RteClaims;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

/*
| A student's name in a side panel opens their record in a new tab
| (x-student-link), for staff who may open the Students page - and stays
| plain text for everyone else, parents above all.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    app(AcademicStructureService::class)->assignSection($five, $a);

    $this->student = app(StudentService::class)->admit([
        'admission_date' => '2026-04-02', 'admission_type_code' => 'NEW',
        'school_class_id' => $five->id, 'section_id' => $a->id,
        'first_name' => 'Apoorva', 'last_name' => 'Sihag', 'dob' => '2016-06-26', 'gender' => 'F',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Father of Apoorva', 'father_mobile' => '9804349001', 'mother_name' => 'Mother of Apoorva',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Father of Apoorva', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349001',
        'status' => 'ACTIVE',
    ], $this->admin->id);

    $this->href = route('students.index', ['student' => $this->student->id]);
});

/** A clerk with exactly these abilities. */
function linkUserWith(array $abilities): User
{
    $role = Role::where('code', 'clerk')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, array_values(array_diff(Abilities::all(), $abilities)), false);
    $permissions->setMany($role, $abilities, true);
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

/** A regex for the anchor the component paints: the record, a new tab, no opener. */
function studentAnchor(string $href): string
{
    return '#<a\s+href="'.preg_quote(e($href), '#').'"\s+target="_blank"\s+rel="noopener"#';
}

it('links the name and the photograph in the Collect fees panel to the student, in a new tab', function () {
    $html = Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->assertSee('Apoorva Sihag')
        ->html();

    // The name and the photograph beside it: two links, the same record.
    expect(preg_match_all(studentAnchor($this->href), $html))->toBe(2)
        ->and($html)->toContain('(opens in a new tab)')
        ->and($html)->not->toContain('href="'.e($this->href).'" wire:navigate');
});

it('links the name in the RTE claim panel', function () {
    $html = Livewire::test(RteClaims::class)
        ->set('show', $this->student->id)
        ->assertSee('Apoorva Sihag')
        ->html();

    expect($html)->toMatch(studentAnchor($this->href));
});

it('leaves the name as plain text for someone who may not open the Students page', function () {
    $this->actingAs(linkUserWith(['fees.collect', 'fees.rte']));

    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->assertSee('Apoorva Sihag')
        ->assertDontSeeHtml('href="'.e($this->href).'"');

    Livewire::test(RteClaims::class)
        ->set('show', $this->student->id)
        ->assertSee('Apoorva Sihag')
        ->assertDontSeeHtml('href="'.e($this->href).'"');
});

it('links for staff with students.view', function () {
    $this->actingAs(linkUserWith(['students.view']));

    expect(Blade::render('<x-student-link :student="$s" />', ['s' => $this->student]))
        ->toMatch(studentAnchor($this->href))
        ->toContain('Apoorva Sihag');
});

it('never links for a parent, even one the school lets see the Students page', function () {
    $role = Role::where('code', 'parent')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['students.view'], true);
    app(RoleAbilities::class)->forget();

    $parent = User::factory()->create(['role_id' => $role->id]);
    $this->student->father->update(['user_id' => $parent->id]);
    app(ParentScope::class)->forget();
    app(TeachingScope::class)->forget();
    $this->actingAs($parent);

    expect($parent->can('students.view'))->toBeTrue()
        ->and(app(ParentScope::class)->isParent($parent))->toBeTrue();

    $html = Blade::render('<x-student-link :student="$s" />', ['s' => $this->student]);
    expect($html)->toContain('Apoorva Sihag')->not->toContain('<a ')->not->toContain('href=');

    // A photograph wrapped in the link is the photograph alone.
    $photo = Blade::render('<x-student-link :student="$s"><x-person-photo :person="$s" size="md" /></x-student-link>', ['s' => $this->student]);
    expect($photo)->not->toContain('<a ');
});

it('takes an id and a name when there is no model to hand', function () {
    $html = Blade::render('<x-student-link :student="$id" name="Apoorva Sihag" />', ['id' => $this->student->id]);

    expect($html)->toMatch(studentAnchor($this->href))->toContain('Apoorva Sihag');
});
