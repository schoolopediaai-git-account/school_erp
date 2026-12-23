<?php

use App\Livewire\Students\Photographs;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\IncompleteDataService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Students -> Photographs: a class-section's students with their own
| photograph and their father's and mother's, each added, changed or removed
| where it stands.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->seven->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $admit = fn (array $o) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062',
        'mother_name' => 'Ranu Das',
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), $this->admin->id);

    $this->tushar = $admit([]);                                                                         // VI A
    $this->tania = $admit(['first_name' => 'Tania', 'school_class_id' => $this->seven->id,
        'sibling_ids' => [$this->tushar->id]]);                                                         // VII A, same family
    $this->kabir = $admit(['first_name' => 'Kabir', 'last_name' => 'Rao',
        'father_name' => 'Anil Rao', 'father_mobile' => '9804349070', 'mother_name' => 'Uma Rao']);     // VI A
});

it('lists a class with each student\'s and their parents\' faces', function () {
    Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id])
        ->test(Photographs::class)
        ->assertOk()
        ->assertSee('Tushar')->assertSee('Kabir')->assertDontSee('Tania')
        ->assertSee('Subodh Das')->assertSee('Uma Rao')
        ->assertSee('Shared with brothers and sisters');

    $this->actingAs($this->admin)->get(route('students.photos'))->assertOk();
});

it('saves a student\'s photograph the moment it is picked, and changes it', function () {
    Livewire::actingAs($this->admin)
        ->test(Photographs::class)
        ->set("photos.{$this->kabir->id}.student", UploadedFile::fake()->image('kabir.jpg', 300, 400))
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    $first = $this->kabir->fresh()->photo;
    expect($first)->not->toBeNull();

    Livewire::actingAs($this->admin)
        ->test(Photographs::class)
        ->set("photos.{$this->kabir->id}.student", UploadedFile::fake()->image('kabir-new.jpg', 300, 400))
        ->assertHasNoErrors();

    expect($this->kabir->fresh()->photo->id)->not->toBe($first->id);
});

it('gives a parent\'s photograph to every child of the family', function () {
    Livewire::actingAs($this->admin)
        ->test(Photographs::class)
        ->set("photos.{$this->tushar->id}.father", UploadedFile::fake()->image('father.jpg', 400, 400))
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    expect($this->tushar->fresh()->father->hasPhoto())->toBeTrue()
        ->and($this->tania->fresh()->father->photoUrl())->toBe($this->tushar->fresh()->father->photoUrl())
        ->and($this->kabir->fresh()->father->hasPhoto())->toBeFalse();
});

it('removes a photograph, and refuses a file that is not an image', function () {
    app(IncompleteDataService::class)->attachPhoto($this->kabir, UploadedFile::fake()->image('k.jpg'), $this->admin->id);
    app(StudentService::class)->setParentPhoto($this->kabir->family, 'MOTHER', UploadedFile::fake()->image('m.jpg'));

    Livewire::actingAs($this->admin)
        ->test(Photographs::class)
        ->call('remove', $this->kabir->id, 'student')
        ->call('remove', $this->kabir->id, 'mother')
        ->set("photos.{$this->kabir->id}.father", UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))
        ->assertHasErrors("photos.{$this->kabir->id}.father");

    $kabir = $this->kabir->fresh();
    expect($kabir->photo)->toBeNull()
        ->and($kabir->mother->hasPhoto())->toBeFalse()
        ->and($kabir->father->hasPhoto())->toBeFalse();
});

it('shows only those with a photograph still to add', function () {
    app(IncompleteDataService::class)->attachPhoto($this->kabir, UploadedFile::fake()->image('k.jpg'), $this->admin->id);
    app(StudentService::class)->setParentPhoto($this->kabir->family, 'FATHER', UploadedFile::fake()->image('f.jpg'));

    // Kabir's mother still lacks one.
    Livewire::actingAs($this->admin)
        ->test(Photographs::class, ['show' => 'missing'])
        ->assertSee('Kabir');

    app(StudentService::class)->setParentPhoto($this->kabir->family, 'MOTHER', UploadedFile::fake()->image('m.jpg'));

    Livewire::actingAs($this->admin)
        ->test(Photographs::class, ['show' => 'missing'])
        ->assertDontSee('Kabir')->assertSee('Tushar');
});

it('lets View look but only Edit change', function () {
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

    Livewire::actingAs($clerk)
        ->test(Photographs::class)
        ->assertOk()
        ->assertSee('You can only look')
        ->set("photos.{$this->kabir->id}.student", UploadedFile::fake()->image('k.jpg'))
        ->call('remove', $this->kabir->id, 'student')
        ->assertDispatched('toast', variant: 'error');

    expect($this->kabir->fresh()->photo)->toBeNull();
});

it('keeps a teacher to the classes they teach', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'class_teacher')->value('id')]);
    UserAbility::create(['user_id' => $teacher->id, 'ability' => 'students.photos:edit', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->seven->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    Livewire::actingAs($teacher)
        ->withQueryParams(['class' => $this->six->id])
        ->test(Photographs::class)
        ->assertSet('class', null)
        ->assertSee('Tania')->assertDontSee('Kabir');

    expect(fn () => Livewire::actingAs($teacher)
        ->test(Photographs::class)
        ->set("photos.{$this->kabir->id}.student", UploadedFile::fake()->image('k.jpg')))
        ->toThrow(ModelNotFoundException::class);
});

it('is never a parent\'s page, and not a subject teacher\'s', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::query()->where('family_id', $this->tushar->family_id)->first()->update(['user_id' => $parent->id]);
    UserAbility::create(['user_id' => $parent->id, 'ability' => 'students.photos', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    $this->actingAs($parent)->get(route('students.photos'))->assertForbidden();

    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->actingAs($teacher)->get(route('students.photos'))->assertForbidden();
});
