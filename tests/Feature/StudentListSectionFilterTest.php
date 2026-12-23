<?php

use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Students: the class, and then a section of it - two filters, not one.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->six->sections()->attach([
        $this->a->id => ['school_id' => $this->school->id, 'is_active' => true],
        $this->b->id => ['school_id' => $this->school->id, 'is_active' => true],
    ]);
    $this->seven->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $admit = fn (array $o) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062',
        'mother_name' => 'Ranu Das', 'mother_mobile' => '9804349063',
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), $this->admin->id);

    $admit([]);
    $admit(['first_name' => 'Kabir', 'last_name' => 'Rao', 'section_id' => $this->b->id, 'father_mobile' => '9804349070']);
    $admit(['first_name' => 'Meera', 'last_name' => 'Sen', 'school_class_id' => $this->seven->id, 'father_mobile' => '9804349071']);
});

it('narrows the register to a section of the chosen class', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->assertViewHas('sections', [])
        ->set('class', $this->six->id)
        ->assertViewHas('sections', [$this->a->id => 'A', $this->b->id => 'B'])
        ->assertSee('Tushar')->assertSee('Kabir')->assertDontSee('Meera')
        ->set('section', $this->b->id)
        ->assertDontSee('Tushar')->assertSee('Kabir')
        ->call('clearFilters')
        ->assertSet('class', null)
        ->assertSet('section', null)
        ->assertSee('Meera');
});

it('drops a section the new class does not run', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->set('class', $this->six->id)
        ->set('section', $this->b->id)
        ->set('class', $this->seven->id)
        ->assertSet('section', null)
        ->assertSee('Meera');
});

it('shows each student’s gender under the name', function () {
    $tushar = Student::where('first_name', 'Tushar')->firstOrFail();
    $label = $tushar->lookupLabel('gender');

    expect($label)->not->toBeEmpty();

    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->assertSeeHtml('<span data-gender>'.e($label).'</span>');
});

it('narrows the register to a stream by its id, and names it through the relationship', function () {
    $lookups = app(LookupCatalogue::class);
    $code = array_key_first($lookups->options('stream'));
    expect($code)->not->toBeNull();
    $streamId = $lookups->id('stream', $code);
    $stream = Lookup::findOrFail($streamId);

    Enrollment::query()
        ->whereHas('student', fn ($q) => $q->where('first_name', 'Kabir'))
        ->update(['stream_id' => $streamId]);

    $list = Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->assertViewHas('streams', fn (array $o) => ($o[$streamId] ?? null) === $stream->name)
        ->assertSee('Tushar')->assertSee('Kabir')
        ->assertSeeHtml('data-stream>'.e($stream->name).'</td>');

    // Renamed in Settings -> Lists: the register follows, through stream_id.
    $stream->update(['name' => 'Science (PCM)']);
    $list->call('$refresh')->assertSee('Science (PCM)');

    $list->set('stream', $streamId)
        ->assertDontSee('Tushar')->assertSee('Kabir')->assertDontSee('Meera')
        ->call('clearFilters')
        ->assertSet('stream', null)
        ->assertSee('Meera');
});

it('lists only students enrolled in the session picked in the top bar, on the screen and the API', function () {
    // Session rule (owner, 2026-12-06): a student with no enrolment in the
    // picked session is not on its register, for the office as well.
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $meera = Student::where('first_name', 'Meera')->firstOrFail();
    Enrollment::query()->where('student_id', $meera->id)->update(['academic_session_id' => $old->id]);

    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->assertSee('Tushar')->assertSee('Kabir')->assertDontSee('Meera');

    Sanctum::actingAs($this->admin, ['students.view']);
    $names = collect($this->getJson('/api/v1/students')->assertOk()->json('data'))->pluck('name.first')->all();
    expect($names)->toContain('Tushar')->not->toContain('Meera');

    // Pick the old year: only Meera was enrolled then.
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->assertSee('Meera')->assertDontSee('Tushar')->assertDontSee('Kabir');

    $names = collect($this->getJson('/api/v1/students')->assertOk()->json('data'))->pluck('name.first')->all();
    expect($names)->toBe(['Meera']);
});
