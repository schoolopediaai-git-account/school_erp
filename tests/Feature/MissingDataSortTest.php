<?php

use App\Livewire\Students\MissingData;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Incomplete data -> one detail: Student, Adm. no, Class and Roll no sort the
| list. Class register order by default; a row filled on this visit stays on
| the list whatever the order.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    // Added after Class VI, but comes before it.
    $lkg = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'LKG', 'name' => 'LKG', 'sequence' => 10]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $six->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $lkg->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $admit = fn (string $first, string $last, SchoolClass $class, ?string $roll, string $mobile) => app(StudentService::class)->admit([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $class->id, 'section_id' => $a->id, 'roll_no' => $roll,
        'first_name' => $first, 'last_name' => $last, 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => $last.' Father', 'father_mobile' => $mobile,
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => $last.' Father', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => $mobile,
        'status' => 'ACTIVE',
    ], $this->admin->id);

    // Admitted in an order none of the sorts share. As text, roll "10"
    // would come before roll "2".
    $this->tushar = $admit('Tushar', 'Das', $six, '10', '9804349062');
    $this->kabir = $admit('Kabir', 'Rao', $six, '2', '9804349070');
    $this->meera = $admit('Meera', 'Sen', $lkg, '1', '9804349071');
    $this->arun = $admit('Arun', 'Pal', $six, null, '9804349072');
});

function missingScreen()
{
    return Livewire::actingAs(test()->admin)->test(MissingData::class, ['field' => 'blood_group']);
}

it('keeps the class register order by default, classes in the school order', function () {
    missingScreen()
        ->assertSet('sort', 'class')
        ->assertSeeInOrder(['Meera Sen', 'Kabir Rao', 'Tushar Das', 'Arun Pal']);
});

it('turns the direction round on a second click, a blank roll still last', function () {
    missingScreen()
        ->call('sortOn', 'class')
        ->assertSet('dir', 'desc')
        ->assertSeeInOrder(['Tushar Das', 'Kabir Rao', 'Arun Pal', 'Meera Sen']);
});

it('sorts roll numbers as numbers, blank last, and by name and admission number', function () {
    missingScreen()
        ->call('sortOn', 'roll')
        ->assertSeeInOrder(['Meera Sen', 'Kabir Rao', 'Tushar Das', 'Arun Pal'])
        ->call('sortOn', 'roll')
        ->assertSeeInOrder(['Tushar Das', 'Kabir Rao', 'Meera Sen', 'Arun Pal'])
        ->call('sortOn', 'name')
        ->assertSeeInOrder(['Arun Pal', 'Kabir Rao', 'Meera Sen', 'Tushar Das'])
        ->call('sortOn', 'admission')
        ->assertSeeInOrder(['Tushar Das', 'Kabir Rao', 'Meera Sen', 'Arun Pal']);
});

it('keeps a row filled on this visit on the list when the order changes', function () {
    missingScreen()
        ->set("values.{$this->kabir->id}.value", 'B+')
        ->assertHasNoErrors()
        ->call('sortOn', 'name')
        ->assertSet('kept', [$this->kabir->id])
        ->assertSeeInOrder(['Arun Pal', 'Kabir Rao', 'Meera Sen', 'Tushar Das']);
});

it('ignores a column it does not sort by', function () {
    missingScreen()
        ->call('sortOn', 'blood_group')
        ->assertSet('sort', 'class')
        ->assertSet('dir', 'asc');
});
