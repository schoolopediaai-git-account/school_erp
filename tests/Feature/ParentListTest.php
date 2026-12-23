<?php

use App\Livewire\ParentList;
use App\Models\AcademicSession;
use App\Models\District;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Parents: one row per family (Parent ID), edited once for every child.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);

    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->class->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $child = fn (array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->class->id, 'section_id' => $this->section->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $this->admin->id);

    $this->elder = $child();
    $this->younger = $child(['first_name' => 'Tamal', 'sibling_ids' => [$this->elder->id]]);
    $this->other = $child(['first_name' => 'Ravi', 'last_name' => 'Sen', 'father_name' => 'Amit Sen', 'father_mobile' => '9830000000',
        'mother_name' => 'Rita Sen', 'emergency_name' => 'Amit Sen', 'emergency_mobile' => '9830000000']);
});

it('is on the menu and needs its ability', function () {
    $this->actingAs($this->admin)->get('/parents')->assertOk()->assertSee('Parents');

    $clerkless = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'driver'], ['name' => 'Driver', 'scope' => 'staff'])->id]);
    $this->actingAs($clerkless)->get('/parents')->assertForbidden();
});

it('lists one row per family, with its children', function () {
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->assertSee('SPH-PAR-00001')
        ->assertSee('Subodh Das')
        ->assertSee('Tushar Das')
        ->assertSee('Tamal Das')
        ->assertSee('Amit Sen')
        ->assertViewHas('families', fn ($families) => $families->total() === 2);
});

it('finds a family by mobile number, Parent ID or a child', function () {
    $count = fn (string $term) => Livewire::actingAs($this->admin)
        ->test(ParentList::class)->set('search', $term)
        ->viewData('families')->total();

    expect($count('98043 49062'))->toBe(1)
        ->and($count('SPH-PAR-00002'))->toBe(1)
        ->and($count('Tamal'))->toBe(1)
        ->and($count('nobody'))->toBe(0);
});

it('changes a parent and the address once, for every child', function () {
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('edit', $this->elder->family_id)
        ->assertSet('form.father_mobile', '9804349062')
        ->assertSet('form.permanent_city', 'Kolkata')
        ->set('form.father_mobile', '9123456780')
        ->set('form.permanent_address', '5 New Park Street')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    foreach ([$this->elder, $this->younger] as $child) {
        $child = $child->fresh();

        expect($child->father->mobile)->toBe('9123456780')
            ->and($child->permanent_address)->toBe('5 New Park Street')
            // The emergency contact was the father: it follows him.
            ->and($child->emergency_mobile)->toBe('9123456780');
    }

    // Still two parent rows for the family, and the other family untouched.
    expect(Guardian::where('family_id', $this->elder->family_id)->count())->toBe(2)
        ->and($this->other->fresh()->father->mobile)->toBe('9830000000')
        ->and($this->other->fresh()->permanent_address)->toBe('12 Lake Road');
});

it('checks the same rules as the student form', function () {
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('edit', $this->elder->family_id)
        ->set('form.father_mobile', '1234567890')
        ->set('form.mother_name', '')
        ->set('form.permanent_pin', '12')
        ->call('save')
        ->assertHasErrors(['form.father_mobile', 'form.mother_name', 'form.permanent_pin']);

    expect($this->elder->fresh()->father->mobile)->toBe('9804349062');
});

// ------------------------------------------------------------ photographs

it('takes a parent\'s photograph on the Parents page, for the whole family', function () {
    Storage::fake('local');

    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('edit', $this->elder->family_id)
        ->set('photos.FATHER', UploadedFile::fake()->image('father.jpg', 800, 800))
        ->call('save')
        ->assertHasNoErrors();

    $father = $this->younger->fresh()->father;

    expect($father->hasPhoto())->toBeTrue()
        ->and($father->photo_path)->toEndWith('.webp')
        ->and($this->elder->fresh()->father->photoUrl())->toBe($father->photoUrl());

    Storage::disk('local')->assertExists($father->photo_path);

    // Shown to whoever can see the parents, and to nobody signed out.
    $this->actingAs($this->admin)->get($father->photoUrl())->assertOk();
    auth()->logout();
    $this->get($father->photoUrl())->assertRedirect('/login');
});

it('refuses a file that is not an image, and removes a photograph', function () {
    Storage::fake('local');

    $page = Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('edit', $this->elder->family_id)
        ->set('photos.MOTHER', UploadedFile::fake()->create('mother.pdf', 100, 'application/pdf'))
        ->call('save')
        ->assertHasErrors('photos.MOTHER');

    $page->set('photos.MOTHER', UploadedFile::fake()->image('mother.png', 400, 400))
        ->call('save')
        ->assertHasNoErrors();

    $path = $this->elder->fresh()->mother->photo_path;
    Storage::disk('local')->assertExists($path);

    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('edit', $this->elder->family_id)
        ->call('removePhoto', 'MOTHER');

    // Unlinked from the parent; the file itself stays on disk.
    expect($this->elder->fresh()->mother->hasPhoto())->toBeFalse();
    Storage::disk('local')->assertExists($path);
});

it('picks the district from the chosen state\'s list, for every child', function () {
    $kolkata = builtInDistrictId('WB', 'Kolkata');
    $kota = builtInDistrictId('RJ', 'Kota');

    $page = Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('edit', $this->elder->family_id)
        ->assertSet('form.permanent_district_id', $kolkata)
        ->assertSeeHtml('name="form.permanent_district_id"')
        // A new state clears the district chosen under the old one.
        ->set('form.permanent_state_code', 'RJ')
        ->assertSet('form.permanent_district_id', null)
        ->assertSee('Kota')
        ->call('save')
        ->assertHasErrors('form.permanent_district_id')
        ->set('form.permanent_district_id', $kota)
        ->call('save')
        ->assertHasNoErrors();

    foreach ([$this->elder, $this->younger] as $child) {
        expect($child->fresh())
            ->permanent_state_code->toBe('RJ')
            ->permanent_district_id->toBe($kota)
            ->permanent_district->toBe('Kota');
    }

    // Not in the list: added to the state and chosen, there and then.
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->call('edit', $this->elder->family_id)
        ->set('newDistrict.permanent', 'Ramganj Mandi')
        ->call('addDistrict', 'permanent')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('form.permanent_district_id', District::where('name', 'Ramganj Mandi')->value('id'));
});

it('lists only families with a child enrolled in the session picked in the top bar', function () {
    // Families carry no session: they follow their children (owner, 2026-12-06).
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    Enrollment::query()->where('student_id', $this->other->id)->update(['academic_session_id' => $old->id]);
    // The younger Das child too: the family stays (the elder is enrolled), the child is not named.
    Enrollment::query()->where('student_id', $this->younger->id)->update(['academic_session_id' => $old->id]);

    Livewire::actingAs($this->admin)->test(ParentList::class)
        ->assertSee('Subodh Das')->assertSee('Tushar Das')
        ->assertDontSee('Tamal Das')->assertDontSee('Amit Sen')
        ->assertViewHas('families', fn ($families) => $families->total() === 1);

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->test(ParentList::class)
        ->assertSee('Amit Sen')->assertSee('Tamal Das')->assertDontSee('Tushar Das')
        ->assertViewHas('families', fn ($families) => $families->total() === 2);
});
